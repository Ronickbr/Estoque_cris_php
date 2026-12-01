<?php

namespace Estoque\Services;

use PDO;
use PDOException;

class NotificationService
{
    private $conn;
    private $schemaChecked = false;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    /**
     * Garante de forma segura que as colunas da migration 005 existam em notifications.
     */
    public function ensureSchema(): void
    {
        if ($this->schemaChecked) {
            return;
        }
        $this->schemaChecked = true;

        try {
            $colsStmt = $this->conn->query("SHOW COLUMNS FROM notifications");
            $existingCols = array_column($colsStmt->fetchAll(PDO::FETCH_ASSOC), 'Field');

            $alterParts = [];
            if (!in_array('category', $existingCols, true)) {
                $alterParts[] = "ADD COLUMN category VARCHAR(40) NOT NULL DEFAULT 'geral' AFTER type";
            }
            if (!in_array('notification_key', $existingCols, true)) {
                $alterParts[] = "ADD COLUMN notification_key VARCHAR(120) NULL AFTER category";
            }
            if (!in_array('payload', $existingCols, true)) {
                $alterParts[] = "ADD COLUMN payload TEXT NULL AFTER link";
            }
            if (!in_array('updated_at', $existingCols, true)) {
                $alterParts[] = "ADD COLUMN updated_at DATETIME NULL AFTER created_at";
            }

            if (!empty($alterParts)) {
                $this->conn->exec("ALTER TABLE notifications " . implode(', ', $alterParts));
            }

            $idxStmt = $this->conn->query("SHOW INDEX FROM notifications WHERE Key_name = 'idx_notifications_key'");
            if ($idxStmt->rowCount() === 0) {
                $this->conn->exec("CREATE INDEX idx_notifications_key ON notifications (notification_key)");
            }
        } catch (PDOException $e) {
            // Falha silenciosa para não derrubar a aplicação caso o usuário de banco não tenha permissão DDL.
        }
    }

    /**
     * Retorna todas as notificações, ordenadas das mais recentes.
     * @param int $limit Limite de notificações
     */
    public function getNotifications($limit = 10)
    {
        $stmt = $this->conn->prepare("
            SELECT * FROM notifications 
            ORDER BY created_at DESC 
            LIMIT ?
        ");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Conta quantas notificações não lidas existem.
     */
    public function countUnread()
    {
        $stmt = $this->conn->query("SELECT COUNT(*) FROM notifications WHERE is_read = 0");
        return $stmt->fetchColumn();
    }

    /**
     * Marca todas as notificações como lidas.
     */
    public function markAllAsRead()
    {
        $this->conn->exec("UPDATE notifications SET is_read = 1 WHERE is_read = 0");
    }

    /**
     * Marca uma notificação individual como lida.
     */
    public function markAsRead($id)
    {
        $stmt = $this->conn->prepare("UPDATE notifications SET is_read = 1 WHERE id = ?");
        $stmt->execute([(int)$id]);
    }

    /**
     * Exclui todas as notificações já lidas e retorna a quantidade removida.
     */
    public function deleteReadNotifications(): int
    {
        $stmt = $this->conn->prepare("DELETE FROM notifications WHERE is_read = 1");
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * Cria uma nova notificação. Evita duplicatas recentíssimas (mesmo dia/tipo/msg) para não spammar.
     */
    public function createNotification($message, $type = 'info', $link = null)
    {
        // Verifica se já existe notification igual hoje para evitar spam
        $check = $this->conn->prepare("
            SELECT COUNT(*) FROM notifications 
            WHERE message = ? AND type = ? AND DATE(created_at) = DATE(NOW())
        ");
        $check->execute([$message, $type]);
        
        if ($check->fetchColumn() == 0) {
            $stmt = $this->conn->prepare("
                INSERT INTO notifications (message, type, link, created_at) 
                VALUES (?, ?, ?, NOW())
            ");
            $stmt->execute([$message, $type, $link]);
            return true;
        }
        return false;
    }

    /**
     * Gera notificações automáticas baseadas no estoque baixo.
     * Deve ser chamado periodicamente ou ao carregar o dashboard.
     */
    public function checkStockAlerts(DashboardService $dashboardService)
    {
        $produtosBaixos = $dashboardService->getEstoqueBaixo();
        
        $count = count($produtosBaixos);
        if ($count > 0) {
            // Notificação consolidada
            if ($count === 1) {
                $p = $produtosBaixos[0];
                $msg = "Alerta: Produto '{$p['name']}' atingiu estoque crítico ({$p['stock']} un).";
                $this->createNotification($msg, 'danger', '/pages/produtos/index.php?name=' . urlencode($p['name']));
            } else {
                $msg = "Alerta: Existem {$count} produtos com estoque baixo ou zerado.";
                $this->createNotification($msg, 'danger', '/pages/produtos/index.php?stock=low');
            }
        }
    }

    /**
     * Sincroniza notificações de reposição (upsert por notification_key sem duplicar).
     * Só gera/mantém notificação de pedido quando há saída real confirmada (e validação da IA, se fornecida).
     *
     * @param array|null $aiDecisions Lista de decisões da IA: [['product_id' => ..., 'deve_pedir' => bool, 'motivo' => string], ...]
     */
    public function syncReplenishmentNotifications(ReplenishmentService $service, ?array $aiDecisions = null): array
    {
        $this->ensureSchema();
        $analysis = $service->analyzeAll();

        $aiDecisionMap = [];
        if (is_array($aiDecisions)) {
            foreach ($aiDecisions as $decision) {
                if (!empty($decision['product_id'])) {
                    $aiDecisionMap[(string)$decision['product_id']] = $decision;
                }
            }
        }

        try {
            $stmtFind = $this->conn->prepare("
                SELECT id, type, message, payload, is_read
                FROM notifications
                WHERE notification_key = ?
                ORDER BY id DESC
                LIMIT 1
            ");
            $stmtInsert = $this->conn->prepare("
                INSERT INTO notifications (type, category, notification_key, message, link, payload, is_read, created_at, updated_at)
                VALUES (?, 'reposicao', ?, ?, ?, ?, 0, NOW(), NOW())
            ");
            $stmtUpdate = $this->conn->prepare("
                UPDATE notifications
                SET type = ?, category = 'reposicao', message = ?, link = ?, payload = ?, is_read = 0, updated_at = NOW()
                WHERE id = ?
            ");
            $stmtMarkReadByKey = $this->conn->prepare("
                UPDATE notifications
                SET is_read = 1, updated_at = NOW()
                WHERE notification_key = ? AND is_read = 0
            ");

            foreach ($analysis['recommendations'] as $item) {
                $productId = (string)$item['product_id'];
                $key = 'replenishment:' . $productId;

                $hasRealOutflow = ((int)$item['sold_90d'] > 0) && ((float)$item['effective_daily_avg'] > 0);
                $aiAllowsOrder = true;
                $aiReason = null;
                if (isset($aiDecisionMap[$productId])) {
                    $aiAllowsOrder = !empty($aiDecisionMap[$productId]['deve_pedir']);
                    $aiReason = isset($aiDecisionMap[$productId]['motivo']) ? trim((string)$aiDecisionMap[$productId]['motivo']) : null;
                }

                if ($item['status'] === 'comprar_agora' && $hasRealOutflow && $aiAllowsOrder) {
                    $type = ((int)$item['stock'] <= (int)$item['min_stock']) ? 'danger' : 'warning';
                    $qtyPart = $item['suggested_qty'] !== null ? " | Sugerido: +{$item['suggested_qty']} un" : '';
                    $message = "Reposição: {$item['product_name']} (estoque: {$item['stock']} un{$qtyPart}).";
                    $link = '/pages/produtos/index.php?name=' . urlencode($item['product_name']);
                    $payload = json_encode([
                        'product_id' => $item['product_id'],
                        'product_name' => $item['product_name'],
                        'manufacturer_name' => $item['manufacturer_name'],
                        'stock' => $item['stock'],
                        'min_stock' => $item['min_stock'],
                        'sold_30d' => $item['sold_30d'],
                        'sold_90d' => $item['sold_90d'],
                        'effective_daily_avg' => $item['effective_daily_avg'],
                        'days_remaining' => $item['days_remaining'],
                        'status' => $item['status'],
                        'status_label' => $item['status_label'],
                        'suggested_qty' => $item['suggested_qty'],
                        'calculation_explanation' => $item['calculation_explanation'],
                        'justification' => $aiReason ?: $item['justification'],
                        'ai_validated' => isset($aiDecisionMap[$productId]),
                        'has_legacy_history' => $item['has_legacy_history'],
                        'legacy_warning' => $item['legacy_warning'],
                    ], JSON_UNESCAPED_UNICODE);

                    $stmtFind->execute([$key]);
                    $existing = $stmtFind->fetch(PDO::FETCH_ASSOC);

                    if (!$existing) {
                        $stmtInsert->execute([$type, $key, $message, $link, $payload]);
                    } elseif (
                        $existing['type'] !== $type ||
                        $existing['message'] !== $message ||
                        $existing['payload'] !== $payload
                    ) {
                        $stmtUpdate->execute([$type, $message, $link, $payload, (int)$existing['id']]);
                    }
                } else {
                    $stmtMarkReadByKey->execute([$key]);
                }
            }
        } catch (PDOException $e) {
            // Se colunas não existirem por falta de permissão DDL, não interrompe a análise.
        }

        return $analysis;
    }
}
