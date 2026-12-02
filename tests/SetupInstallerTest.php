<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Services/SetupInstaller.php';

use Estoque\Services\SetupInstaller;

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

// 1. Test splitSqlStatements with DELIMITER // (triggers) and comments
$sampleSql = <<<SQL
-- Comment line
/* Multi-line
   comment */
CREATE TABLE t1 (id INT PRIMARY KEY);

DELIMITER //
DROP TRIGGER IF EXISTS trg_test//
CREATE TRIGGER trg_test AFTER INSERT ON t1
FOR EACH ROW
BEGIN
    UPDATE t1 SET id = id;
END//
DELIMITER ;

INSERT INTO t1 VALUES (1);
SQL;

$statements = SetupInstaller::splitSqlStatements($sampleSql);
assertTrue(count($statements) === 4, 'Expected 4 statements from DELIMITER sample, got ' . count($statements));
assertTrue(strpos($statements[0], 'CREATE TABLE t1') === 0, 'First statement should be CREATE TABLE');
assertTrue(strpos($statements[1], 'DROP TRIGGER IF EXISTS trg_test') === 0, 'Second statement should be DROP TRIGGER');
assertTrue(strpos($statements[2], 'CREATE TRIGGER trg_test') === 0 && strpos($statements[2], 'END') !== false, 'Third statement should be full CREATE TRIGGER');
assertTrue(strpos($statements[3], 'INSERT INTO t1') === 0, 'Fourth statement should be INSERT');

// 2. Test splitting actual migrations/003_stock_triggers.sql
$triggersSql = file_get_contents(__DIR__ . '/../migrations/003_stock_triggers.sql');
assertTrue($triggersSql !== false, 'Should read 003_stock_triggers.sql');
$triggerStatements = SetupInstaller::splitSqlStatements($triggersSql);
assertTrue(count($triggerStatements) >= 6, 'Expected at least 6 statements in 003_stock_triggers.sql');

// 3. Test generateDatabaseConfigContent produces valid PHP with escaped values
$generated = SetupInstaller::generateDatabaseConfigContent('db.local', 'app_user', "p'ass\\123", 'estoque_prod');
assertTrue(strpos($generated, "'db.local'") !== false, 'Generated config should contain host');
assertTrue(strpos($generated, "'app_user'") !== false, 'Generated config should contain user');
assertTrue(strpos($generated, "'estoque_prod'") !== false, 'Generated config should contain dbname');
assertTrue(strpos($generated, 'ESTOQUE_SETUP_MODE') !== false, 'Generated config should check ESTOQUE_SETUP_MODE');
assertTrue(strpos($generated, 'installed.lock') !== false, 'Generated config should check installed.lock');

$tmpFile = tempnam(sys_get_temp_dir(), 'dbcfg_');
file_put_contents($tmpFile, $generated);
$lintOut = [];
$lintExit = 0;
exec('php -l ' . escapeshellarg($tmpFile) . ' 2>&1', $lintOut, $lintExit);
unlink($tmpFile);
assertTrue($lintExit === 0, 'Generated database.php failed php -l: ' . implode("\n", $lintOut));

// 4. Test invalid DB name validation
$threw = false;
try {
    SetupInstaller::testConnection('localhost', 'root', '', 'bad-db-name;DROP');
} catch (RuntimeException $e) {
    $threw = true;
}
assertTrue($threw, 'Invalid DB name must throw RuntimeException');

echo "OK: SetupInstallerTest passed all assertions.\n";
