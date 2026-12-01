<?php
require_once __DIR__ . '/../../includes/funcoes.php';
require_once __DIR__ . '/../../includes/backup_helper.php';
require_once __DIR__ . '/../../config/database.php';

verificarLogin();

try {
    $diretorioBackup = dirname(__DIR__, 2) . '/backups/';
    $arquivo = $diretorioBackup . 'backup_' . date('Y-m-d_H-i-s') . '.sql';

    gerarBackupSql($conn, $arquivo);

    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename=' . basename($arquivo));
    header('Content-Length: ' . filesize($arquivo));
    readfile($arquivo);
    exit;

} catch (Throwable $e) {
    $_SESSION['mensagem'] = mensagem('danger', 'Erro ao gerar backup: ' . $e->getMessage());
    redirect('/pages/backup/index.php');
    exit;
}
?>