<?php
require_once __DIR__ . '/../../includes/funcoes.php';
require_once __DIR__ . '/../../includes/backup_helper.php';
require_once __DIR__ . '/../../config/database.php';

verificarLogin();
verificarAdmin();

$redirectUrl = (defined('BASE_PATH') ? rtrim(BASE_PATH, '/') : '') . '/pages/backup/index.php';
exigirCsrf($redirectUrl);

$confirmacao = strtoupper(trim($_POST['confirmacao_texto'] ?? ''));
if ($confirmacao !== 'LIMPAR') {
    $_SESSION['mensagem'] = mensagem('danger', 'Confirmação inválida. Digite LIMPAR para executar a limpeza do banco de dados.');
    header("Location: $redirectUrl");
    exit;
}

$diretorioBackup = dirname(__DIR__, 2) . '/backups/';
$nomeBackup = 'backup_pre_limpeza_' . date('Y-m-d_H-i-s') . '.sql';
$caminhoBackup = $diretorioBackup . $nomeBackup;

try {
    // Gerar backup automático de segurança antes de limpar o banco
    gerarBackupSql($conn, $caminhoBackup);

    $tabelasParaLimpar = [
        'sales_import_items',
        'sales_imports',
        'product_code_mappings',
        'inventory_movements',
        'notifications',
        'products',
        'manufacturers',
        'replenishment_settings',
    ];

    $tabelasExistentes = $conn->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $conn->exec('SET FOREIGN_KEY_CHECKS=0');

    try {
        foreach ($tabelasParaLimpar as $tabela) {
            if (in_array($tabela, $tabelasExistentes, true)) {
                $conn->exec("DELETE FROM `{$tabela}`");
            }
        }

        // Preservar usuários administradores e o usuário atual
        $usuarioAtualId = (int) ($_SESSION['usuario_id'] ?? 0);
        $stmt = $conn->prepare("DELETE FROM usuarios WHERE nivel <> 'admin' AND id <> ?");
        $stmt->execute([$usuarioAtualId]);
    } finally {
        $conn->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    $_SESSION['mensagem'] = mensagem(
        'success',
        'Banco de dados limpo com sucesso (usuários administradores preservados). Backup de segurança gerado: ' . htmlspecialchars($nomeBackup)
    );
} catch (Throwable $e) {
    error_log('Erro ao limpar banco de dados: ' . $e->getMessage());
    $_SESSION['mensagem'] = mensagem('danger', 'Erro ao limpar o banco de dados: ' . htmlspecialchars($e->getMessage()));
}

header("Location: $redirectUrl");
exit;
