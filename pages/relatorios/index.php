<?php
$titulo = 'Relatórios';
require_once __DIR__ . '/../../includes/funcoes.php';
require_once __DIR__ . '/../../config/database.php';

verificarLogin();

// Determinar datas padrão para filtro (últimos 30 dias)
$dataFim = date('Y-m-d');
$dataInicio = date('Y-m-d', strtotime('-30 days'));

// Filtros
if (isset($_GET['filtrar'])) {
    $dataInicio = $_GET['data_inicio'] ?? $dataInicio;
    $dataFim = $_GET['data_fim'] ?? $dataFim;
    $manufacturer_id = isset($_GET['manufacturer_id']) && !empty($_GET['manufacturer_id']) ? $_GET['manufacturer_id'] : null;
    $product_id = isset($_GET['product_id']) && !empty($_GET['product_id']) ? $_GET['product_id'] : null;
    $type = isset($_GET['type']) && in_array($_GET['type'], ['entrada', 'saida']) ? $_GET['type'] : null;
} else {
    $manufacturer_id = null;
    $product_id = null;
    $type = null;
}

// Buscar fabricantes
try {
    $stmtManufacturers = $conn->query("SELECT id, name FROM manufacturers ORDER BY name ASC");
    $manufacturers = $stmtManufacturers->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $_SESSION['mensagem'] = mensagem('danger', 'Erro ao buscar fabricantes: ' . $e->getMessage());
}

// Buscar produtos
try {
    ensureProductActiveColumn($conn);
    $sql = "SELECT p.id, p.name, p.manufacturer_id, p.stock as current_stock, p.is_active
           FROM products p 
           LEFT JOIN manufacturers mf ON p.manufacturer_id = mf.id
           WHERE 1=1";
    
    if ($manufacturer_id) {
        $sql .= " AND p.manufacturer_id = " . $conn->quote($manufacturer_id);
    }
    
    $sql .= " ORDER BY p.name ASC";
    
    $stmtProducts = $conn->query($sql);
    $products = $stmtProducts->fetchAll(PDO::FETCH_ASSOC);

    $stmtModalProducts = $conn->query("SELECT id, name, manufacturer_id, stock as current_stock, is_active FROM products ORDER BY name ASC");
    $modalProducts = $stmtModalProducts->fetchAll(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    $modalProducts = $products ?? [];
    $_SESSION['mensagem'] = mensagem('danger', 'Erro ao buscar produtos: ' . $e->getMessage());
}

// Buscar movimentações com filtros
$movements = [];
$totalEntradas = 0;
$totalSaidas = 0;
try {
    $hasReasonColumn = false;
    try {
        $colCheck = $conn->query("SHOW COLUMNS FROM inventory_movements LIKE 'movement_reason'");
        $hasReasonColumn = $colCheck && $colCheck->fetch(PDO::FETCH_ASSOC) !== false;
    } catch (PDOException $e) {
        $hasReasonColumn = false;
    }

    $reasonSelect = $hasReasonColumn ? "m.movement_reason," : "NULL AS movement_reason,";
    $sql = "SELECT m.id, m.product_id, m.type, {$reasonSelect} m.quantity, m.created_at, m.notes, 
                   p.name as product_name, mf.name as manufacturer_name
            FROM inventory_movements m
            JOIN products p ON m.product_id = p.id
            LEFT JOIN manufacturers mf ON p.manufacturer_id = mf.id
            WHERE m.created_at BETWEEN ? AND DATE_ADD(?, INTERVAL 1 DAY)";
    
    $params = [$dataInicio, $dataFim];
    
    if ($manufacturer_id) {
        $sql .= " AND p.manufacturer_id = ?";
        $params[] = $manufacturer_id;
    }
    
    if ($product_id) {
        $sql .= " AND m.product_id = ?";
        $params[] = $product_id;
    }
    
    if ($type) {
        $sql .= " AND m.type = ?";
        $params[] = $type;
    }
    
    $sql .= " ORDER BY m.created_at DESC";
    
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $movements = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Calcular totais (excluindo ajustes de inventário / contagem direta)
    $totalEntradas = 0;
    $totalSaidas = 0;
    
    foreach ($movements as $mov) {
        $isInventoryAdjustment = ($mov['movement_reason'] ?? '') === 'ajuste'
            || strpos((string)($mov['notes'] ?? ''), 'Ajuste de inventário') === 0
            || ($mov['notes'] ?? '') === 'Atualização de estoque';
        if ($isInventoryAdjustment) {
            continue;
        }
        if ($mov['type'] == 'entrada') {
            $totalEntradas += $mov['quantity'];
        } else {
            $totalSaidas += $mov['quantity'];
        }
    }
    
} catch(PDOException $e) {
    $_SESSION['mensagem'] = mensagem('danger', 'Erro ao buscar movimentações: ' . $e->getMessage());
}

// Incluir cabeçalho
include __DIR__ . '/../../includes/header.php';
?>

<style>
/* Estilos adicionais para responsividade */
.summary-card h6 {
    font-size: 1rem;
}
.summary-card h2 {
    font-size: 1.75rem;
}
.summary-card small {
    font-size: 0.875rem;
}
.icon-bg {
    width: 48px;
    height: 48px;
}
.table th, .table td {
    font-size: 0.9rem;
    padding: 0.75rem;
}
.badge {
    font-size: 0.875rem;
}
.form-label {
    font-size: 0.9rem;
}
.form-control, .form-select {
    font-size: 0.9rem;
}

/* Responsividade */
@media (max-width: 767.98px) {
    .content {
        padding: 1rem;
        padding-top: 4rem; /* Espaço para a navbar-mobile */
        margin-left: 0 !important; /* Garante que o conteúdo não tenha margem à esquerda */
    }
    .content .row {
        max-width: 100%; /* Remove a limitação de largura */
        margin: 0 auto;
        display: flex;
        justify-content: center; /* Centraliza os cards */
        flex-wrap: wrap;
    }
    .content .col-md-4 {
        max-width: 90%; /* Limita a largura dos cards para centralizar */
    }
    h1 {
        font-size: 1.5rem;
    }
    .breadcrumb {
        font-size: 0.8rem;
    }
    .btn-lg {
        font-size: 0.9rem;
        padding: 0.5rem 1rem;
    }
    .card-header h5 {
        font-size: 1.1rem;
    }
    .card-body {
        padding: 1rem;
    }
    .form-label {
        font-size: 0.85rem;
    }
    .form-control, .form-select {
        font-size: 0.85rem;
        height: calc(2.5rem + 2px);
    }
    .btn {
        font-size: 0.85rem;
        padding: 0.5rem 1rem;
    }
    .summary-card h6 {
        font-size: 0.9rem;
    }
    .summary-card h2 {
        font-size: 1.5rem;
    }
    .summary-card small {
        font-size: 0.8rem;
    }
    .icon-bg {
        width: 40px;
        height: 40px;
    }
    .icon-bg i {
        font-size: 1.25rem;
    }
    .table th, .table td {
        font-size: 0.85rem;
        padding: 0.5rem;
    }
    .badge {
        font-size: 0.8rem;
    }
    .table-responsive {
        -webkit-overflow-scrolling: touch; /* Melhorar rolagem em dispositivos iOS */
    }
    .text-center h3 {
        font-size: 1.25rem;
    }
    .text-center p {
        font-size: 0.85rem;
    }
    img[alt="Sem dados"] {
        width: 80px; /* Reduzir o tamanho da imagem */
        display: block;
        margin: 0 auto;
    }
    /* Ajustes para modais */
    .modal-dialog {
        margin: 0.5rem;
    }
    .modal-title {
        font-size: 1.1rem;
    }
    .modal-body .form-label {
        font-size: 0.85rem;
    }
    .modal-body .form-control,
    .modal-body .form-select {
        font-size: 0.85rem;
        height: calc(2.5rem + 2px);
    }
    .modal-footer .btn {
        font-size: 0.85rem;
        padding: 0.5rem 1rem;
    }
    .btn-remover-linha {
        font-size: 0.85rem;
        padding: 0.25rem 0.5rem;
    }
}

@media (max-width: 575.98px) {
    .content .col-md-4 {
        max-width: 95%; /* Ajusta ainda mais a largura dos cards */
    }
    h1 {
        font-size: 1.25rem;
    }
    .breadcrumb {
        font-size: 0.75rem;
    }
    .btn-lg {
        font-size: 0.8rem;
        padding: 0.4rem 0.8rem;
    }
    .card-header h5 {
        font-size: 1rem;
    }
    .form-label {
        font-size: 0.8rem;
    }
    .form-control, .form-select {
        font-size: 0.8rem;
        height: calc(2.25rem + 2px);
    }
    .btn {
        font-size: 0.8rem;
        padding: 0.4rem 0.8rem;
    }
    .summary-card h6 {
        font-size: 0.85rem;
    }
    .summary-card h2 {
        font-size: 1.25rem;
    }
    .summary-card small {
        font-size: 0.75rem;
    }
    .icon-bg {
        width: 36px;
        height: 36px;
    }
    .icon-bg i {
        font-size: 1rem;
    }
    .table th, .table td {
        font-size: 0.8rem;
        padding: 0.4rem;
    }
    .badge {
        font-size: 0.75rem;
    }
    .text-center h3 {
        font-size: 1.1rem;
    }
    .text-center p {
        font-size: 0.8rem;
    }
    .modal-title {
        font-size: 1rem;
    }
    .modal-body .form-label {
        font-size: 0.8rem;
    }
    .modal-body .form-control,
    .modal-body .form-select {
        font-size: 0.8rem;
        height: calc(2.25rem + 2px);
    }
    .modal-footer .btn {
        font-size: 0.8rem;
        padding: 0.4rem 0.8rem;
    }
    .btn-remover-linha {
        font-size: 0.8rem;
        padding: 0.2rem 0.4rem;
    }
}

/* Estilos adicionais */
.product-option-with-stock {
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.stock-indicator {
    font-size: 0.85em;
    padding: 2px 6px;
    border-radius: 3px;
    margin-left: 8px;
}

.stock-zero {
    color: #dc3545;
}

.product-select option[data-stock="0"] {
    color: #dc3545;
}

.product-select {
    font-family: monospace;
}
</style>

<div class="content">
    <!-- Exibir mensagens de sessão se existirem -->
    <?php 
    if (isset($_SESSION['mensagem'])) {
        echo $_SESSION['mensagem'];
        unset($_SESSION['mensagem']);
    }
    ?>

    <!-- Cabeçalho da Página -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h1 class="mb-1 text-dark fw-bold"><i class="bi bi-file-earmark-bar-graph text-primary me-2"></i>Relatórios de Movimentação</h1>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-0 small text-muted">
                    <li class="breadcrumb-item"><a href="<?php echo function_exists('url') ? url('/index.php') : '/index.php'; ?>">Dashboard</a></li>
                    <li class="breadcrumb-item active text-dark fw-medium">Histórico de Entradas e Saídas</li>
                </ol>
            </nav>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-primary px-3 py-2 fw-medium shadow-sm" data-bs-toggle="modal" data-bs-target="#modalMovimentacao">
                <i class="bi bi-plus-lg me-1"></i> Nova Movimentação
            </button>
            <button type="button" class="btn btn-outline-success px-3 py-2 fw-medium shadow-sm" id="btnExportar">
                <i class="bi bi-file-earmark-excel me-1"></i> Exportar Excel
            </button>
        </div>
    </div>

    <!-- Modal de Nova Movimentação (Master-Detail) -->
    <div class="modal fade" id="modalMovimentacao" tabindex="-1" aria-labelledby="modalMovimentacaoLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalMovimentacaoLabel">
                        <i class="bi bi-arrow-left-right me-2 text-primary"></i>Nova Movimentação de Estoque
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <form id="formMovimentacao" action="<?= url('/pages/relatorios/salvar_movimentacao.php'); ?>" method="POST" novalidate>
                    <?= function_exists('campoCsrf') ? campoCsrf() : ''; ?>
                    <div class="modal-body">
                        <!-- Bloco A: Dados Gerais da Movimentação (Cabeçalho Único) -->
                        <div class="card border bg-light-subtle mb-3">
                            <div class="card-body p-3">
                                <div class="small fw-semibold text-uppercase text-muted mb-2">
                                    <i class="bi bi-card-checklist me-1"></i>Dados Gerais da Movimentação
                                </div>
                                <div class="row g-3">
                                    <div class="col-12 col-md-6">
                                        <label for="batchManufacturer" class="form-label mb-1">Fabricante <span class="text-danger">*</span></label>
                                        <select name="manufacturer_id" id="batchManufacturer" class="form-select" required>
                                            <option value="">Selecione o fabricante...</option>
                                            <?php foreach ($manufacturers as $m): ?>
                                            <option value="<?php echo htmlspecialchars($m['id']); ?>"><?php echo htmlspecialchars($m['name']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label for="batchDate" class="form-label mb-1">Data <span class="text-danger">*</span></label>
                                        <input type="date" name="movement_date" id="batchDate" class="form-control" value="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d'); ?>" required>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label for="batchType" class="form-label mb-1">Tipo <span class="text-danger">*</span></label>
                                        <select name="type" id="batchType" class="form-select" required>
                                            <option value="entrada" selected>Entrada</option>
                                            <option value="saida">Saída</option>
                                        </select>
                                    </div>
                                    <div class="col-12 col-md-5">
                                        <label for="batchReason" class="form-label mb-1">Motivo / Categoria <span class="text-danger">*</span></label>
                                        <select name="movement_reason" id="batchReason" class="form-select" required>
                                            <option value="compra" selected>Compra / Reposição</option>
                                            <option value="ajuste">Ajuste de Inventário</option>
                                            <option value="devolucao">Devolução</option>
                                            <option value="bonificacao">Bonificação</option>
                                            <option value="venda">Venda</option>
                                            <option value="perda">Perda / Avaria</option>
                                            <option value="transferencia">Transferência</option>
                                            <option value="outro">Outro</option>
                                        </select>
                                    </div>
                                    <div class="col-12 col-md-7">
                                        <label for="batchNotes" class="form-label mb-1">Observações / Nº Nota Fiscal</label>
                                        <input type="text" name="notes" id="batchNotes" class="form-control" placeholder="Ex: NF 45437" maxlength="255">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Bloco B: Produtos da Movimentação (Lista Dinâmica de Itens) -->
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div class="small fw-semibold text-uppercase text-muted">
                                <i class="bi bi-box-seam me-1"></i>Produtos da Movimentação
                            </div>
                            <small class="text-muted" id="batchManufacturerHint">Selecione um fabricante acima para listar os produtos</small>
                        </div>

                        <div class="row g-2 px-1 mb-1 d-none d-md-flex small fw-semibold text-muted">
                            <div class="col-md-8">Produto</div>
                            <div class="col-md-3">Quantidade</div>
                            <div class="col-md-1 text-end">Ação</div>
                        </div>

                        <div id="linhasMovimentacao" class="d-flex flex-column gap-2">
                            <div class="row g-2 align-items-start linha-movimentacao">
                                <div class="col-12 col-md-8">
                                    <div class="product-combobox position-relative">
                                        <input type="hidden" name="products[]" class="product-id-input">
                                        <div class="input-group">
                                            <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                                            <input type="text" class="form-control product-search-input" placeholder="Selecione um fabricante primeiro..." autocomplete="off" disabled>
                                            <button type="button" class="btn btn-outline-secondary btn-clear-product d-none" title="Limpar produto" tabindex="-1">
                                                <i class="bi bi-x-lg"></i>
                                            </button>
                                        </div>
                                        <div class="product-combobox-menu list-group shadow-sm d-none"></div>
                                    </div>
                                    <div class="invalid-feedback d-block small product-error-msg d-none"></div>
                                </div>
                                <div class="col-9 col-md-3">
                                    <input type="number" name="quantities[]" class="form-control quantity-input" min="1" step="1" placeholder="Qtd" required disabled>
                                    <div class="invalid-feedback small quantity-error-msg">Informe uma quantidade válida.</div>
                                </div>
                                <div class="col-3 col-md-1 d-flex justify-content-end">
                                    <button type="button" class="btn btn-outline-danger btn-remover-linha" title="Remover item" disabled>
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3 d-flex align-items-center justify-content-between flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-primary btn-sm" id="btnAdicionarLinha">
                                <i class="bi bi-plus-lg me-1"></i>Adicionar Produto
                            </button>
                            <small class="text-muted">Dica: pressione <kbd>Enter</kbd> na quantidade para adicionar a próxima linha.</small>
                        </div>
                    </div>

                    <!-- Bloco C: Rodapé e Resumo -->
                    <div class="modal-footer d-flex flex-wrap justify-content-between align-items-center gap-2 bg-light-subtle">
                        <div class="d-flex align-items-center flex-wrap gap-3 small">
                            <span>
                                <i class="bi bi-upc-scan me-1 text-primary"></i>Total de Produtos (SKUs):
                                <strong id="summarySkuCount">0</strong>
                            </span>
                            <span class="text-muted d-none d-sm-inline">|</span>
                            <span>
                                <i class="bi bi-boxes me-1 text-primary"></i>Quantidade Total de Unidades:
                                <strong id="summaryTotalUnits">0</strong>
                            </span>
                        </div>
                        <div class="d-flex gap-2 ms-auto">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" class="btn btn-primary" id="btnSalvarMovimentacao">
                                <i class="bi bi-check2-circle me-1"></i>Salvar Movimentação
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Filtros -->
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0 font-weight-bold text-primary">
                <i class="bi bi-funnel me-2"></i>Filtros
            </h5>
        </div>
        <div class="card-body">
            <form action="" method="get">
                <div class="row g-3">
                    <div class="col-12 col-md-3">
                        <label for="data_inicio" class="form-label">Data Início</label>
                        <input type="date" class="form-control" id="data_inicio" name="data_inicio" value="<?php echo $dataInicio; ?>">
                    </div>
                    <div class="col-12 col-md-3">
                        <label for="data_fim" class="form-label">Data Fim</label>
                        <input type="date" class="form-control" id="data_fim" name="data_fim" value="<?php echo $dataFim; ?>">
                    </div>
                    <div class="col-12 col-md-3">
                        <label for="manufacturer_id" class="form-label">Fabricante</label>
                        <select class="form-select" id="manufacturer_id" name="manufacturer_id">
                            <option value="">Todos os fabricantes</option>
                            <?php foreach ($manufacturers as $m): ?>
                            <option value="<?php echo $m['id']; ?>" <?php echo ($manufacturer_id == $m['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($m['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label for="product_id" class="form-label">Produto</label>
                        <select class="form-select" id="product_id" name="product_id">
                            <option value="">Todos os produtos</option>
                            <?php foreach ($products as $p): ?>
                            <option value="<?php echo $p['id']; ?>" <?php echo ($product_id == $p['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($p['name']) . (((int)($p['is_active'] ?? 1) === 0) ? ' [Inativo]' : ''); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label for="type" class="form-label">Tipo</label>
                        <select class="form-select" id="type" name="type">
                            <option value="">Todos os tipos</option>
                            <option value="entrada" <?php echo ($type == 'entrada') ? 'selected' : ''; ?>>Entrada</option>
                            <option value="saida" <?php echo ($type == 'saida') ? 'selected' : ''; ?>>Saída</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <button type="submit" name="filtrar" value="1" class="btn btn-primary me-2">Filtrar</button>
                        <a href="<?= url('/pages/relatorios/index.php'); ?>" class="btn btn-outline-secondary">Limpar Filtros</a>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Cards de Resumo -->
    <div class="row mb-5">
        <div class="col-12 col-md-4 mb-4">
            <div class="card summary-card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <h6 class="text-muted mb-2">Total de Movimentações</h6>
                            <h2 class="mb-0 fw-bold"><?php echo count($movements); ?></h2>
                            <small class="text-muted">No período selecionado</small>
                        </div>
                        <div class="icon-bg rounded-circle d-flex align-items-center justify-content-center" style="background-color: rgba(13, 110, 253, 0.1);">
                            <i class="bi bi-arrow-left-right fs-4 text-primary"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4 mb-4">
            <div class="card summary-card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <h6 class="text-muted mb-2">Total de Entradas</h6>
                            <h2 class="mb-0 fw-bold text-success"><?php echo $totalEntradas; ?></h2>
                            <small class="text-muted">Produtos recebidos</small>
                        </div>
                        <div class="icon-bg rounded-circle d-flex align-items-center justify-content-center" style="background-color: rgba(25, 135, 84, 0.1);">
                            <i class="bi bi-arrow-down-circle fs-4 text-success"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4 mb-4">
            <div class="card summary-card h-100 border-0 shadow-sm">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <h6 class="text-muted mb-2">Total de Saídas</h6>
                            <h2 class="mb-0 fw-bold text-danger"><?php echo $totalSaidas; ?></h2>
                            <small class="text-muted">Produtos enviados</small>
                        </div>
                        <div class="icon-bg rounded-circle d-flex align-items-center justify-content-center" style="background-color: rgba(220, 53, 69, 0.1);">
                            <i class="bi bi-arrow-up-circle fs-4 text-danger"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Movimentações de Estoque -->
    <div class="card">
        <div class="card-header">
            <h5 class="mb-0 font-weight-bold text-primary">
                <i class="bi bi-list-ul me-2"></i>Movimentações de Estoque
            </h5>
        </div>
        <div class="card-body p-0">
            <?php if (count($movements) > 0): ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="tabelaMovimentacoes">
                    <thead class="table-light">
                        <tr>
                            <th>Data</th>
                            <th>Produto</th>
                            <th>Fabricante</th>
                            <th>Tipo</th>
                            <th>Motivo</th>
                            <th>Quantidade</th>
                            <th>Observações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $reasonLabels = [
                            'venda' => ['label' => 'Venda', 'class' => 'movement-reason-venda'],
                            'perda' => ['label' => 'Perda', 'class' => 'movement-reason-perda'],
                            'ajuste' => ['label' => 'Ajuste', 'class' => 'movement-reason-ajuste'],
                            'transferencia' => ['label' => 'Transferência', 'class' => 'movement-reason-transferencia'],
                            'compra' => ['label' => 'Compra', 'class' => 'movement-reason-compra'],
                            'devolucao' => ['label' => 'Devolução', 'class' => 'movement-reason-devolucao'],
                            'bonificacao' => ['label' => 'Bonificação', 'class' => 'movement-reason-bonificacao'],
                            'outro' => ['label' => 'Outro', 'class' => 'movement-reason-legado'],
                        ];
                        foreach ($movements as $mov):
                            $reasonKey = $mov['movement_reason'] ?? null;
                            $reasonMeta = ($reasonKey !== null && isset($reasonLabels[$reasonKey]))
                                ? $reasonLabels[$reasonKey]
                                : ['label' => 'Legado', 'class' => 'movement-reason-legado'];
                        ?>
                        <tr>
                            <td><?php echo formatarData($mov['created_at']); ?></td>
                            <td><?php echo htmlspecialchars($mov['product_name']); ?></td>
                            <td><?php echo htmlspecialchars($mov['manufacturer_name']); ?></td>
                            <td>
                                <?php if ($mov['type'] == 'entrada'): ?>
                                <span class="badge bg-success">Entrada</span>
                                <?php else: ?>
                                <span class="badge bg-danger">Saída</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="movement-reason-badge <?= $reasonMeta['class']; ?>">
                                    <?= htmlspecialchars($reasonMeta['label']); ?>
                                </span>
                            </td>
                            <td><?php echo $mov['quantity']; ?></td>
                            <td><?php echo htmlspecialchars($mov['notes'] ?? '-'); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="text-center py-5">
                <img src="<?= function_exists('url') ? url('/assets/img/no-data.svg') : '/assets/img/no-data.svg'; ?>" alt="Sem dados" style="width: 120px; opacity: 0.5;">
                <h3 class="mt-4">Nenhuma movimentação encontrada</h3>
                <p class="text-muted">Tente ajustar os filtros para um período diferente.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Exportar para Excel
    document.getElementById('btnExportar').addEventListener('click', function() {
        // Redirecionar para página de exportação com os mesmos filtros
        let url = '<?= url('/pages/relatorios/exportar.php'); ?>?';
        url += 'data_inicio=' + document.getElementById('data_inicio').value;
        url += '&data_fim=' + document.getElementById('data_fim').value;
        
        const manufacturer = document.getElementById('manufacturer_id').value;
        if (manufacturer) {
            url += '&manufacturer_id=' + manufacturer;
        }

        const product = document.getElementById('product_id').value;
        if (product) {
            url += '&product_id=' + product;
        }
        
        const type = document.getElementById('type').value;
        if (type) {
            url += '&type=' + type;
        }
        
        window.location.href = url;
    });

    // =========================================================================
    // Modal Master-Detail: Nova Movimentação de Estoque
    // =========================================================================
    const allProducts = <?php echo json_encode($modalProducts); ?>;
    const formMov = document.getElementById('formMovimentacao');
    const batchManufacturer = document.getElementById('batchManufacturer');
    const batchType = document.getElementById('batchType');
    const batchReason = document.getElementById('batchReason');
    const batchHint = document.getElementById('batchManufacturerHint');
    const linhasContainer = document.getElementById('linhasMovimentacao');
    const btnAddRow = document.getElementById('btnAdicionarLinha');
    const summarySkuCount = document.getElementById('summarySkuCount');
    const summaryTotalUnits = document.getElementById('summaryTotalUnits');

    let previousManufacturerId = batchManufacturer.value;

    function normalizeText(str) {
        return String(str || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase();
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function getRows() {
        return Array.from(linhasContainer.querySelectorAll('.linha-movimentacao'));
    }

    function getSelectedProductIds(excludeRow = null) {
        const ids = new Set();
        getRows().forEach(row => {
            if (row === excludeRow) return;
            const id = row.querySelector('.product-id-input').value;
            if (id) ids.add(String(id));
        });
        return ids;
    }

    function getFilteredProductsForBatch() {
        const mId = batchManufacturer.value;
        if (!mId) return [];
        return allProducts.filter(p => String(p.manufacturer_id) === String(mId));
    }

    function updateRemoveButtons() {
        const rows = getRows();
        const disableRemove = rows.length <= 1;
        rows.forEach(row => {
            const btn = row.querySelector('.btn-remover-linha');
            btn.disabled = disableRemove;
        });
    }

    function updateSummary() {
        const rows = getRows();
        let skuCount = 0;
        let totalUnits = 0;

        rows.forEach(row => {
            const productId = row.querySelector('.product-id-input').value;
            const qtyVal = parseInt(row.querySelector('.quantity-input').value, 10);
            if (productId) {
                skuCount += 1;
            }
            if (!isNaN(qtyVal) && qtyVal > 0) {
                totalUnits += qtyVal;
            }
        });

        summarySkuCount.textContent = skuCount;
        summaryTotalUnits.textContent = totalUnits;
    }

    function validateRowQuantity(row) {
        const qtyInput = row.querySelector('.quantity-input');
        const qtyError = row.querySelector('.quantity-error-msg');
        const productIdInput = row.querySelector('.product-id-input');
        const stock = parseInt(productIdInput.dataset.stock || '0', 10);
        const isSaida = batchType.value === 'saida';

        qtyInput.classList.remove('is-invalid');
        if (isSaida && productIdInput.value) {
            qtyInput.max = stock;
            qtyInput.placeholder = `Máx: ${stock}`;
        } else {
            qtyInput.removeAttribute('max');
            qtyInput.placeholder = 'Qtd';
        }

        if (!qtyInput.value) return true;

        const val = Number(qtyInput.value);
        if (!Number.isInteger(val) || val < 1) {
            qtyInput.classList.add('is-invalid');
            qtyError.textContent = 'Informe um número inteiro >= 1.';
            return false;
        }
        if (isSaida && productIdInput.value && val > stock) {
            qtyInput.classList.add('is-invalid');
            qtyError.textContent = `Estoque insuficiente (disponível: ${stock}).`;
            return false;
        }
        return true;
    }

    function clearRowProduct(row, keepSearchText = false) {
        const idInput = row.querySelector('.product-id-input');
        const searchInput = row.querySelector('.product-search-input');
        const clearBtn = row.querySelector('.btn-clear-product');
        const qtyInput = row.querySelector('.quantity-input');
        const errMsg = row.querySelector('.product-error-msg');

        idInput.value = '';
        delete idInput.dataset.stock;
        if (!keepSearchText) {
            searchInput.value = '';
        }
        clearBtn.classList.add('d-none');
        qtyInput.disabled = true;
        qtyInput.value = '';
        qtyInput.classList.remove('is-invalid');
        qtyInput.removeAttribute('max');
        qtyInput.placeholder = 'Qtd';
        searchInput.classList.remove('is-invalid');
        errMsg.classList.add('d-none');
        updateSummary();
    }

    function selectProductInRow(row, product) {
        const idInput = row.querySelector('.product-id-input');
        const searchInput = row.querySelector('.product-search-input');
        const clearBtn = row.querySelector('.btn-clear-product');
        const qtyInput = row.querySelector('.quantity-input');
        const menu = row.querySelector('.product-combobox-menu');
        const errMsg = row.querySelector('.product-error-msg');

        const stock = parseInt(product.current_stock, 10) || 0;
        const inactiveTag = (parseInt(product.is_active ?? 1, 10) === 0) ? ' [Inativo]' : '';

        idInput.value = product.id;
        idInput.dataset.stock = stock;
        searchInput.value = `${product.name} [${stock}]${inactiveTag}`;
        searchInput.classList.remove('is-invalid');
        errMsg.classList.add('d-none');
        clearBtn.classList.remove('d-none');

        qtyInput.disabled = false;
        validateRowQuantity(row);
        menu.classList.add('d-none');
        updateSummary();
        qtyInput.focus();
        qtyInput.select();
    }

    function renderComboboxMenu(row, query = '') {
        const menu = row.querySelector('.product-combobox-menu');
        const products = getFilteredProductsForBatch();
        const selectedElsewhere = getSelectedProductIds(row);
        const normQuery = normalizeText(query.trim());

        const matches = normQuery
            ? products.filter(p => normalizeText(p.name).includes(normQuery))
            : products;

        menu.innerHTML = '';

        if (!batchManufacturer.value) {
            menu.classList.add('d-none');
            return;
        }

        if (matches.length === 0) {
            const emptyItem = document.createElement('div');
            emptyItem.className = 'list-group-item disabled text-muted';
            emptyItem.textContent = 'Nenhum produto encontrado para este fabricante.';
            menu.appendChild(emptyItem);
            menu.classList.remove('d-none');
            return;
        }

        let firstEnabledMarked = false;
        matches.forEach(p => {
            const stock = parseInt(p.current_stock, 10) || 0;
            const isInactive = parseInt(p.is_active ?? 1, 10) === 0;
            const isDuplicate = selectedElsewhere.has(String(p.id));

            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center';
            if (isDuplicate) {
                item.classList.add('disabled');
                item.disabled = true;
            } else if (!firstEnabledMarked) {
                item.classList.add('active');
                firstEnabledMarked = true;
            }

            const labelSpan = document.createElement('span');
            labelSpan.className = stock === 0 ? 'text-danger fw-medium' : '';
            labelSpan.innerHTML = `${escapeHtml(p.name)} <strong>[${stock}]</strong>` +
                (isInactive ? ' <span class="badge bg-secondary-subtle text-secondary ms-1">Inativo</span>' : '');

            item.appendChild(labelSpan);

            if (isDuplicate) {
                const dupBadge = document.createElement('span');
                dupBadge.className = 'badge bg-light text-muted border';
                dupBadge.textContent = 'Já adicionado';
                item.appendChild(dupBadge);
            }

            item.addEventListener('mousedown', function(e) {
                // mousedown dispara antes do blur do input
                e.preventDefault();
                if (!isDuplicate) {
                    selectProductInRow(row, p);
                }
            });

            menu.appendChild(item);
        });

        menu.classList.remove('d-none');
    }

    function closeAllComboboxMenus(exceptRow = null) {
        getRows().forEach(row => {
            if (row !== exceptRow) {
                row.querySelector('.product-combobox-menu').classList.add('d-none');
            }
        });
    }

    function syncRowAvailability(row) {
        const hasManufacturer = Boolean(batchManufacturer.value);
        const searchInput = row.querySelector('.product-search-input');
        searchInput.disabled = !hasManufacturer;
        searchInput.placeholder = hasManufacturer
            ? 'Digite para buscar o produto...'
            : 'Selecione um fabricante primeiro...';
    }

    function createEmptyRow() {
        const firstRow = linhasContainer.querySelector('.linha-movimentacao');
        const newRow = firstRow.cloneNode(true);
        clearRowProduct(newRow, false);
        syncRowAvailability(newRow);
        return newRow;
    }

    function addNewRowAndFocus() {
        if (!batchManufacturer.value) {
            batchManufacturer.focus();
            batchManufacturer.reportValidity();
            return;
        }
        const newRow = createEmptyRow();
        linhasContainer.appendChild(newRow);
        updateRemoveButtons();
        updateSummary();
        const searchInput = newRow.querySelector('.product-search-input');
        searchInput.focus();
        renderComboboxMenu(newRow, '');
    }

    function hasAnyItemData() {
        const rows = getRows();
        if (rows.length > 1) return true;
        return rows.some(row => {
            const pId = row.querySelector('.product-id-input').value;
            const qty = row.querySelector('.quantity-input').value;
            return Boolean(pId || qty);
        });
    }

    function resetItemsForManufacturer() {
        const rows = getRows();
        rows.slice(1).forEach(r => r.remove());
        const firstRow = getRows()[0];
        clearRowProduct(firstRow, false);
        syncRowAvailability(firstRow);
        updateRemoveButtons();
        updateSummary();

        if (batchManufacturer.value) {
            const count = getFilteredProductsForBatch().length;
            batchHint.textContent = `${count} produto(s) disponível(is) para este fabricante`;
            firstRow.querySelector('.product-search-input').focus();
        } else {
            batchHint.textContent = 'Selecione um fabricante acima para listar os produtos';
        }
    }

    // Evento: Troca de Fabricante (Bloco A)
    batchManufacturer.addEventListener('change', function() {
        const nextVal = this.value;
        if (nextVal !== previousManufacturerId && hasAnyItemData()) {
            const confirmed = confirm('Alterar o fabricante irá limpar os produtos já adicionados na lista. Deseja continuar?');
            if (!confirmed) {
                this.value = previousManufacturerId;
                return;
            }
        }
        previousManufacturerId = nextVal;
        resetItemsForManufacturer();
    });

    // Evento: Troca de Tipo (Entrada/Saída)
    batchType.addEventListener('change', function() {
        if (this.value === 'entrada') {
            batchReason.value = 'compra';
        } else if (this.value === 'saida') {
            batchReason.value = 'venda';
        }
        getRows().forEach(validateRowQuantity);
    });

    // Evento: Botão "+ Adicionar Produto"
    btnAddRow.addEventListener('click', addNewRowAndFocus);

    // Delegação de eventos nas linhas
    linhasContainer.addEventListener('click', function(e) {
        const removeBtn = e.target.closest('.btn-remover-linha');
        if (removeBtn) {
            const row = removeBtn.closest('.linha-movimentacao');
            if (getRows().length > 1) {
                row.remove();
                updateRemoveButtons();
                updateSummary();
            }
            return;
        }

        const clearBtn = e.target.closest('.btn-clear-product');
        if (clearBtn) {
            const row = clearBtn.closest('.linha-movimentacao');
            clearRowProduct(row, false);
            const searchInput = row.querySelector('.product-search-input');
            searchInput.focus();
            renderComboboxMenu(row, '');
        }
    });

    linhasContainer.addEventListener('focusin', function(e) {
        if (e.target.classList.contains('product-search-input')) {
            const row = e.target.closest('.linha-movimentacao');
            closeAllComboboxMenus(row);
            const hasSelected = Boolean(row.querySelector('.product-id-input').value);
            if (!hasSelected) {
                renderComboboxMenu(row, e.target.value);
            }
        }
    });

    linhasContainer.addEventListener('input', function(e) {
        const row = e.target.closest('.linha-movimentacao');
        if (!row) return;

        if (e.target.classList.contains('product-search-input')) {
            if (row.querySelector('.product-id-input').value) {
                clearRowProduct(row, true);
            }
            renderComboboxMenu(row, e.target.value);
        } else if (e.target.classList.contains('quantity-input')) {
            validateRowQuantity(row);
            updateSummary();
        }
    });

    linhasContainer.addEventListener('keydown', function(e) {
        const row = e.target.closest('.linha-movimentacao');
        if (!row) return;

        if (e.target.classList.contains('product-search-input')) {
            const menu = row.querySelector('.product-combobox-menu');
            const items = Array.from(menu.querySelectorAll('.list-group-item-action:not(.disabled)'));

            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                if (menu.classList.contains('d-none')) {
                    renderComboboxMenu(row, e.target.value);
                    return;
                }
                if (items.length === 0) return;
                e.preventDefault();
                const currentIdx = items.findIndex(el => el.classList.contains('active'));
                const nextIdx = e.key === 'ArrowDown'
                    ? (currentIdx + 1) % items.length
                    : (currentIdx - 1 + items.length) % items.length;
                items.forEach(el => el.classList.remove('active'));
                items[nextIdx].classList.add('active');
                items[nextIdx].scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (!menu.classList.contains('d-none') && items.length > 0) {
                    const activeItem = items.find(el => el.classList.contains('active')) || items[0];
                    activeItem.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
                }
            } else if (e.key === 'Escape') {
                menu.classList.add('d-none');
            }
        } else if (e.target.classList.contains('quantity-input') && e.key === 'Enter') {
            e.preventDefault();
            const productId = row.querySelector('.product-id-input').value;
            if (!productId) {
                row.querySelector('.product-search-input').focus();
                return;
            }
            if (!validateRowQuantity(row) || !e.target.value) {
                e.target.classList.add('is-invalid');
                e.target.focus();
                return;
            }
            addNewRowAndFocus();
        }
    });

    document.addEventListener('click', function(e) {
        if (!e.target.closest('.product-combobox')) {
            closeAllComboboxMenus();
        }
    });

    // Validação completa no envio do formulário
    formMov.addEventListener('submit', function(e) {
        if (!formMov.checkValidity()) {
            e.preventDefault();
            e.stopPropagation();
            formMov.classList.add('was-validated');
            const firstInvalid = formMov.querySelector(':invalid');
            if (firstInvalid) firstInvalid.focus();
            return;
        }

        let hasError = false;
        let firstErrorEl = null;

        getRows().forEach(row => {
            const idInput = row.querySelector('.product-id-input');
            const searchInput = row.querySelector('.product-search-input');
            const errMsg = row.querySelector('.product-error-msg');

            if (!idInput.value) {
                hasError = true;
                searchInput.classList.add('is-invalid');
                errMsg.textContent = 'Selecione um produto da lista.';
                errMsg.classList.remove('d-none');
                if (!firstErrorEl) firstErrorEl = searchInput;
            }

            if (!validateRowQuantity(row) || !row.querySelector('.quantity-input').value) {
                hasError = true;
                const qtyInput = row.querySelector('.quantity-input');
                qtyInput.classList.add('is-invalid');
                if (!firstErrorEl) firstErrorEl = qtyInput;
            }
        });

        if (hasError) {
            e.preventDefault();
            e.stopPropagation();
            if (firstErrorEl) firstErrorEl.focus();
        }
    });
});
</script>

<?php
// Incluir rodapé
include __DIR__ . '/../../includes/footer.php';
?>
