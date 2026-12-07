<?php

namespace Estoque\Services;

use PDO;
use PDOException;
use InvalidArgumentException;

class ReplenishmentService
{
    public const DEFAULT_SETTINGS = [
        'default_lead_time_days' => 7,
        'safety_margin_days' => 5,
        'planning_horizon_days' => 30,
        'min_sales_events' => 2,
    ];

    private const SETTING_BOUNDS = [
        'default_lead_time_days' => [0, 365],
        'safety_margin_days' => [0, 365],
        'planning_horizon_days' => [1, 365],
        'min_sales_events' => [1, 365],
    ];

    private $conn;
    private $hasProductActive = null;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    /**
     * Retorna as configurações de reposição com fallback seguro para os valores padrão.
     */
    public function getSettings(): array
    {
        $settings = self::DEFAULT_SETTINGS;

        try {
            $stmt = $this->conn->query("SELECT setting_key, setting_value FROM replenishment_settings");
            $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

            foreach (self::SETTING_BOUNDS as $key => [$min, $max]) {
                if (isset($rows[$key]) && is_numeric($rows[$key])) {
                    $val = (int)$rows[$key];
                    $settings[$key] = max($min, min($max, $val));
                }
            }
        } catch (PDOException $e) {
            // Tabela ainda não migrada: retorna padrões sem quebrar em runtime.
        }

        return $settings;
    }

    /**
     * Valida e salva as configurações globais de reposição.
     */
    public function saveSettings(array $settings): array
    {
        $this->ensureSettingsTable();

        $stmt = $this->conn->prepare("
            INSERT INTO replenishment_settings (setting_key, setting_value, updated_at)
            VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                setting_value = VALUES(setting_value),
                updated_at = NOW()
        ");

        foreach (self::SETTING_BOUNDS as $key => [$min, $max]) {
            if (!array_key_exists($key, $settings)) {
                continue;
            }
            if (!is_numeric($settings[$key])) {
                throw new InvalidArgumentException("Valor inválido para {$key}.");
            }
            $val = (int)$settings[$key];
            if ($val < $min || $val > $max) {
                throw new InvalidArgumentException("O parâmetro {$key} deve estar entre {$min} e {$max}.");
            }
            $stmt->execute([$key, (string)$val]);
        }

        return $this->getSettings();
    }

    /**
     * Analisa todos os produtos e gera recomendações de reposição sem criar pedidos automáticos.
     */
    public function analyzeAll(): array
    {
        $settings = $this->getSettings();
        $defaultLeadTime = $settings['default_lead_time_days'];
        $safetyMarginDays = $settings['safety_margin_days'];
        $horizonDays = $settings['planning_horizon_days'];
        $minSalesEvents = $settings['min_sales_events'];

        $products = $this->fetchProducts();
        $salesByProduct = $this->fetchSalesMetrics90d();

        $recommendations = [];
        $summary = [
            'comprar_agora' => 0,
            'pode_esperar' => 0,
            'dados_insuficientes' => 0,
        ];

        foreach ($products as $product) {
            $productId = $product['id'];
            $stock = (int)$product['stock'];
            $minStock = (int)$product['min_stock'];
            $leadTimeDays = ($product['manufacturer_lead_time_days'] !== null && (int)$product['manufacturer_lead_time_days'] >= 0)
                ? (int)$product['manufacturer_lead_time_days']
                : $defaultLeadTime;

            $metrics = $salesByProduct[$productId] ?? [
                'sold_30d' => 0,
                'sold_90d' => 0,
                'sales_events_90d' => 0,
                'legacy_out_events_90d' => 0,
            ];

            $sold30d = (int)$metrics['sold_30d'];
            $sold90d = (int)$metrics['sold_90d'];
            $salesEvents90d = (int)$metrics['sales_events_90d'];
            $legacyEvents = (int)$metrics['legacy_out_events_90d'];

            $dailyAvg30d = round($sold30d / 30, 2);
            $dailyAvg90d = round($sold90d / 90, 2);

            if ($sold30d > 0) {
                $effectiveDailyAvg = round((0.6 * ($sold30d / 30)) + (0.4 * ($sold90d / 90)), 2);
            } else {
                $effectiveDailyAvg = $dailyAvg90d;
            }

            $daysRemaining = $effectiveDailyAvg > 0 ? round($stock / $effectiveDailyAvg, 1) : null;
            $daysUntilMinStock = $effectiveDailyAvg > 0 ? round(max(0, $stock - $minStock) / $effectiveDailyAvg, 1) : null;

            $coverageTargetDays = $horizonDays + $leadTimeDays + $safetyMarginDays;
            $triggerWindowDays = $leadTimeDays + $safetyMarginDays;

            if ($salesEvents90d < $minSalesEvents || $effectiveDailyAvg <= 0) {
                $status = 'dados_insuficientes';
                $statusLabel = 'Dados insuficientes';
            } elseif ($stock <= $minStock || $daysRemaining < $coverageTargetDays || $daysUntilMinStock <= $triggerWindowDays) {
                $status = 'comprar_agora';
                $statusLabel = 'Fazer pedido agora';
            } else {
                $status = 'pode_esperar';
                $statusLabel = 'Pode esperar';
            }

            $summary[$status]++;

            $suggestedQty = null;
            if ($status === 'comprar_agora' && $effectiveDailyAvg > 0) {
                $targetStock = (int)ceil($effectiveDailyAvg * $coverageTargetDays);
                $suggestedQty = max(0, $targetStock - $stock);
            }

            $hasLegacyHistory = $legacyEvents > 0;
            $legacyWarning = $hasLegacyHistory
                ? "Possui {$legacyEvents} saída(s) antiga(s) sem motivo classificado (histórico legado considerado como venda)."
                : null;

            $recommendations[] = [
                'product_id' => $productId,
                'product_name' => $product['name'],
                'manufacturer_name' => $product['manufacturer_name'],
                'stock' => $stock,
                'min_stock' => $minStock,
                'sold_30d' => $sold30d,
                'sold_90d' => $sold90d,
                'daily_avg_30d' => $dailyAvg30d,
                'daily_avg_90d' => $dailyAvg90d,
                'effective_daily_avg' => $effectiveDailyAvg,
                'sales_events_90d' => $salesEvents90d,
                'days_remaining' => $daysRemaining,
                'days_until_min_stock' => $daysUntilMinStock,
                'lead_time_days' => $leadTimeDays,
                'safety_margin_days' => $safetyMarginDays,
                'horizon_days' => $horizonDays,
                'status' => $status,
                'status_label' => $statusLabel,
                'suggested_qty' => $suggestedQty,
                'calculation_explanation' => $this->buildCalculationExplanation(
                    $stock,
                    $minStock,
                    $effectiveDailyAvg,
                    $daysRemaining,
                    $leadTimeDays,
                    $safetyMarginDays,
                    $horizonDays,
                    $suggestedQty
                ),
                'justification' => $this->buildJustification(
                    $status,
                    $stock,
                    $minStock,
                    $daysRemaining,
                    $daysUntilMinStock,
                    $triggerWindowDays,
                    $salesEvents90d,
                    $minSalesEvents
                ),
                'has_legacy_history' => $hasLegacyHistory,
                'legacy_warning' => $legacyWarning,
            ];
        }

        usort($recommendations, function (array $a, array $b): int {
            $order = ['comprar_agora' => 0, 'dados_insuficientes' => 1, 'pode_esperar' => 2];
            $cmp = ($order[$a['status']] ?? 9) <=> ($order[$b['status']] ?? 9);
            if ($cmp !== 0) {
                return $cmp;
            }
            if ($a['stock'] === 0 && $b['stock'] !== 0) {
                return -1;
            }
            if ($b['stock'] === 0 && $a['stock'] !== 0) {
                return 1;
            }
            $aDays = $a['days_remaining'] ?? INF;
            $bDays = $b['days_remaining'] ?? INF;
            return $aDays <=> $bDays;
        });

        return [
            'settings' => $settings,
            'assumptions_text' => sprintf(
                'Apoio à decisão para loja de suplementos: considera apenas vendas reais e saídas legadas (exclui perdas, ajustes e transferências). '
                . 'Média diária efetiva pondera 60%% dos últimos 30 dias e 40%% dos últimos 90 dias. '
                . 'Cobertura alvo = horizonte (%d d) + prazo de entrega (%d d padrão ou do fabricante) + margem de segurança (%d d). '
                . 'Nenhum pedido é criado ou enviado automaticamente.',
                $horizonDays,
                $defaultLeadTime,
                $safetyMarginDays
            ),
            'summary' => $summary,
            'top_sellers_30d' => $this->extractTopSellers($recommendations, 'sold_30d', 'daily_avg_30d', 5),
            'top_sellers_90d' => $this->extractTopSellers($recommendations, 'sold_90d', 'daily_avg_90d', 5),
            'recommendations' => $recommendations,
        ];
    }

    private function ensureSettingsTable(): void
    {
        $this->conn->exec("
            CREATE TABLE IF NOT EXISTS replenishment_settings (
                setting_key VARCHAR(64) NOT NULL,
                setting_value VARCHAR(255) NOT NULL,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (setting_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    private function hasProductActiveColumn(): bool
    {
        if ($this->hasProductActive !== null) {
            return $this->hasProductActive;
        }

        try {
            $driver = $this->conn->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $cols = $this->conn->query("PRAGMA table_info(products)")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($cols as $col) {
                    if (($col['name'] ?? '') === 'is_active') {
                        return $this->hasProductActive = true;
                    }
                }
                return $this->hasProductActive = false;
            }

            $stmt = $this->conn->query("SHOW COLUMNS FROM products LIKE 'is_active'");
            return $this->hasProductActive = (bool)($stmt && $stmt->fetch(PDO::FETCH_ASSOC));
        } catch (PDOException $e) {
            return $this->hasProductActive = false;
        }
    }

    private function fetchProducts(): array
    {
        $activeWhere = $this->hasProductActiveColumn() ? "WHERE COALESCE(p.is_active, 1) = 1" : "";
        try {
            $stmt = $this->conn->query("
                SELECT p.id, p.name, p.stock, COALESCE(p.min_stock, 5) AS min_stock,
                       COALESCE(m.name, 'Sem Fabricante') AS manufacturer_name,
                       m.lead_time_days AS manufacturer_lead_time_days
                FROM products p
                LEFT JOIN manufacturers m ON p.manufacturer_id = m.id
                {$activeWhere}
                ORDER BY p.name ASC
            ");
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $stmt = $this->conn->query("
                SELECT p.id, p.name, p.stock, COALESCE(p.min_stock, 5) AS min_stock,
                       COALESCE(m.name, 'Sem Fabricante') AS manufacturer_name,
                       NULL AS manufacturer_lead_time_days
                FROM products p
                LEFT JOIN manufacturers m ON p.manufacturer_id = m.id
                {$activeWhere}
                ORDER BY p.name ASC
            ");
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    private function fetchSalesMetrics90d(): array
    {
        try {
            $stmt = $this->conn->query("
                SELECT
                    product_id,
                    SUM(CASE WHEN created_at >= NOW() - INTERVAL 30 DAY THEN quantity ELSE 0 END) AS sold_30d,
                    SUM(quantity) AS sold_90d,
                    COUNT(*) AS sales_events_90d,
                    SUM(CASE WHEN movement_reason IS NULL THEN 1 ELSE 0 END) AS legacy_out_events_90d
                FROM inventory_movements
                WHERE type = 'saida'
                  AND (movement_reason IS NULL OR movement_reason NOT IN ('perda', 'ajuste', 'transferencia'))
                  AND (notes IS NULL OR (notes NOT LIKE 'Ajuste de inventário%' AND notes <> 'Atualização de estoque'))
                  AND created_at >= NOW() - INTERVAL 90 DAY
                GROUP BY product_id
            ");
        } catch (PDOException $e) {
            $stmt = $this->conn->query("
                SELECT
                    product_id,
                    SUM(CASE WHEN created_at >= NOW() - INTERVAL 30 DAY THEN quantity ELSE 0 END) AS sold_30d,
                    SUM(quantity) AS sold_90d,
                    COUNT(*) AS sales_events_90d,
                    COUNT(*) AS legacy_out_events_90d
                FROM inventory_movements
                WHERE type = 'saida'
                  AND (notes IS NULL OR (notes NOT LIKE 'Ajuste de inventário%' AND notes <> 'Atualização de estoque'))
                  AND created_at >= NOW() - INTERVAL 90 DAY
                GROUP BY product_id
            ");
        }

        $byProduct = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byProduct[$row['product_id']] = $row;
        }
        return $byProduct;
    }

    private function extractTopSellers(array $recommendations, string $soldField, string $avgField, int $limit): array
    {
        $filtered = array_filter($recommendations, fn(array $item): bool => $item[$soldField] > 0);
        usort($filtered, fn(array $a, array $b): int => $b[$soldField] <=> $a[$soldField]);

        $top = [];
        foreach (array_slice($filtered, 0, $limit) as $item) {
            $top[] = [
                'product_id' => $item['product_id'],
                'product_name' => $item['product_name'],
                'manufacturer_name' => $item['manufacturer_name'],
                'total' => $item[$soldField],
                $soldField => $item[$soldField],
                $avgField => $item[$avgField],
                'stock' => $item['stock'],
                'status' => $item['status'],
                'status_label' => $item['status_label'],
            ];
        }
        return $top;
    }

    private function buildCalculationExplanation(
        int $stock,
        int $minStock,
        float $effectiveDailyAvg,
        ?float $daysRemaining,
        int $leadTimeDays,
        int $safetyMarginDays,
        int $horizonDays,
        ?int $suggestedQty
    ): string {
        if ($effectiveDailyAvg <= 0) {
            return "Estoque atual: {$stock} un (mínimo: {$minStock} un). Sem histórico recente de vendas para projetar consumo diário.";
        }

        $coverageDays = $horizonDays + $leadTimeDays + $safetyMarginDays;
        $daysStr = $daysRemaining !== null ? number_format($daysRemaining, 1, ',', '.') : 'N/A';
        $avgStr = number_format($effectiveDailyAvg, 2, ',', '.');

        if ($suggestedQty !== null) {
            return "Consumo médio de {$avgStr} un/dia × {$coverageDays} dias ({$horizonDays}d cobertura + {$leadTimeDays}d entrega + {$safetyMarginDays}d margem) − {$stock} un atuais = reposição sugerida de {$suggestedQty} un (duração estimada atual: {$daysStr} dias).";
        }

        return "Consumo médio de {$avgStr} un/dia. Estoque atual ({$stock} un) cobre cerca de {$daysStr} dias para cobertura alvo de {$coverageDays} dias.";
    }

    private function buildJustification(
        string $status,
        int $stock,
        int $minStock,
        ?float $daysRemaining,
        ?float $daysUntilMinStock,
        int $triggerWindowDays,
        int $salesEvents90d,
        int $minSalesEvents
    ): string {
        if ($status === 'dados_insuficientes') {
            if ($stock <= $minStock) {
                return "Estoque baixo ({$stock} un / mínimo {$minStock} un), mas há apenas {$salesEvents90d} saída(s) de venda nos últimos 90 dias (mínimo: {$minSalesEvents}). Sem giro confirmado para recomendar novo pedido.";
            }
            return "Apenas {$salesEvents90d} registro(s) de venda nos últimos 90 dias (mínimo configurado: {$minSalesEvents}). Acompanhe manualmente.";
        }
        if ($stock === 0) {
            return 'Produto zerado na prateleira com demanda ativa. Reposição urgente para não perder vendas na loja.';
        }
        if ($stock <= $minStock) {
            return "Estoque atual ({$stock} un) atingiu ou ficou abaixo do mínimo configurado ({$minStock} un) e possui saída ativa.";
        }
        if ($status === 'comprar_agora') {
            if ($daysUntilMinStock !== null && $daysUntilMinStock <= $triggerWindowDays) {
                $dMin = number_format($daysUntilMinStock, 1, ',', '.');
                return "O estoque deve atingir o mínimo em ~{$dMin} dias, dentro da janela de entrega + margem ({$triggerWindowDays} dias).";
            }
            $dRem = $daysRemaining !== null ? number_format($daysRemaining, 1, ',', '.') : '0';
            return "Duração estimada de {$dRem} dias é menor que a cobertura planejada para o próximo ciclo.";
        }

        $dRem = $daysRemaining !== null ? number_format($daysRemaining, 1, ',', '.') : '0';
        return "Estoque confortável para aproximadamente {$dRem} dias de venda no ritmo atual.";
    }
}
