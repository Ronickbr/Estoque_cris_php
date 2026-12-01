<?php
$titulo = 'Histórico de Importações de Vendas';
if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
} else {
    require_once __DIR__ . '/../../src/Services/StockService.php';
    require_once __DIR__ . '/../../src/Services/SalesImportService.php';
}
require_once __DIR__ . '/../../includes/funcoes.php';
require_once __DIR__ . '/../../config/database.php';

use Estoque\Services\SalesImportService;

verificarLogin();

$salesService = new SalesImportService($conn);
$detailId = trim((string)($_GET['id'] ?? ''));
$details = null;

if ($detailId !== '') {
    try {
        $details = $salesService->getImportDetails($detailId);
    } catch (Throwable $e) {
        $_SESSION['mensagem'] = mensagem('danger', $e->getMessage());
        redirect('/pages/vendas/historico.php');
    }
}

$imports = $salesService->listImports(50);

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
        <div>
            <h1 class="h3 mb-1"><i class="bi bi-clock-history me-2 text-primary"></i>Histórico de Importações de Vendas</h1>
            <p class="text-muted mb-0">Consulte importações anteriores, status de processamento e rastreabilidade das movimentações geradas.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= url('/pages/vendas/index.php') ?>" class="btn btn-primary">
                <i class="bi bi-cloud-upload me-1"></i> Nova Importação
            </a>
            <a href="<?= url('/pages/relatorios/index.php') ?>" class="btn btn-outline-secondary">
                <i class="bi bi-file-earmark-bar-graph me-1"></i> Ver Movimentações (Relatórios)
            </a>
        </div>
    </div>

    <?php if (isset($_SESSION['mensagem'])): ?>
        <?= $_SESSION['mensagem']; unset($_SESSION['mensagem']); ?>
    <?php endif; ?>

    <?php if ($details): 
        $imp = $details['import'];
        $items = $details['items'];
    ?>
    <div class="card shadow-sm mb-4 border-primary">
        <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
            <div>
                <h5 class="mb-0">Detalhes da Importação: <code><?= htmlspecialchars($imp['filename']) ?></code></h5>
                <small class="text-muted">
                    ID: <?= htmlspecialchars($imp['id']) ?> |
                    Enviado em <?= formatarData($imp['created_at']) ?> por <strong><?= htmlspecialchars($imp['user_name'] ?? 'Usuário #' . $imp['created_by']) ?></strong>
                    <?= $imp['confirmed_at'] ? ' | Confirmado em ' . formatarData($imp['confirmed_at']) : '' ?>
                </small>
            </div>
            <a href="<?= url('/pages/vendas/historico.php') ?>" class="btn btn-sm btn-outline-secondary">Fechar Detalhes</a>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Linha</th>
                            <th>Loja</th>
                            <th>Código</th>
                            <th>Nome na Planilha</th>
                            <th>Produto Oficial (no momento da baixa)</th>
                            <th class="text-center">Qtd</th>
                            <th>Status</th>
                            <th>Movimentação Gerada</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $it): ?>
                        <tr>
                            <td class="font-monospace"><?= (int)$it['row_number'] ?></td>
                            <td><?= $it['store_code'] !== '' ? htmlspecialchars($it['store_code']) : '<span class="text-muted">Global</span>' ?></td>
                            <td><code><?= htmlspecialchars($it['external_code']) ?></code></td>
                            <td><?= htmlspecialchars($it['original_name']) ?></td>
                            <td><?= !empty($it['product_name']) ? htmlspecialchars($it['product_name']) : '<span class="text-muted">-</span>' ?></td>
                            <td class="text-center fw-bold"><?= htmlspecialchars((string)$it['quantity_raw']) ?></td>
                            <td>
                                <?php
                                $badgeClass = 'bg-secondary';
                                if ($it['status'] === 'processed') $badgeClass = 'bg-success';
                                elseif (in_array($it['status'], ['insufficient_stock', 'invalid_quantity', 'duplicate_sale', 'failed'], true)) $badgeClass = 'bg-danger';
                                elseif (in_array($it['status'], ['pending_confirmation', 'unknown_code', 'ambiguous_code', 'name_mismatch'], true)) $badgeClass = 'bg-warning text-dark';
                                ?>
                                <span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($it['status']) ?></span>
                                <div class="small text-muted"><?= htmlspecialchars((string)$it['status_message']) ?></div>
                            </td>
                            <td>
                                <?php if (!empty($it['movement_id'])): ?>
                                    <code class="small"><?= htmlspecialchars(substr($it['movement_id'], 0, 8)) ?>...</code>
                                    <div class="small text-muted">Qtd mov: <?= (int)$it['movement_quantity'] ?></div>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Lista de Importações -->
    <div class="card shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Data</th>
                            <th>Arquivo</th>
                            <th>Loja</th>
                            <th>Usuário</th>
                            <th class="text-center">Linhas</th>
                            <th class="text-center">Qtd Baixada</th>
                            <th>Status</th>
                            <th>Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($imports)): ?>
                            <tr><td colspan="8" class="text-center py-4 text-muted">Nenhuma importação registrada ainda.</td></tr>
                        <?php else: ?>
                            <?php foreach ($imports as $imp): 
                                $badge = 'bg-secondary';
                                if ($imp['status'] === 'completed') $badge = 'bg-success';
                                elseif ($imp['status'] === 'partial') $badge = 'bg-warning text-dark';
                                elseif ($imp['status'] === 'preview') $badge = 'bg-info text-dark';
                                elseif ($imp['status'] === 'failed') $badge = 'bg-danger';
                            ?>
                            <tr>
                                <td><?= formatarData($imp['created_at']) ?></td>
                                <td><code><?= htmlspecialchars($imp['filename']) ?></code></td>
                                <td><?= $imp['store_code'] !== '' ? htmlspecialchars($imp['store_code']) : '<span class="text-muted">Global</span>' ?></td>
                                <td><?= htmlspecialchars($imp['user_name'] ?? 'Usuário #' . $imp['created_by']) ?></td>
                                <td class="text-center"><?= (int)$imp['total_rows'] ?></td>
                                <td class="text-center fw-bold"><?= (int)$imp['processed_quantity'] ?></td>
                                <td><span class="badge <?= $badge ?>"><?= htmlspecialchars($imp['status']) ?></span></td>
                                <td>
                                    <?php if ($imp['status'] === 'preview'): ?>
                                        <a href="<?= url('/pages/vendas/index.php?import_id=' . urlencode($imp['id'])) ?>" class="btn btn-sm btn-primary">
                                            <i class="bi bi-play-circle me-1"></i> Continuar Prévia
                                        </a>
                                    <?php else: ?>
                                        <a href="<?= url('/pages/vendas/historico.php?id=' . urlencode($imp['id'])) ?>" class="btn btn-sm btn-outline-info">
                                            <i class="bi bi-eye me-1"></i> Ver Detalhes
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
