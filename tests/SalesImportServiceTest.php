<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Services/StockService.php';
require_once __DIR__ . '/../src/Services/SalesImportService.php';

use Estoque\Services\SalesImportService;
use Estoque\Services\StockService;

final class SalesImportTestPdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
    }

    private function translateSql(string $sql): string
    {
        // Strip MySQL-only FOR UPDATE lock clause for SQLite
        return (string)preg_replace('/\bFOR\s+UPDATE\b/i', '', $sql);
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

function assertTrue(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$message}");
    }
}

function assertEquals($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("Assertion failed ({$message}): expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

function setupTestDb(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE usuarios (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome TEXT NOT NULL
        );
        INSERT INTO usuarios (id, nome) VALUES (1, 'Cris');

        CREATE TABLE manufacturers (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL
        );
        INSERT INTO manufacturers (id, name) VALUES ('m1', 'Equaliv'), ('m2', 'Stem'), ('m3', 'Gaction');

        CREATE TABLE products (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            manufacturer_id TEXT NOT NULL,
            stock INTEGER NOT NULL DEFAULT 0,
            min_stock INTEGER NOT NULL DEFAULT 5,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );

        CREATE TABLE inventory_movements (
            id TEXT PRIMARY KEY,
            product_id TEXT NOT NULL,
            type TEXT NOT NULL,
            movement_reason TEXT NULL,
            quantity INTEGER NOT NULL,
            notes TEXT NULL,
            created_at TEXT NOT NULL,
            created_by TEXT NOT NULL
        );

        CREATE TABLE product_code_mappings (
            id TEXT PRIMARY KEY,
            store_code TEXT NOT NULL DEFAULT '',
            external_code TEXT NOT NULL,
            product_id TEXT NULL,
            reference_name TEXT NULL,
            expected_name TEXT NULL,
            notes TEXT NULL,
            needs_confirmation INTEGER NOT NULL DEFAULT 0,
            confirmed_by INTEGER NULL,
            confirmed_at TEXT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_by INTEGER NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );

        CREATE TABLE sales_imports (
            id TEXT PRIMARY KEY,
            filename TEXT NOT NULL,
            file_hash TEXT NOT NULL,
            store_code TEXT NOT NULL DEFAULT '',
            has_sale_identifiers INTEGER NOT NULL DEFAULT 0,
            duplicate_warning_acknowledged INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'preview',
            total_rows INTEGER NOT NULL DEFAULT 0,
            total_quantity REAL NOT NULL DEFAULT 0,
            recognized_products_count INTEGER NOT NULL DEFAULT 0,
            pending_rows_count INTEGER NOT NULL DEFAULT 0,
            processed_quantity INTEGER NOT NULL DEFAULT 0,
            failed_count INTEGER NOT NULL DEFAULT 0,
            summary_json TEXT NULL,
            created_by TEXT NOT NULL,
            created_at TEXT NOT NULL,
            confirmed_at TEXT NULL
        );

        CREATE TABLE sales_import_items (
            id TEXT PRIMARY KEY,
            import_id TEXT NOT NULL,
            row_number INTEGER NOT NULL,
            store_code TEXT NOT NULL DEFAULT '',
            sale_identifier TEXT NULL,
            row_fingerprint TEXT NOT NULL,
            external_code TEXT NOT NULL,
            original_name TEXT NOT NULL,
            quantity_raw TEXT NOT NULL,
            quantity REAL NULL,
            product_id TEXT NULL,
            mapping_id TEXT NULL,
            movement_id TEXT NULL,
            status TEXT NOT NULL,
            status_message TEXT NULL,
            created_at TEXT NOT NULL
        );
    ");
}

$pdo = new SalesImportTestPdo();
setupTestDb($pdo);

// Insert sample products
$now = date('Y-m-d H:i:s');
$pdo->exec("
    INSERT INTO products (id, name, manufacturer_id, stock, min_stock, created_at, updated_at) VALUES
    ('p-nac', 'Acetilcisteina (NAC) 60 cápsulas Equaliv', 'm1', 50, 5, '{$now}', '{$now}'),
    ('p-nqi100', 'NQI 100 Caps.', 'm3', 657, 5, '{$now}', '{$now}'),
    ('p-nqi60', 'NQI 60 cápsulas', 'm3', 200, 5, '{$now}', '{$now}'),
    ('p-cloreto', 'Cloreto de Magnésio PA', 'm3', 15, 5, '{$now}', '{$now}'),
    ('p-low', 'Produto Estoque Baixo', 'm1', 2, 5, '{$now}', '{$now}');
");

$service = new SalesImportService($pdo);

// 1. Test seed from produtos_agrupados.csv
$csvPath = __DIR__ . '/../outputs/produtos/produtos_agrupados.csv';
$seedRes = $service->seedFromGroupedCsv($csvPath, 1);
assertEquals(100, $seedRes['inserted'], 'Expected 100 unique codes seeded from CSV');
assertTrue($seedRes['needs_confirmation'] > 0, 'Expected some codes flagged for confirmation');

// Verify leading zero preserved on 0001F
$zeroCode = $pdo->query("SELECT external_code FROM product_code_mappings WHERE external_code = '0001F'")->fetchColumn();
assertEquals('0001F', $zeroCode, 'Leading zeros must be preserved');

// Verify NQI 100 cápsulas is flagged for confirmation (note: "Conferir fabricante dos registros sem marca")
$nqiNeedsConf = $pdo->query("SELECT needs_confirmation FROM product_code_mappings WHERE external_code = 'NQ'")->fetchColumn();
assertEquals(1, (int)$nqiNeedsConf, 'NQ must require confirmation before first use');

// 2. Test parsing real .xls file if present, and vendas_origem.xlsx
$xlsPath = is_file('/tmp/rel_nota_prod.xls')
    ? '/tmp/rel_nota_prod.xls'
    : 'C:\\Users\\Admin\\Downloads\\rel_nota_prod_2026-11-26-08-59-36 (2).xls';
if (is_file($xlsPath)) {
    $parsedXls = $service->parseSpreadsheet($xlsPath, 'rel_nota_prod_2026-11-26-08-59-36 (2).xls');
    assertEquals(106, count($parsedXls['rows']), 'XLS should have 106 data rows');
    assertEquals(false, $parsedXls['has_sale_identifiers'], 'XLS has no sale identifier column');
}

$xlsxPath = __DIR__ . '/../vendas_origem.xlsx';
$preview = $service->createPreviewFromFile($xlsxPath, 'vendas_origem.xlsx', '', '1');
assertEquals(106, $preview['summary']['total_rows'], 'XLSX should have 106 data rows');

// NQI 100 must NOT be in grouped_matched yet because needs_confirmation = 1
$matchedIds = array_column($preview['grouped_matched'], 'product_id');
assertTrue(!in_array('p-nqi100', $matchedIds, true), 'NQI 100 must stay pending until confirmed');

// 3. Confirm NQ mapping and check it groups properly
$nqMappingId = $pdo->query("SELECT id FROM product_code_mappings WHERE external_code = 'NQ'")->fetchColumn();
$service->saveMapping('NQ', 'p-nqi100', '', 'NQI 100 cápsulas', null, 'Confirmado teste', true, 1, $nqMappingId);
$service->saveMapping('203cd', 'p-nac', '', 'Acetilcisteina ( NAC)  60 cápsulas Equaliv', null, 'OK', true, 1);

$preview2 = $service->recalculatePreview($preview['import']['id']);
$matchedById = [];
foreach ($preview2['grouped_matched'] as $g) {
    $matchedById[$g['product_id']] = $g;
}
assertTrue(isset($matchedById['p-nac']), 'NAC should be matched');
assertTrue($matchedById['p-nac']['total_quantity'] >= 9, 'NAC total quantity should include 203cd (9)');

// Confirm all 5 codes of NQI 100 cápsulas and verify exact sum = 309 (matching produtos_agrupados.csv)
foreach (['MLB4764120853_0', 'MLB4764399467_0', 'MLB4764148861_0', 'MLB860873168_36578800923_0'] as $nqiCode) {
    $mId = $pdo->query("SELECT id FROM product_code_mappings WHERE external_code = '{$nqiCode}'")->fetchColumn();
    $service->saveMapping($nqiCode, 'p-nqi100', '', 'NQI 100 cápsulas', null, 'Confirmado teste', true, 1, $mId ?: null);
}
$preview3 = $service->recalculatePreview($preview['import']['id']);
$nqiGroup = null;
foreach ($preview3['grouped_matched'] as $g) {
    if ($g['product_id'] === 'p-nqi100') {
        $nqiGroup = $g;
        break;
    }
}
assertTrue($nqiGroup !== null, 'NQI 100 should be grouped');
assertEquals(309, $nqiGroup['total_quantity'], 'NQI 100 total quantity must match produtos_agrupados.csv (309)');

// 4. Confirm import (with duplicate acknowledgment since file has no sale IDs)
$resConfirm = $service->confirmImport($preview['import']['id'], ['p-nqi100'], true, '1');
assertEquals(309, $resConfirm['processed_quantity'], 'Should deduct 309 units of NQI 100');
$nqiStockAfter = (int)$pdo->query("SELECT stock FROM products WHERE id = 'p-nqi100'")->fetchColumn();
assertEquals(348, $nqiStockAfter, 'NQI 100 stock should drop from 657 to 348');

// 5. Re-import same file -> must detect previous_same_file
$previewDup = $service->createPreviewFromFile($xlsxPath, 'vendas_origem.xlsx', '', '1');
assertTrue($previewDup['summary']['previous_same_file'] !== null, 'Re-importing same file must trigger duplicate warning');

// 6. Store + Code isolation, ambiguous code, invalid quantity, insufficient stock, duplicate sale ID
$service->saveMapping('DUP01', 'p-nqi60', 'LOJA_A', 'NQI 60 cápsulas', 'NQI 60 cápsulas', null, true, 1);
$service->saveMapping('DUP01', 'p-cloreto', 'LOJA_B', 'Cloreto de Magnésio PA', 'Cloreto de Magnésio PA', null, true, 1);

// Create ambiguous mapping for AMB01 in global store
$pdo->exec("
    INSERT INTO product_code_mappings (id, store_code, external_code, product_id, needs_confirmation, is_active, created_at, updated_at) VALUES
    ('amb-1', '', 'AMB01', 'p-nqi60', 0, 1, '{$now}', '{$now}'),
    ('amb-2', '', 'AMB01', 'p-cloreto', 0, 1, '{$now}', '{$now}');
");
$service->saveMapping('LOW01', 'p-low', '', 'Produto Estoque Baixo', 'Produto Estoque Baixo', null, true, 1);

$tmpCsv = sys_get_temp_dir() . '/test_sales_edge.csv';
file_put_contents($tmpCsv, implode("\n", [
    'Produto;Código;Quantidade;Loja;Pedido',
    'NQI 60 cápsulas;DUP01;5;LOJA_A;PED-100',
    'Cloreto de Magnésio PA;DUP01;3;LOJA_B;PED-101',
    'Ambiguo;AMB01;1;;PED-102',
    'Desconhecido;UNK999;2;;PED-103',
    'Qtd Invalida;DUP01;-3;LOJA_A;PED-104',
    'Produto Estoque Baixo;LOW01;10;;PED-105',
]));

$edgePreview = $service->createPreviewFromFile($tmpCsv, 'test_sales_edge.csv', '', '1');
assertEquals(3, $edgePreview['summary']['recognized_products_count'], 'LOJA_A, LOJA_B and LOW01 should be recognized');
assertEquals(1, $edgePreview['summary']['insufficient_stock_count'], 'LOW01 should be insufficient stock');
assertEquals(2, $edgePreview['summary']['pending_rows_count'], 'AMB01 and UNK999 should be pending');
assertEquals(1, $edgePreview['summary']['error_rows_count'], 'Negative qty should be in error_rows');

// Confirm valid items (LOJA_A and LOJA_B)
$edgeConfirm = $service->confirmImport($edgePreview['import']['id'], [], false, '1');
assertEquals(8, $edgeConfirm['processed_quantity'], 'Should process 5 + 3 = 8 units');
assertEquals(1, $edgeConfirm['skipped_insufficient'], 'Should skip LOW01 due to insufficient stock');

// Re-import PED-100 -> must flag duplicate_sale
$edgePreview2 = $service->createPreviewFromFile($tmpCsv, 'test_sales_edge_2.csv', '', '1');
$dupSaleItems = array_filter($edgePreview2['error_items'], static fn($i) => $i['status'] === 'duplicate_sale');
assertEquals(2, count($dupSaleItems), 'PED-100 and PED-101 must be flagged as duplicate_sale');

// 7. Editing a mapping must NOT alter past sales_import_items or inventory_movements
$service->saveMapping('DUP01', 'p-nac', 'LOJA_A', 'Acetilcisteina', null, 'Alterado depois', true, 1);
$pastProduct = $pdo->query("SELECT product_id FROM sales_import_items WHERE sale_identifier = 'PED-100' AND status = 'processed'")->fetchColumn();
assertEquals('p-nqi60', $pastProduct, 'Past processed item must keep original product_id');

@unlink($tmpCsv);
echo "ALL SALES IMPORT TESTS PASSED SUCCESSFULLY!\n";
