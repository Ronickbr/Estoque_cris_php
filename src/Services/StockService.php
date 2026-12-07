<?php

namespace Estoque\Services;

use PDO;
use Exception;

class StockService
{
    public const ALLOWED_REASONS = ['venda', 'perda', 'ajuste', 'transferencia', 'compra', 'devolucao', 'bonificacao', 'outro'];

    private $conn;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    /**
     * Identifica produtos onde products.stock difere de SUM(entradas) - SUM(saidas)
     */
    public function getDiscrepancies()
    {
        $sql = "
            SELECT p.id, p.name, p.stock as stock_coluna,
                   COALESCE(SUM(CASE WHEN im.type = 'entrada' THEN im.quantity ELSE 0 END), 0) -
                   COALESCE(SUM(CASE WHEN im.type = 'saida' THEN im.quantity ELSE 0 END), 0) as stock_movimentacoes
            FROM products p
            LEFT JOIN inventory_movements im ON p.id = im.product_id
            GROUP BY p.id, p.name, p.stock
            HAVING stock_coluna != stock_movimentacoes
        ";
        $stmt = $this->conn->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Reconcilia produtos divergentes ajustando as movimentações para garantir paridade absoluta.
     * Considera products.stock como a quantidade real pretendida e cria movimentação de ajuste.
     */
    public function reconcileAll($usuarioId = '1')
    {
        $discrepancies = $this->getDiscrepancies();
        if (empty($discrepancies)) {
            return 0;
        }

        $stmtInsert = $this->conn->prepare("
            INSERT INTO inventory_movements 
            (id, product_id, type, movement_reason, quantity, notes, created_at, created_by)
            VALUES 
            (UUID(), ?, ?, 'ajuste', ?, ?, NOW(), ?)
        ");

        $reconciledCount = 0;
        $this->withManualStockAdjustment(function () use ($discrepancies, $stmtInsert, $usuarioId, &$reconciledCount) {
            foreach ($discrepancies as $item) {
                $diff = (int)$item['stock_coluna'] - (int)$item['stock_movimentacoes'];
                if ($diff === 0) continue;

                $type = $diff > 0 ? 'entrada' : 'saida';
                $qty = abs($diff);
                $note = 'Ajuste de inventário (Reconciliação automática)';

                $stmtInsert->execute([
                    $item['id'],
                    $type,
                    $qty,
                    $note,
                    $usuarioId
                ]);
                $reconciledCount++;
            }
        });

        return $reconciledCount;
    }

    /**
     * Processa movimentações em lote de forma atômica com trava e validação rigorosa.
     */
    public function processBatchMovements(array $movements, $usuarioId = '1')
    {
        if (empty($movements)) {
            throw new Exception('Nenhuma movimentação informada.');
        }

        $stmtLock = $this->conn->prepare("SELECT id, name, stock FROM products WHERE id = ? FOR UPDATE");
        $stmtInsert = $this->conn->prepare("
            INSERT INTO inventory_movements 
            (id, product_id, type, movement_reason, quantity, notes, created_at, created_by) 
            VALUES 
            (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtUpdate = $this->conn->prepare("
            UPDATE products 
            SET stock = ?, updated_at = NOW() 
            WHERE id = ?
        ");

        // Agrupar e validar impacto por produto
        $impactByProduct = [];
        foreach ($movements as $m) {
            $pId = $m['product_id'];
            $type = $m['type'];
            $qty = (int)$m['quantity'];
            $reason = isset($m['movement_reason']) && $m['movement_reason'] !== '' ? $m['movement_reason'] : null;

            if (!in_array($type, ['entrada', 'saida'])) {
                throw new Exception("Tipo de movimentação inválido: {$type}");
            }
            if ($reason !== null && !in_array($reason, self::ALLOWED_REASONS, true)) {
                throw new Exception("Motivo de movimentação inválido: {$reason}");
            }
            if ($qty <= 0) {
                throw new Exception("Quantidade deve ser maior que zero.");
            }

            if (!isset($impactByProduct[$pId])) {
                $impactByProduct[$pId] = 0;
            }
            $impactByProduct[$pId] += ($type === 'entrada' ? $qty : -$qty);
        }

        // Validar estoque disponível
        $currentStocks = [];
        foreach ($impactByProduct as $pId => $netChange) {
            $stmtLock->execute([$pId]);
            $prod = $stmtLock->fetch(PDO::FETCH_ASSOC);
            if (!$prod) {
                throw new Exception("Produto não encontrado: {$pId}");
            }

            $current = (int)$prod['stock'];
            $finalStock = $current + $netChange;
            if ($finalStock < 0) {
                throw new Exception("Estoque insuficiente para o produto '{$prod['name']}'. Estoque atual: {$current}, retirada necessária: " . abs($netChange));
            }
            $currentStocks[$pId] = $finalStock;
        }

        $this->withManualStockAdjustment(function () use ($movements, $stmtInsert, $stmtUpdate, $currentStocks, $usuarioId) {
            // Inserir movimentações
            foreach ($movements as $m) {
                $reason = isset($m['movement_reason']) && $m['movement_reason'] !== '' ? $m['movement_reason'] : null;
                $movementId = !empty($m['id']) ? (string)$m['id'] : self::generateUuid();
                $stmtInsert->execute([
                    $movementId,
                    $m['product_id'],
                    $m['type'],
                    $reason,
                    (int)$m['quantity'],
                    !empty($m['notes']) ? $m['notes'] : null,
                    $m['created_at'],
                    $usuarioId
                ]);
            }

            // Atualizar estoque dos produtos
            foreach ($currentStocks as $pId => $finalStock) {
                $stmtUpdate->execute([$finalStock, $pId]);
            }
        });

        return count($movements);
    }

    /**
     * Executa uma operação permitindo que triggers/rotinas atualizem products.stock na sessão atual.
     */
    private function withManualStockAdjustment(callable $callback): void
    {
        $this->conn->exec("SET @allow_manual_stock_adjustment = 1");
        try {
            $callback();
        } finally {
            try {
                $this->conn->exec("SET @allow_manual_stock_adjustment = 0");
            } catch (Exception $ignored) {
            }
        }
    }

    public static function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
