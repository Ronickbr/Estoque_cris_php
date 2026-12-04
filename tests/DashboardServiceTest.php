<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Services/DashboardService.php';
require_once __DIR__ . '/../src/Services/ReplenishmentService.php';

use Estoque\Services\DashboardService;
use Estoque\Services\ReplenishmentService;

final class DashboardTestSqlitePdo extends PDO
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
}

function createDashboardTestSchema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE manufacturers (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            logo_url TEXT NULL,
            lead_time_days INTEGER NULL
        );

        CREATE TABLE products (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            stock INTEGER NOT NULL DEFAULT 0,
            min_stock INTEGER NULL DEFAULT 5,
            is_active INTEGER NOT NULL DEFAULT 1,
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
    ");
}

function assertTrueCond(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$tests = [];

$tests['a_estoque_baixo_exclui_produtos_inativos'] = static function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    createDashboardTestSchema($pdo);

    $pdo->exec("
        INSERT INTO manufacturers (id, name, logo_url) VALUES
            ('m1', 'Divinite', NULL),
            ('m2', 'Equaliv', NULL);

        INSERT INTO products (id, name, stock, min_stock, is_active, manufacturer_id) VALUES
            ('p1', 'Produto Ativo Zerado', 0, 5, 1, 'm1'),
            ('p2', 'Produto Inativo Zerado', 0, 5, 0, 'm2'),
            ('p3', 'Produto Inativo Baixo', 2, 5, 0, 'm1'),
            ('p4', 'Produto Ativo Normal', 10, 5, 1, 'm1');
    ");

    $service = new DashboardService($pdo);
    $baixo = $service->getEstoqueBaixo();
    assertTrueCond(count($baixo) === 1, 'Esperado apenas 1 produto ativo em alerta de estoque.');
    assertTrueCond($baixo[0]['id'] === 'p1', 'Esperado apenas p1 no alerta de estoque.');

    $porFabricante = $service->getEstoqueBaixoPorFabricante();
    assertTrueCond(isset($porFabricante['Divinite']), 'Esperado fabricante Divinite nos alertas.');
    assertTrueCond(!isset($porFabricante['Equaliv']), 'Fabricante Equaliv com apenas produto inativo não deve aparecer.');
    assertTrueCond(count($porFabricante['Divinite']['produtos']) === 1, 'Divinite deve conter apenas 1 produto ativo.');
};

$tests['b_reposicao_exclui_produtos_inativos'] = static function (): void {
    $pdo = new DashboardTestSqlitePdo();
    createDashboardTestSchema($pdo);

    $pdo->exec("
        INSERT INTO manufacturers (id, name, lead_time_days) VALUES ('m1', 'Divinite', 5);
        INSERT INTO products (id, name, stock, min_stock, is_active, manufacturer_id) VALUES
            ('p1', 'Ativo Crítico', 1, 5, 1, 'm1'),
            ('p2', 'Inativo Crítico', 0, 5, 0, 'm1');
    ");

    $service = new ReplenishmentService($pdo);
    $analysis = $service->analyzeAll();
    $ids = array_column($analysis['recommendations'], 'product_id');

    assertTrueCond(in_array('p1', $ids, true), 'Produto ativo deve constar na análise de reposição.');
    assertTrueCond(!in_array('p2', $ids, true), 'Produto inativo não deve constar na análise de reposição.');
};

$passed = 0;
$failed = 0;

foreach ($tests as $name => $fn) {
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: " . $e->getMessage() . "\n";
        $failed++;
    }
}

echo "\nTotal: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
