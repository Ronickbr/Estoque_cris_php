<?php
$titulo = 'Vínculos de Códigos';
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
$usuarioIntId = isset($_SESSION['usuario_id']) ? (int)$_SESSION['usuario_id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exigirCsrf(url('/pages/vendas/vinculos.php'));
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'seed_csv') {
            $csvPath = __DIR__ . '/../../outputs/produtos/produtos_agrupados.csv';
            $res = $salesService->seedFromGroupedCsv($csvPath, $usuarioIntId);
            $_SESSION['mensagem'] = mensagem(
                'success',
                "Carga inicial concluída! {$res['inserted']} código(s) importado(s), {$res['skipped']} já existente(s), {$res['matched_products']} com produto sugerido, {$res['needs_confirmation']} pendente(s) de conferência."
            );
        } elseif ($action === 'save_mapping') {
            $mappingId = trim((string)($_POST['mapping_id'] ?? ''));
            $externalCode = (string)($_POST['external_code'] ?? '');
            $storeCode = (string)($_POST['store_code'] ?? '');
            $productId = trim((string)($_POST['product_id'] ?? ''));
            $notes = trim((string)($_POST['notes'] ?? ''));

            if ($productId === '') {
                throw new Exception('Selecione um produto oficial.');
            }

            $salesService->saveMapping(
                $externalCode,
                $productId,
                $storeCode,
                null,
                null,
                $notes !== '' ? $notes : null,
                true,
                $usuarioIntId,
                $mappingId !== '' ? $mappingId : null
            );
            $_SESSION['mensagem'] = mensagem('success', 'Vínculo salvo e confirmado para futuras importações (movimentações anteriores não são alteradas).');
        } elseif ($action === 'confirm_mapping') {
            $mappingId = trim((string)($_POST['mapping_id'] ?? ''));
            $salesService->confirmMapping($mappingId, $usuarioIntId);
            $_SESSION['mensagem'] = mensagem('success', 'Vínculo confirmado com sucesso!');
        } elseif ($action === 'deactivate_mapping') {
            $mappingId = trim((string)($_POST['mapping_id'] ?? ''));
            $stmt = $conn->prepare("UPDATE product_code_mappings SET is_active = 0, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$mappingId]);
            $_SESSION['mensagem'] = mensagem('warning', 'Vínculo desativado.');
        }
    } catch (Throwable $e) {
        $_SESSION['mensagem'] = mensagem('danger', $e->getMessage());
    }
    redirect('/pages/vendas/vinculos.php');
}

$search = trim((string)($_GET['q'] ?? ''));
$filter = trim((string)($_GET['filtro'] ?? ''));
$mappings = $salesService->listMappings($search, $filter);

ensureProductActiveColumn($conn);
$allProducts = $conn->query("
    SELECT p.id, p.name, p.stock, p.is_active, mf.name AS manufacturer_name
    FROM products p
    LEFT JOIN manufacturers mf ON p.manufacturer_id = mf.id
    ORDER BY p.is_active DESC, p.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
        <div>
            <h1 class="h3 mb-1"><i class="bi bi-link-45deg me-2 text-primary"></i>Vínculos de Códigos de Produtos</h1>
            <p class="text-muted mb-0">Associe códigos de vendas aos produtos oficiais. Alterações aqui valem apenas para futuras importações.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= url('/pages/vendas/index.php') ?>" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i> Voltar para Importação
            </a>
            <form method="POST" class="d-inline">
                <?= campoCsrf() ?>
                <input type="hidden" name="action" value="seed_csv">
                <button type="submit" class="btn btn-outline-success" onclick="return confirm('Carregar códigos iniciais de produtos_agrupados.csv? Códigos já cadastrados não serão duplicados.');">
                    <i class="bi bi-database-add me-1"></i> Carregar de produtos_agrupados.csv
                </button>
            </form>
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newMappingModal">
                <i class="bi bi-plus-lg me-1"></i> Novo Vínculo
            </button>
        </div>
    </div>

    <?php if (isset($_SESSION['mensagem'])): ?>
        <?= $_SESSION['mensagem']; unset($_SESSION['mensagem']); ?>
    <?php endif; ?>

    <!-- Filtros -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-md-5">
                    <label class="form-label small fw-semibold">Buscar por código, produto ou loja</label>
                    <input type="text" name="q" class="form-control" value="<?= htmlspecialchars($search) ?>" placeholder="Ex.: 18F, MLB..., NQI...">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Situação</label>
                    <select name="filtro" class="form-select">
                        <option value="">Todos os vínculos ativos</option>
                        <option value="pending" <?= $filter === 'pending' ? 'selected' : '' ?>>Pendentes de conferência / Sem produto</option>
                        <option value="unlinked" <?= $filter === 'unlinked' ? 'selected' : '' ?>>Sem produto oficial associado</option>
                        <option value="confirmed" <?= $filter === 'confirmed' ? 'selected' : '' ?>>Confirmados</option>
                    </select>
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary flex-grow-1"><i class="bi bi-search me-1"></i> Filtrar</button>
                    <a href="<?= url('/pages/vendas/vinculos.php') ?>" class="btn btn-outline-secondary">Limpar</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Tabela de Vínculos -->
    <div class="card shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Loja</th>
                            <th>Código</th>
                            <th>Produto Oficial (BD)</th>
                            <th>Referência / Planilha</th>
                            <th>Observação</th>
                            <th>Status</th>
                            <th style="min-width: 280px;">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($mappings)): ?>
                            <tr><td colspan="7" class="text-center py-4 text-muted">Nenhum vínculo encontrado. Clique em "Carregar de produtos_agrupados.csv" ou adicione manualmente.</td></tr>
                        <?php else: ?>
                            <?php foreach ($mappings as $m): 
                                $isPending = ((int)$m['needs_confirmation'] === 1 || empty($m['product_id']));
                            ?>
                            <tr class="<?= empty($m['product_id']) ? 'table-danger' : ((int)$m['needs_confirmation'] === 1 ? 'table-warning' : '') ?>">
                                <td><?= $m['store_code'] !== '' ? '<span class="badge bg-info text-dark">' . htmlspecialchars($m['store_code']) . '</span>' : '<span class="text-muted small">Global</span>' ?></td>
                                <td><code class="fs-6"><?= htmlspecialchars($m['external_code']) ?></code></td>
                                <td>
                                    <?php if (!empty($m['product_name'])): ?>
                                        <strong><?= htmlspecialchars($m['product_name']) ?></strong>
                                        <div class="small text-muted"><?= htmlspecialchars($m['manufacturer_name'] ?? '') ?> (Est: <?= (int)$m['product_stock'] ?>)</div>
                                    <?php else: ?>
                                        <span class="text-danger fw-semibold">Não vinculado</span>
                                    <?php endif; ?>
                                </td>
                                <td><small><?= htmlspecialchars((string)$m['reference_name']) ?></small></td>
                                <td><small><?= htmlspecialchars((string)$m['notes']) ?></small></td>
                                <td>
                                    <?php if (empty($m['product_id'])): ?>
                                        <span class="badge bg-danger">Sem Produto</span>
                                    <?php elseif ((int)$m['needs_confirmation'] === 1): ?>
                                        <span class="badge bg-warning text-dark">Requer Conferência</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Confirmado</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php if (!empty($m['product_id']) && (int)$m['needs_confirmation'] === 1): ?>
                                        <form method="POST" class="d-inline">
                                            <?= campoCsrf() ?>
                                            <input type="hidden" name="action" value="confirm_mapping">
                                            <input type="hidden" name="mapping_id" value="<?= htmlspecialchars($m['id']) ?>">
                                            <button type="submit" class="btn btn-sm btn-success" title="Confirmar vínculo sugerido">
                                                <i class="bi bi-check-lg"></i> Confirmar
                                            </button>
                                        </form>
                                        <?php endif; ?>

                                        <button type="button"
                                                class="btn btn-sm btn-outline-primary edit-mapping-btn"
                                                data-bs-toggle="modal"
                                                data-bs-target="#editMappingModal"
                                                data-id="<?= htmlspecialchars($m['id']) ?>"
                                                data-store="<?= htmlspecialchars($m['store_code']) ?>"
                                                data-code="<?= htmlspecialchars($m['external_code']) ?>"
                                                data-product="<?= htmlspecialchars((string)$m['product_id']) ?>"
                                                data-notes="<?= htmlspecialchars((string)$m['notes']) ?>">
                                            <i class="bi bi-pencil"></i> Editar
                                        </button>

                                        <form method="POST" class="d-inline" onsubmit="return confirm('Desativar este vínculo?');">
                                            <?= campoCsrf() ?>
                                            <input type="hidden" name="action" value="deactivate_mapping">
                                            <input type="hidden" name="mapping_id" value="<?= htmlspecialchars($m['id']) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Desativar vínculo">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </div>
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

<!-- Modal Novo Vínculo -->
<div class="modal fade" id="newMappingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <?= campoCsrf() ?>
            <input type="hidden" name="action" value="save_mapping">
            <div class="modal-header">
                <h5 class="modal-title">Novo Vínculo de Código</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Código Externo *</label>
                    <input type="text" name="external_code" class="form-control font-monospace" required placeholder="Ex.: 0001F, MLB12345">
                    <div class="form-text">Zeros à esquerda e caracteres especiais são preservados exatamente como digitados.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Loja (opcional)</label>
                    <input type="text" name="store_code" class="form-control" placeholder="Vazio = Global">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Produto Oficial *</label>
                    <select name="product_id" class="form-select" required>
                        <option value="">-- Selecione --</option>
                        <?php foreach ($allProducts as $prod): ?>
                            <option value="<?= htmlspecialchars($prod['id']) ?>"><?= htmlspecialchars($prod['name']) ?> (Est: <?= (int)$prod['stock'] ?>)<?= ((int)($prod['is_active'] ?? 1) === 0) ? ' [Inativo]' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Observação</label>
                    <input type="text" name="notes" class="form-control">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary">Salvar Vínculo</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Editar Vínculo -->
<div class="modal fade" id="editMappingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <?= campoCsrf() ?>
            <input type="hidden" name="action" value="save_mapping">
            <input type="hidden" name="mapping_id" id="edit_mapping_id">
            <div class="modal-header">
                <h5 class="modal-title">Editar Vínculo</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Código Externo *</label>
                    <input type="text" name="external_code" id="edit_external_code" class="form-control font-monospace" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Loja (opcional)</label>
                    <input type="text" name="store_code" id="edit_store_code" class="form-control">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Produto Oficial *</label>
                    <select name="product_id" id="edit_product_id" class="form-select" required>
                        <option value="">-- Selecione --</option>
                        <?php foreach ($allProducts as $prod): ?>
                            <option value="<?= htmlspecialchars($prod['id']) ?>"><?= htmlspecialchars($prod['name']) ?> (Est: <?= (int)$prod['stock'] ?>)<?= ((int)($prod['is_active'] ?? 1) === 0) ? ' [Inativo]' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Observação</label>
                    <input type="text" name="notes" id="edit_notes" class="form-control">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary">Salvar Alterações</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.edit-mapping-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('edit_mapping_id').value = this.dataset.id;
            document.getElementById('edit_store_code').value = this.dataset.store;
            document.getElementById('edit_external_code').value = this.dataset.code;
            document.getElementById('edit_product_id').value = this.dataset.product;
            document.getElementById('edit_notes').value = this.dataset.notes;
        });
    });
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
