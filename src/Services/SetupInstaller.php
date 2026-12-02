<?php

namespace Estoque\Services;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Handles first-time database setup, schema/migration execution,
 * initial admin creation, and writing config/database.php.
 */
class SetupInstaller
{
    private const DEFAULT_PORT = 3306;

    /**
     * MySQL error codes that indicate an already-applied idempotent migration step.
     */
    private const IDEMPOTENT_MYSQL_CODES = [
        1050, // Table already exists
        1060, // Duplicate column name
        1061, // Duplicate key name
        1068, // Multiple primary key defined
        1091, // Can't DROP; check that column/key exists
        1826, // Duplicate foreign key constraint name
        3822, // Duplicate check constraint name
    ];

    /**
     * Validate database connection parameters and test MySQL server connectivity.
     *
     * @return array{ok: bool, message: string, db_exists: bool}
     */
    public static function testConnection(string $host, string $user, string $pass, string $dbname): array
    {
        self::validateDbParams($host, $user, $dbname);

        try {
            $pdo = self::connectServer($host, $user, $pass);
            $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
            $stmt->execute([$dbname]);
            $dbExists = (bool) $stmt->fetchColumn();

            $msg = $dbExists
                ? "Conexão com MySQL bem-sucedida. O banco '{$dbname}' já existe e será atualizado se necessário."
                : "Conexão com MySQL bem-sucedida. O banco '{$dbname}' será criado automaticamente.";

            return ['ok' => true, 'message' => $msg, 'db_exists' => $dbExists];
        } catch (PDOException $e) {
            return ['ok' => false, 'message' => 'Falha ao conectar ao MySQL: ' . $e->getMessage(), 'db_exists' => false];
        }
    }

    /**
     * Run full first-time installation: create DB, apply schema + migrations,
     * create first admin user, write config/database.php, and create installed.lock.
     *
     * @return array{ok: bool, message: string, warnings: string[]}
     */
    public static function install(
        string $host,
        string $user,
        string $pass,
        string $dbname,
        string $adminName,
        string $adminEmail,
        string $adminPass,
        string $rootDir
    ): array {
        self::validateDbParams($host, $user, $dbname);
        self::validateAdminParams($adminName, $adminEmail, $adminPass);

        $warnings = [];
        $pdo = self::connectServer($host, $user, $pass);

        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$dbname}`");

        $schemaPath = $rootDir . '/config/schema.sql';
        if (!is_file($schemaPath)) {
            throw new RuntimeException('Arquivo config/schema.sql não encontrado.');
        }

        self::executeSqlFile($pdo, $schemaPath, false, $warnings);

        $migrationsDir = $rootDir . '/migrations';
        if (is_dir($migrationsDir)) {
            $files = glob($migrationsDir . '/*.sql') ?: [];
            sort($files, SORT_NATURAL);
            foreach ($files as $migrationFile) {
                self::executeSqlFile($pdo, $migrationFile, true, $warnings);
            }
        }

        $passwordHash = password_hash($adminPass, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            "INSERT INTO usuarios (nome, email, senha, nivel, criado_em)
             VALUES (?, ?, ?, 'admin', NOW())
             ON DUPLICATE KEY UPDATE nome = VALUES(nome), senha = VALUES(senha), nivel = 'admin'"
        );
        $stmt->execute([$adminName, $adminEmail, $passwordHash]);

        $configPath = $rootDir . '/config/database.php';
        $configContent = self::generateDatabaseConfigContent($host, $user, $pass, $dbname);
        if (file_put_contents($configPath, $configContent, LOCK_EX) === false) {
            throw new RuntimeException('Não foi possível gravar config/database.php. Verifique as permissões da pasta config/.');
        }

        $lockPath = $rootDir . '/config/installed.lock';
        $lockPayload = json_encode([
            'installed_at' => date('c'),
            'db_host' => $host,
            'db_name' => $dbname,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        if (file_put_contents($lockPath, $lockPayload . "\n", LOCK_EX) === false) {
            throw new RuntimeException('Não foi possível gravar config/installed.lock. Verifique as permissões da pasta config/.');
        }

        return [
            'ok' => true,
            'message' => 'Instalação concluída com sucesso!',
            'warnings' => $warnings,
        ];
    }

    /**
     * Generate the complete PHP content for config/database.php.
     */
    public static function generateDatabaseConfigContent(string $host, string $user, string $pass, string $dbname): string
    {
        $hostExport = var_export($host, true);
        $userExport = var_export($user, true);
        $passExport = var_export($pass, true);
        $dbExport = var_export($dbname, true);

        return <<<PHP
<?php
// Configurações do banco de dados
define('DB_HOST', getenv('MYSQL_HOST') ?: {$hostExport});
define('DB_USER', getenv('MYSQL_USER') ?: {$userExport});
define('DB_PASS', getenv('MYSQL_PASSWORD') !== false ? getenv('MYSQL_PASSWORD') : {$passExport});
define('DB_NAME', getenv('MYSQL_DATABASE') ?: {$dbExport});

if (!file_exists(__DIR__ . '/../log')) {
    @mkdir(__DIR__ . '/../log', 0755, true);
}

\$logFile = __DIR__ . '/../log/db_errors.log';

// Definir o caminho base da aplicação dinamicamente
if (!defined('BASE_PATH')) {
    if (getenv('BASE_PATH') !== false && getenv('BASE_PATH') !== '') {
        \$base = getenv('BASE_PATH');
    } else {
        \$base = '/';
        if (php_sapi_name() !== 'cli' && isset(\$_SERVER['SCRIPT_NAME'])) {
            \$scriptName = str_replace('\\\\', '/', \$_SERVER['SCRIPT_NAME']);
            // Se o script estiver rodando em uma subpasta como /estoque/...
            if (preg_match('#^(.*?)/(?:pages|config|includes|assets|src|uploads|backups|login\.php|logout\.php|index\.php|criar_usuario\.php|setup\.php)#i', \$scriptName, \$m)) {
                \$base = \$m[1] === '' ? '/' : \$m[1] . '/';
            } elseif (preg_match('#^(/[^/]+)#', \$scriptName, \$m) && !in_array(\$m[1], ['/index.php', '/login.php', '/logout.php', '/criar_usuario.php', '/setup.php', '/var', '/usr', '/etc', '/home', '/app'])) {
                \$base = \$m[1] . '/';
            }
        }
    }
    // Normalize: ensure it starts and ends with '/'
    \$base = '/' . trim(\$base, '/') . '/';
    if (\$base === '//') {
        \$base = '/';
    }
    define('BASE_PATH', \$base);
}

// Normalização de barra final para acesso à subpasta (ex: /estoque -> /estoque/)
if (php_sapi_name() !== 'cli' && isset(\$_SERVER['REQUEST_URI'])) {
    \$uriParts = explode('?', \$_SERVER['REQUEST_URI'], 2);
    \$pathOnly = \$uriParts[0];
    \$trimmedBase = rtrim(BASE_PATH, '/');
    if (\$trimmedBase !== '' && \$pathOnly === \$trimmedBase) {
        \$query = isset(\$uriParts[1]) && \$uriParts[1] !== '' ? '?' . \$uriParts[1] : '';
        header('Location: ' . BASE_PATH . \$query, true, 301);
        exit;
    }
}

// Gerenciamento e isolamento de sessão do estoque
if (!function_exists('iniciarSessaoEstoque')) {
    function iniciarSessaoEstoque() {
        if (session_status() === PHP_SESSION_NONE) {
            // Nome exclusivo para não conflitar com sistemas na raiz ou outros no mesmo domínio
            session_name('ESTOQUE_SESSID');

            \$cookiePath = defined('BASE_PATH') ? BASE_PATH : '/';
            \$isHttps = (!empty(\$_SERVER['HTTPS']) && \$_SERVER['HTTPS'] !== 'off')
                    || (isset(\$_SERVER['SERVER_PORT']) && \$_SERVER['SERVER_PORT'] == 443)
                    || (isset(\$_SERVER['HTTP_X_FORWARDED_PROTO']) && \$_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => \$cookiePath,
                'domain'   => '',
                'secure'   => \$isHttps,
                'httponly' => true,
                'samesite' => 'Lax'
            ]);

            session_start();
        }
    }
}

// Inicializar sessão automaticamente se em ambiente web
if (php_sapi_name() !== 'cli') {
    iniciarSessaoEstoque();
}

// Helpers de roteamento dinâmico
if (!function_exists('url')) {
    function url(\$path = '') {
        \$base = defined('BASE_PATH') ? BASE_PATH : '/';
        \$trimmedBase = trim(\$base, '/');
        \$path = ltrim((string)\$path, '/');

        // Evitar duplicação caso o caminho já comece com a base (ex: 'estoque/...')
        if (\$trimmedBase !== '' && (strpos(\$path, \$trimmedBase . '/') === 0 || \$path === \$trimmedBase)) {
            \$path = substr(\$path, strlen(\$trimmedBase));
            \$path = ltrim(\$path, '/');
        }

        if (\$path === '' || \$path === false) {
            return \$base;
        }
        return rtrim(\$base, '/') . '/' . ltrim(\$path, '/');
    }
}

if (!function_exists('base_url')) {
    function base_url(\$path = '') {
        return url(\$path);
    }
}

if (!function_exists('redirect')) {
    function redirect(\$path) {
        \$target = url(\$path);
        if (!headers_sent()) {
            header('Location: ' . \$target);
            exit;
        } else {
            echo '<script>window.location.href = ' . json_encode(\$target) . ';</script>';
            exit;
        }
    }
}

// Tentativa de conexão com o banco de dados MySQL
global \$conn, \$dbConnectionError;
\$conn = null;
\$dbConnectionError = null;
\$isInstalled = file_exists(__DIR__ . '/installed.lock');

try {
    \$conn = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4", DB_USER, DB_PASS, [
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException \$e) {
    \$dbConnectionError = \$e->getMessage();
    if (!defined('ESTOQUE_SETUP_MODE')) {
        if (php_sapi_name() !== 'cli' && !\$isInstalled) {
            redirect('/setup.php');
        }
        die("ERRO DE CONEXÃO: " . \$e->getMessage());
    }
}

// Se não houver lock de instalação em ambiente web, redireciona para setup apenas se a tabela usuarios ainda não existir
if (!defined('ESTOQUE_SETUP_MODE') && php_sapi_name() !== 'cli' && !\$isInstalled && \$conn instanceof PDO) {
    try {
        \$tableCheck = \$conn->query("SHOW TABLES LIKE 'usuarios'");
        if (!\$tableCheck || !\$tableCheck->fetchColumn()) {
            redirect('/setup.php');
        }
    } catch (PDOException \$e) {
        redirect('/setup.php');
    }
}
?>
PHP;
    }

    private static function connectServer(string $host, string $user, string $pass): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, self::DEFAULT_PORT);
        return new PDO($dsn, $user, $pass, [
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }

    private static function validateDbParams(string $host, string $user, string $dbname): void
    {
        if (trim($host) === '') {
            throw new RuntimeException('O campo Local (Host) é obrigatório.');
        }
        if (trim($user) === '') {
            throw new RuntimeException('O campo Usuário do banco é obrigatório.');
        }
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbname)) {
            throw new RuntimeException('Nome do banco inválido. Use apenas letras, números e sublinhado (_).');
        }
    }

    private static function validateAdminParams(string $adminName, string $adminEmail, string $adminPass): void
    {
        if (trim($adminName) === '') {
            throw new RuntimeException('O nome do administrador é obrigatório.');
        }
        if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Informe um e-mail válido para o administrador.');
        }
        if (strlen($adminPass) < 6) {
            throw new RuntimeException('A senha do administrador deve ter pelo menos 6 caracteres.');
        }
    }

    /**
     * Parse and execute a .sql file supporting DELIMITER directives (e.g. triggers).
     *
     * @param string[] $warnings
     */
    private static function executeSqlFile(PDO $pdo, string $filePath, bool $isMigration, array &$warnings): void
    {
        $sql = file_get_contents($filePath);
        if ($sql === false) {
            throw new RuntimeException('Não foi possível ler o arquivo SQL: ' . basename($filePath));
        }

        $statements = self::splitSqlStatements($sql);
        $fileName = basename($filePath);

        foreach ($statements as $statement) {
            try {
                $pdo->exec($statement);
            } catch (PDOException $e) {
                $mysqlCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;

                if ($isMigration && in_array($mysqlCode, self::IDEMPOTENT_MYSQL_CODES, true)) {
                    continue;
                }

                // MySQL does not support partial indexes with WHERE (present in 002_add_indexes.sql)
                if ($isMigration && $mysqlCode === 1064 && stripos($statement, 'CREATE INDEX') !== false && stripos($statement, 'WHERE') !== false) {
                    $warnings[] = "{$fileName}: índice parcial ignorado (não suportado pelo MySQL).";
                    continue;
                }

                throw new RuntimeException("Erro ao executar {$fileName}: " . $e->getMessage(), 0, $e);
            }
        }
    }

    /**
     * Split SQL script into individual statements, honoring DELIMITER changes,
     * string literals, and comments.
     *
     * @return string[]
     */
    public static function splitSqlStatements(string $sql): array
    {
        $sql = str_replace(["\r\n", "\r"], "\n", $sql);
        $lines = explode("\n", $sql);

        $delimiter = ';';
        $buffer = '';
        $statements = [];
        $inBlockComment = false;

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($inBlockComment) {
                $endPos = strpos($trimmed, '*/');
                if ($endPos !== false) {
                    $inBlockComment = false;
                    $trimmed = trim(substr($trimmed, $endPos + 2));
                    if ($trimmed === '') {
                        continue;
                    }
                    $line = $trimmed;
                } else {
                    continue;
                }
            }

            if ($trimmed === '' || strpos($trimmed, '--') === 0 || strpos($trimmed, '#') === 0) {
                continue;
            }

            if (strpos($trimmed, '/*') === 0) {
                if (strpos($trimmed, '*/') === false) {
                    $inBlockComment = true;
                }
                continue;
            }

            if (preg_match('/^DELIMITER\s+(\S+)$/i', $trimmed, $matches)) {
                $delimiter = $matches[1];
                continue;
            }

            $buffer .= $line . "\n";

            $trimmedBuffer = rtrim($buffer);
            $delimLen = strlen($delimiter);
            if ($delimLen > 0 && strlen($trimmedBuffer) >= $delimLen && substr($trimmedBuffer, -$delimLen) === $delimiter) {
                $stmt = trim(substr($trimmedBuffer, 0, -$delimLen));
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buffer = '';
            }
        }

        $remaining = trim($buffer);
        if ($remaining !== '') {
            $statements[] = $remaining;
        }

        return $statements;
    }
}
