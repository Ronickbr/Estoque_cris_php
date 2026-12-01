<?php
require_once __DIR__ . '/../../includes/funcoes.php';
require_once __DIR__ . '/../../config/database.php';

// Verificar se usuário está logado e é admin
verificarLogin();
verificarAdmin();

$redirectUrl = (defined('BASE_PATH') ? rtrim(BASE_PATH, '/') : '') . '/pages/backup/index.php';
exigirCsrf($redirectUrl);

// Diretório para armazenar backups
$diretorioBackup = dirname(__DIR__, 2) . '/backups/';

// Verificar se o diretório existe
if (!file_exists($diretorioBackup)) {
    $_SESSION['mensagem'] = mensagem('warning', 'Diretório de backups não encontrado.');
    header("Location: $redirectUrl");
    exit;
}

// Listar todos os backups (SQL e JSON)
$arquivos = glob($diretorioBackup . '*.{sql,json}', GLOB_BRACE);

// Manter apenas o backup mais recente de cada tipo
$ultimoSQL = null;
$ultimaDataSQL = 0;
$ultimoJSON = null;
$ultimaDataJSON = 0;

foreach ($arquivos as $arquivo) {
    $data = filemtime($arquivo);
    $extensao = strtolower(pathinfo($arquivo, PATHINFO_EXTENSION));
    
    if ($extensao === 'sql' && $data > $ultimaDataSQL) {
        $ultimoSQL = $arquivo;
        $ultimaDataSQL = $data;
    } else if ($extensao === 'json' && $data > $ultimaDataJSON) {
        $ultimoJSON = $arquivo;
        $ultimaDataJSON = $data;
    }
}

// Contador de arquivos excluídos e falhas
$excluidos = 0;
$falhas = 0;

// Excluir todos os backups, exceto os mais recentes
foreach ($arquivos as $arquivo) {
    if ($arquivo !== $ultimoSQL && $arquivo !== $ultimoJSON) {
        if (!is_writable($arquivo)) {
            @chmod($arquivo, 0666);
        }
        if (@unlink($arquivo)) {
            $excluidos++;
        } else {
            $falhas++;
            error_log('Falha ao excluir backup antigo: ' . $arquivo);
        }
    }
}

// Mensagem de resultado
if ($excluidos > 0 && $falhas === 0) {
    $_SESSION['mensagem'] = mensagem('success', $excluidos . ' backup(s) antigo(s) excluído(s) com sucesso.');
} elseif ($excluidos > 0 && $falhas > 0) {
    $_SESSION['mensagem'] = mensagem('warning', $excluidos . ' backup(s) antigo(s) excluído(s), mas ' . $falhas . ' arquivo(s) não puderam ser removidos por falta de permissão.');
} elseif ($falhas > 0) {
    $_SESSION['mensagem'] = mensagem('danger', 'Não foi possível excluir ' . $falhas . ' backup(s) antigo(s) por falta de permissão no servidor.');
} else {
    $_SESSION['mensagem'] = mensagem('info', 'Não há backups antigos para excluir.');
}

// Redirecionar de volta
header("Location: $redirectUrl");
exit;
