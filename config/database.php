<?php
// Configurações do banco de dados
define('DB_HOST', getenv('MYSQL_HOST') ?: 'localhost');
define('DB_USER', getenv('MYSQL_USER') ?: 'root');
define('DB_PASS', getenv('MYSQL_PASSWORD') ?: 'root_password');
define('DB_NAME', getenv('MYSQL_DATABASE') ?: 'estoque_db');

if (!file_exists(__DIR__ . '/../log')) {
    mkdir(__DIR__ . '/../log', 0755, true);
}

$logFile = __DIR__ . '/../log/db_errors.log';

// Tentativa de conexão com o banco de dados MySQL
global $conn, $dbConnectionError;
$conn = null;
$dbConnectionError = null;
$isInstalled = file_exists(__DIR__ . '/installed.lock');

try {
    $conn = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4", DB_USER, DB_PASS, [
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch(PDOException $e) {
    $dbConnectionError = $e->getMessage();
    if (!defined('ESTOQUE_SETUP_MODE')) {
        if (php_sapi_name() !== 'cli' && !$isInstalled) {
            // Definir BASE_PATH/url() abaixo se ainda não existir; adiamos o redirect para após os helpers
            $needsSetupRedirect = true;
        } else {
            die("ERRO DE CONEXÃO: " . $e->getMessage());
        }
    }
}

// Definir o caminho base da aplicação dinamicamente
if (!defined('BASE_PATH')) {
    if (getenv('BASE_PATH') !== false && getenv('BASE_PATH') !== '') {
        $base = getenv('BASE_PATH');
    } else {
        $base = '/';
        if (php_sapi_name() !== 'cli' && isset($_SERVER['SCRIPT_NAME'])) {
            $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME']);
            // Se o script estiver rodando em uma subpasta como /estoque/...
            if (preg_match('#^(.*?)/(?:pages|config|includes|assets|src|uploads|backups|login\.php|logout\.php|index\.php|criar_usuario\.php|setup\.php)#i', $scriptName, $m)) {
                $base = $m[1] === '' ? '/' : $m[1] . '/';
            } elseif (preg_match('#^(/[^/]+)#', $scriptName, $m) && !in_array($m[1], ['/index.php', '/login.php', '/logout.php', '/criar_usuario.php', '/setup.php', '/var', '/usr', '/etc', '/home', '/app'])) {
                $base = $m[1] . '/';
            }
        }
    }
    // Normalize: ensure it starts and ends with '/'
    $base = '/' . trim($base, '/') . '/';
    if ($base === '//') {
        $base = '/';
    }
    define('BASE_PATH', $base);
}

// Normalização de barra final para acesso à subpasta (ex: /estoque -> /estoque/)
if (php_sapi_name() !== 'cli' && isset($_SERVER['REQUEST_URI'])) {
    $uriParts = explode('?', $_SERVER['REQUEST_URI'], 2);
    $pathOnly = $uriParts[0];
    $trimmedBase = rtrim(BASE_PATH, '/');
    if ($trimmedBase !== '' && $pathOnly === $trimmedBase) {
        $query = isset($uriParts[1]) && $uriParts[1] !== '' ? '?' . $uriParts[1] : '';
        header('Location: ' . BASE_PATH . $query, true, 301);
        exit;
    }
}

// Gerenciamento e isolamento de sessão do estoque
if (!function_exists('iniciarSessaoEstoque')) {
    function iniciarSessaoEstoque() {
        if (session_status() === PHP_SESSION_NONE) {
            // Nome exclusivo para não conflitar com sistemas na raiz ou outros no mesmo domínio
            session_name('ESTOQUE_SESSID');

            $cookiePath = defined('BASE_PATH') ? BASE_PATH : '/';
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                    || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
                    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => $cookiePath,
                'domain'   => '',
                'secure'   => $isHttps,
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
    function url($path = '') {
        $base = defined('BASE_PATH') ? BASE_PATH : '/';
        $trimmedBase = trim($base, '/');
        $path = ltrim((string)$path, '/');
        
        // Evitar duplicação caso o caminho já comece com a base (ex: 'estoque/...')
        if ($trimmedBase !== '' && (strpos($path, $trimmedBase . '/') === 0 || $path === $trimmedBase)) {
            $path = substr($path, strlen($trimmedBase));
            $path = ltrim($path, '/');
        }
        
        if ($path === '' || $path === false) {
            return $base;
        }
        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }
}

if (!function_exists('base_url')) {
    function base_url($path = '') {
        return url($path);
    }
}

if (!function_exists('redirect')) {
    function redirect($path) {
        $target = url($path);
        if (!headers_sent()) {
            header('Location: ' . $target);
            exit;
        } else {
            echo '<script>window.location.href = ' . json_encode($target) . ';</script>';
            exit;
        }
    }
}

if (!empty($needsSetupRedirect)) {
    redirect('/setup.php');
}

if (!defined('ESTOQUE_SETUP_MODE') && php_sapi_name() !== 'cli' && !$isInstalled && $conn instanceof PDO) {
    try {
        $tableCheck = $conn->query("SHOW TABLES LIKE 'usuarios'");
        if (!$tableCheck || !$tableCheck->fetchColumn()) {
            redirect('/setup.php');
        }
    } catch (PDOException $e) {
        redirect('/setup.php');
    }
}
?>