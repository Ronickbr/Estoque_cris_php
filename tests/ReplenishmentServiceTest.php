<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Services/ReplenishmentService.php';
require_once __DIR__ . '/../src/Services/NotificationService.php';
require_once __DIR__ . '/../src/Services/OpenRouterService.php';

use Estoque\Services\NotificationService;
use Estoque\Services\OpenRouterService;
use Estoque\Services\ReplenishmentService;

/**
 * PDO SQLite :memory: com compatibilidade mínima para expressões MySQL usadas nos serviços.
 */
final class SqliteMysqlCompatPdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
    }

    private function translateSql(string $sql): string
    {
        return (string)preg_replace(
            "/NOW\\(\\)\\s*-\\s*INTERVAL\\s+(\\d+)\\s+DAY/i",
            "datetime('now', '-$1 days')",
            $sql
        );
    }

    #[\ReturnTypeWillChange]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs)
    {
        $translated = $this->translateSql($query);
        if ($fetchMode === null) {
            return parent::query($translated);
        }
        return parent::query($translated, $fetchMode, ...$fetchModeArgs);
    }

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = [])
    {
        return parent::prepare($this->translateSql($query), $options);
    }
}

function createTestSchema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE manufacturers (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            lead_time_days INTEGER NULL
        );

        CREATE TABLE products (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            stock INTEGER NOT NULL DEFAULT 0,
            min_stock INTEGER NULL DEFAULT 5,
            manufacturer_id TEXT NULL
        );

        CREATE TABLE inventory_movements (
            id TEXT PRIMARY KEY,
            product_id TEXT NOT NULL,
            type TEXT NOT NULL,
            movement_reason TEXT NULL,
            quantity INTEGER NOT NULL,
            notes TEXT NULL,
            created_at TEXT NOT NULL
        );

        CREATE TABLE replenishment_settings (
            setting_key TEXT PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at TEXT NULL
        );

        CREATE TABLE notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            type TEXT NOT NULL DEFAULT 'info',
            category TEXT NOT NULL DEFAULT 'geral',
            notification_key TEXT NULL,
            message TEXT NOT NULL,
            link TEXT NULL,
            payload TEXT NULL,
            is_read INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            updated_at TEXT NULL
        );
    ");

    $pdo->exec("
        INSERT INTO manufacturers (id, name, lead_time_days) VALUES
            ('mfg-default', 'Growth', NULL),
            ('mfg-fast', 'Integralmedica', 3);

        INSERT INTO replenishment_settings (setting_key, setting_value) VALUES
            ('default_lead_time_days', '7'),
            ('safety_margin_days', '5'),
            ('planning_horizon_days', '30'),
            ('min_sales_events', '2');
    ");
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("Assertion failed: {$message}");
    }
}

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        $exp = var_export($expected, true);
        $act = var_export($actual, true);
        throw new RuntimeException("Assertion failed: {$message}. Expected {$exp}, got {$act}");
    }
}

function findRecommendation(array $recommendations, string $productId): array
{
    foreach ($recommendations as $rec) {
        if ($rec['product_id'] === $productId) {
            return $rec;
        }
    }
    throw new RuntimeException("Recommendation not found for product {$productId}");
}

$tests = [];

// a) Estoque baixo (Fazer pedido agora + cálculo de suggested_qty e explicação)
$tests['a_estoque_baixo_fazer_pedido_agora'] = static function (): void {
    $pdo = new SqliteMysqlCompatPdo();
    createTestSchema($pdo);

    $pdo->exec("
        INSERT INTO products (id, name, stock, min_stock, manufacturer_id) VALUES
            ('prod-low', 'Whey Concentrado 900g', 8, 10, 'mfg-default');
        INSERT INTO inventory_movements (id, product_id, type, movement_reason, quantity, created_at) VALUES
            ('m1', 'prod-low', 'saida', 'venda', 15, datetime('now', '-5 days')),
            ('m2', 'prod-low', 'saida', 'venda', 15, datetime('now', '-10 days')),
            ('m3', 'prod-low', 'saida', 'venda', 30, datetime('now', '-45 days'));
    ");

    $service = new ReplenishmentService($pdo);
    $result = $service->analyzeAll();
    $rec = findRecommendation($result['recommendations'], 'prod-low');

    assertSameValue('comprar_agora', $rec['status'], 'Status deve ser comprar_agora');
    assertSameValue('Fazer pedido agora', $rec['status_label'], 'Label deve ser Fazer pedido agora');
    assertTrue($rec['suggested_qty'] !== null && $rec['suggested_qty'] > 0, 'suggested_qty deve ser > 0');
    assertTrue(str_contains($rec['calculation_explanation'], 'reposição sugerida'), 'Explicação deve detalhar reposição sugerida');
};

// b) Estoque suficiente (Pode esperar)
$tests['b_estoque_suficiente_pode_esperar'] = static function (): void {
    $pdo = new SqliteMysqlCompatPdo();
    createTestSchema($pdo);

    $pdo->exec("
        INSERT INTO products (id, name, stock, min_stock, manufacturer_id) VALUES
            ('prod-ok', 'Creatina 300g', 200, 10, 'mfg-fast');
        INSERT INTO inventory_movements (id, product_id, type, movement_reason, quantity, created_at) VALUES
            ('m1', 'prod-ok', 'saida', 'venda', 5, datetime('now', '-4 days')),
            ('m2', 'prod-ok', 'saida', 'venda', 5, datetime('now', '-12 days')),
            ('m3', 'prod-ok', 'saida', 'venda', 20, datetime('now', '-50 days'));
    ");

    $service = new ReplenishmentService($pdo);
    $result = $service->analyzeAll();
    $rec = findRecommendation($result['recommendations'], 'prod-ok');

    assertSameValue('pode_esperar', $rec['status'], 'Status deve ser pode_esperar');
    assertSameValue('Pode esperar', $rec['status_label'], 'Label deve ser Pode esperar');
    assertSameValue(null, $rec['suggested_qty'], 'suggested_qty deve ser null quando pode esperar');
};

// c) Ausência de vendas (nunca recomenda pedido nem notifica quando não há saída real)
$tests['c_ausencia_de_vendas'] = static function (): void {
    $pdo = new SqliteMysqlCompatPdo();
    createTestSchema($pdo);

    $pdo->exec("
        INSERT INTO products (id, name, stock, min_stock, manufacturer_id) VALUES
            ('prod-no-sales-ok', 'BCAA 120 caps', 20, 5, 'mfg-default'),
            ('prod-no-sales-low', 'Glutamina 300g', 5, 5, 'mfg-default');
    ");

    $service = new ReplenishmentService($pdo);
    $notifService = new NotificationService($pdo);
    $result = $notifService->syncReplenishmentNotifications($service);

    $recAbove = findRecommendation($result['recommendations'], 'prod-no-sales-ok');
    assertSameValue('dados_insuficientes', $recAbove['status'], 'Sem vendas e acima do mínimo -> dados_insuficientes');
    assertSameValue('Dados insuficientes', $recAbove['status_label'], 'Label deve ser Dados insuficientes');

    $recMin = findRecommendation($result['recommendations'], 'prod-no-sales-low');
    assertSameValue('dados_insuficientes', $recMin['status'], 'Sem vendas mesmo <= mínimo -> não recomenda pedido (dados_insuficientes)');

    $notifCount = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE category = 'reposicao'")->fetchColumn();
    assertSameValue(0, $notifCount, 'Não deve enviar notificação de pedido sem saída real');
};

// d) Histórico insuficiente (sales_events_90d < min_sales_events -> Dados insuficientes)
$tests['d_historico_insuficiente'] = static function (): void {
    $pdo = new SqliteMysqlCompatPdo();
    createTestSchema($pdo);

    $pdo->exec("
        INSERT INTO products (id, name, stock, min_stock, manufacturer_id) VALUES
            ('prod-few-events', 'Pré-treino 300g', 30, 5, 'mfg-default');
        INSERT INTO inventory_movements (id, product_id, type, movement_reason, quantity, created_at) VALUES
            ('m1', 'prod-few-events', 'saida', 'venda', 25, datetime('now', '-3 days'));
    ");

    $service = new ReplenishmentService($pdo);
    $result = $service->analyzeAll();
    $rec = findRecommendation($result['recommendations'], 'prod-few-events');

    assertSameValue(1, $rec['sales_events_90d'], 'Deve registrar apenas 1 evento de venda');
    assertSameValue('dados_insuficientes', $rec['status'], 'Menos eventos que min_sales_events -> dados_insuficientes');
    assertSameValue('Dados insuficientes', $rec['status_label'], 'Label deve ser Dados insuficientes');
};

// e) Diferenciação de saídas (perda, ajuste, transferencia não contam como venda; legado NULL marca has_legacy_history = true)
$tests['e_diferenciacao_de_saidas_e_legado'] = static function (): void {
    $pdo = new SqliteMysqlCompatPdo();
    createTestSchema($pdo);

    $pdo->exec("
        INSERT INTO products (id, name, stock, min_stock, manufacturer_id) VALUES
            ('prod-non-sales', 'Hipercalórico 3kg', 25, 5, 'mfg-default'),
            ('prod-legacy', 'Albumina 500g', 100, 5, 'mfg-default');

        INSERT INTO inventory_movements (id, product_id, type, movement_reason, quantity, notes, created_at) VALUES
            ('m1', 'prod-non-sales', 'saida', 'perda', 10, 'Embalagem rasgada', datetime('now', '-2 days')),
            ('m2', 'prod-non-sales', 'saida', 'ajuste', 8, 'Inventário', datetime('now', '-4 days')),
            ('m3', 'prod-non-sales', 'saida', 'transferencia', 12, 'Filial', datetime('now', '-6 days')),
            ('m4', 'prod-non-sales', 'saida', NULL, 5, 'Ajuste de inventário (Reconciliação automática)', datetime('now', '-8 days')),

            ('m5', 'prod-legacy', 'saida', NULL, 6, 'Saída antiga sem motivo', datetime('now', '-10 days')),
            ('m6', 'prod-legacy', 'saida', 'venda', 4, 'Venda balcão', datetime('now', '-5 days'));
    ");

    $service = new ReplenishmentService($pdo);
    $result = $service->analyzeAll();

    $recNonSales = findRecommendation($result['recommendations'], 'prod-non-sales');
    assertSameValue(0, $recNonSales['sold_30d'], 'Perda/ajuste/transferencia não devem contar em sold_30d');
    assertSameValue(0, $recNonSales['sold_90d'], 'Perda/ajuste/transferencia não devem contar em sold_90d');
    assertSameValue(0, $recNonSales['sales_events_90d'], 'Não deve contar eventos não-venda');
    assertSameValue('dados_insuficientes', $recNonSales['status'], 'Sem vendas reais -> dados_insuficientes');

    $recLegacy = findRecommendation($result['recommendations'], 'prod-legacy');
    assertSameValue(10, $recLegacy['sold_30d'], 'Legado NULL + venda devem somar 10 em 30d');
    assertTrue($recLegacy['has_legacy_history'] === true, 'Legado NULL deve marcar has_legacy_history = true');
    assertTrue(!empty($recLegacy['legacy_warning']), 'Legado NULL deve preencher legacy_warning');
};

// f) Deduplicação e atualização em NotificationService::syncReplenishmentNotifications()
$tests['f_deduplicacao_e_atualizacao_notificacoes'] = static function (): void {
    $pdo = new SqliteMysqlCompatPdo();
    createTestSchema($pdo);

    $pdo->exec("
        INSERT INTO products (id, name, stock, min_stock, manufacturer_id) VALUES
            ('prod-sync', 'Termogênico 60 caps', 4, 10, 'mfg-default');
        INSERT INTO inventory_movements (id, product_id, type, movement_reason, quantity, created_at) VALUES
            ('m1', 'prod-sync', 'saida', 'venda', 15, datetime('now', '-5 days')),
            ('m2', 'prod-sync', 'saida', 'venda', 15, datetime('now', '-15 days'));
    ");

    $repService = new ReplenishmentService($pdo);
    $notifService = new NotificationService($pdo);

    // 1a sincronização: cria notificação
    $notifService->syncReplenishmentNotifications($repService);
    $rows1 = $pdo->query("SELECT * FROM notifications WHERE notification_key = 'replenishment:prod-sync'")->fetchAll(PDO::FETCH_ASSOC);
    assertSameValue(1, count($rows1), 'Deve criar exatamente 1 notificação');
    assertSameValue(0, (int)$rows1[0]['is_read'], 'Nova notificação deve estar não lida');
    $firstId = (int)$rows1[0]['id'];
    $firstMsg = $rows1[0]['message'];

    // 2a sincronização sem mudanças: não duplica
    $notifService->syncReplenishmentNotifications($repService);
    $rows2 = $pdo->query("SELECT * FROM notifications WHERE notification_key = 'replenishment:prod-sync'")->fetchAll(PDO::FETCH_ASSOC);
    assertSameValue(1, count($rows2), 'Acesso repetido não deve duplicar notificação');
    assertSameValue($firstId, (int)$rows2[0]['id'], 'Deve manter o mesmo registro');

    // 3a sincronização com estoque alterado (ainda comprar_agora): atualiza mesma notificação
    $pdo->exec("UPDATE products SET stock = 2 WHERE id = 'prod-sync'");
    $notifService->syncReplenishmentNotifications($repService);
    $rows3 = $pdo->query("SELECT * FROM notifications WHERE notification_key = 'replenishment:prod-sync'")->fetchAll(PDO::FETCH_ASSOC);
    assertSameValue(1, count($rows3), 'Atualização de estoque não deve duplicar notificação');
    assertSameValue($firstId, (int)$rows3[0]['id'], 'Deve atualizar o mesmo registro');
    assertTrue($rows3[0]['message'] !== $firstMsg, 'Mensagem deve refletir novo estoque');

    // 4a sincronização com estoque alto (pode_esperar): marca como lida sem duplicar
    $pdo->exec("UPDATE products SET stock = 200 WHERE id = 'prod-sync'");
    $notifService->syncReplenishmentNotifications($repService);
    $rows4 = $pdo->query("SELECT * FROM notifications WHERE notification_key = 'replenishment:prod-sync'")->fetchAll(PDO::FETCH_ASSOC);
    assertSameValue(1, count($rows4), 'Mudança para pode_esperar não deve duplicar');
    assertSameValue(1, (int)$rows4[0]['is_read'], 'Quando volta para pode_esperar, notificação deve ser marcada como lida');
};

// g) Integração OpenRouter IA (configuração mascarada + cliente HTTP simulado + filtro de notificação por decisão da IA)
$tests['g_openrouter_ia_integracao'] = static function (): void {
    $pdo = new SqliteMysqlCompatPdo();
    createTestSchema($pdo);

    $pdo->exec("
        INSERT INTO products (id, name, stock, min_stock, manufacturer_id) VALUES
            ('prod-real', 'Whey Concentrado 900g', 5, 10, 'mfg-default'),
            ('prod-falso', 'Pré-treino Sazonal', 5, 10, 'mfg-default');
        INSERT INTO inventory_movements (id, product_id, type, movement_reason, quantity, created_at) VALUES
            ('m1', 'prod-real', 'saida', 'venda', 30, datetime('now', '-5 days')),
            ('m2', 'prod-real', 'saida', 'venda', 30, datetime('now', '-15 days')),
            ('m3', 'prod-falso', 'saida', NULL, 2, datetime('now', '-40 days')),
            ('m4', 'prod-falso', 'saida', NULL, 1, datetime('now', '-80 days'));
    ");

    $aiService = new OpenRouterService($pdo);
    $aiService->saveAiConfig([
        'openrouter_enabled' => '1',
        'openrouter_model' => 'meta-llama/llama-3.3-70b-instruct:free',
        'openrouter_api_key' => 'sk-or-v1-secretkey12345678',
    ]);

    $cfg = $aiService->getAiConfig();
    assertTrue($cfg['enabled'] === true, 'IA deve estar habilitada');
    assertTrue($cfg['has_api_key'] === true, 'Deve indicar chave configurada');
    assertTrue(strpos($cfg['api_key_masked'], 'secretkey') === false, 'Nunca deve expor a chave completa');

    $repService = new ReplenishmentService($pdo);
    $notifService = new NotificationService($pdo);
    $analysis = $repService->analyzeAll();

    $result = $aiService->generateReplenishmentInsights($analysis, static function (string $url, array $headers, string $body): array {
        assertTrue(strpos($url, 'openrouter.ai/api/v1/chat/completions') !== false, 'Deve chamar endpoint OpenRouter');
        return [
            'status' => 200,
            'body' => json_encode([
                'model' => 'meta-llama/llama-3.3-70b-instruct:free',
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'resumo' => 'Apenas Whey Concentrado 900g tem saída real consistente para reposição.',
                            'prioridades' => ['Pedir Whey Concentrado 900g.'],
                            'alertas' => ['Pré-treino Sazonal teve saída mínima antiga; não gerar pedido.'],
                            'decisoes_produtos' => [
                                ['product_id' => 'prod-real', 'deve_pedir' => true, 'motivo' => 'Saída recorrente de 60 un em 30 dias.'],
                                ['product_id' => 'prod-falso', 'deve_pedir' => false, 'motivo' => 'Saída antiga e irrelevante; não notificar pedido.'],
                            ],
                        ], JSON_UNESCAPED_UNICODE),
                    ],
                ]],
            ]),
        ];
    });

    $notifService->syncReplenishmentNotifications($repService, $result['decisoes_produtos']);

    $realNotif = $pdo->query("SELECT is_read FROM notifications WHERE notification_key = 'replenishment:prod-real'")->fetchColumn();
    $falsoNotif = $pdo->query("SELECT COUNT(*) FROM notifications WHERE notification_key = 'replenishment:prod-falso'")->fetchColumn();

    assertSameValue(0, (int)$realNotif, 'Produto validado pela IA deve gerar notificação não lida');
    assertSameValue(0, (int)$falsoNotif, 'Produto reprovado pela IA não deve gerar notificação de pedido');
};

$passed = 0;
$failed = 0;

foreach ($tests as $name => $fn) {
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

echo "\nTotal: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
