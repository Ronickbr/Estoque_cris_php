<?php
$titulo = 'Importar Vendas';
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
$usuarioId = (string)($_SESSION['usuario_id'] ?? '1');
$usuarioIntId = isset($_SESSION['usuario_id']) ? (int)$_SESSION['usuario_id'] : null;

$importId = trim((string)($_GET['import_id'] ?? $_POST['import_id'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exigirCsrf(url('/pages/vendas/index.php' . ($importId ? '?import_id=' . urlencode($importId) : '')));
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'upload') {
            if (!isset($_FILES['planilha']) || $_FILES['planilha']['error'] !== UPLOAD_ERR_OK) {
                $errCode = $_FILES['planilha']['error'] ?? -1;
                throw new Exception('Erro no envio do arquivo (código ' . $errCode . '). Selecione uma planilha XLS, XLSX ou CSV.');
            }
            $defaultStore = trim((string)($_POST['store_code'] ?? ''));
            $preview = $salesService->createPreviewFromFile(
                $_FILES['planilha']['tmp_name'],
                $_FILES['planilha']['name'],
                $defaultStore,
                $usuarioId
            );
            $newImportId = $preview['import']['id'];
            $_SESSION['mensagem'] = mensagem('info', 'Planilha analisada! Confira o agrupamento e resolva eventuais pendências antes de confirmar a baixa.');
            redirect('/pages/vendas/index.php?import_id=' . urlencode($newImportId));
        }

        if ($action === 'resolve_mapping' && $importId !== '') {
            $externalCode = (string)($_POST['external_code'] ?? '');
            $storeCode = (string)($_POST['store_code'] ?? '');
            $productId = trim((string)($_POST['product_id'] ?? ''));
            $expectedName = trim((string)($_POST['expected_name'] ?? ''));
            $mappingId = trim((string)($_POST['mapping_id'] ?? ''));

            if ($productId === '') {
                throw new Exception('Selecione um produto oficial para salvar o vínculo.');
            }

            $salesService->saveMapping(
                $externalCode,
                $productId,
                $storeCode,
                null,
                $expectedName !== '' ? $expectedName : null,
                'Confirmado na importação',
                true,
                $usuarioIntId,
                $mappingId !== '' ? $mappingId : null
            );

            $_SESSION['mensagem'] = mensagem('success', 'Vínculo do código "' . htmlspecialchars($externalCode) . '" salvo e confirmado!');
            redirect('/pages/vendas/index.php?import_id=' . urlencode($importId));
        }

        if ($action === 'resolve_mappings_batch' && $importId !== '') {
            $rawMappings = [];
            if (!empty($_POST['mappings_json'])) {
                $decoded = json_decode((string)$_POST['mappings_json'], true);
                if (is_array($decoded)) {
                    $rawMappings = $decoded;
                }
            } elseif (isset($_POST['mappings']) && is_array($_POST['mappings'])) {
                $rawMappings = $_POST['mappings'];
            }

            $toSave = [];
            foreach ($rawMappings as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $productId = trim((string)($m['product_id'] ?? ''));
                if ($productId === '') {
                    continue;
                }
                $externalCode = trim((string)($m['external_code'] ?? ''));
                $storeCode = trim((string)($m['store_code'] ?? ''));
                $key = $storeCode . "\0" . $externalCode;
                $toSave[$key] = [
                    'external_code' => $externalCode,
                    'store_code' => $storeCode,
                    'product_id' => $productId,
                    'expected_name' => trim((string)($m['expected_name'] ?? '')),
                    'mapping_id' => trim((string)($m['mapping_id'] ?? '')),
                ];
            }

            if (empty($toSave)) {
                throw new Exception('Selecione pelo menos um produto oficial para salvar e confirmar.');
            }

            $startedTx = !$conn->inTransaction();
            if ($startedTx) {
                $conn->beginTransaction();
            }
            try {
                foreach ($toSave as $item) {
                    $salesService->saveMapping(
                        $item['external_code'],
                        $item['product_id'],
                        $item['store_code'],
                        null,
                        $item['expected_name'] !== '' ? $item['expected_name'] : null,
                        'Confirmado na importação',
                        true,
                        $usuarioIntId,
                        $item['mapping_id'] !== '' ? $item['mapping_id'] : null
                    );
                }
                if ($startedTx) {
                    $conn->commit();
                }
            } catch (Throwable $txErr) {
                if ($startedTx && $conn->inTransaction()) {
                    $conn->rollBack();
                }
                throw $txErr;
            }

            $savedCount = count($toSave);
            $_SESSION['mensagem'] = mensagem('success', $savedCount . ' vínculo(s) salvo(s) e confirmado(s) com sucesso!');
            redirect('/pages/vendas/index.php?import_id=' . urlencode($importId));
        }

        if ($action === 'confirm_import' && $importId !== '') {
            $selectedProducts = isset($_POST['selected_products']) && is_array($_POST['selected_products'])
                ? $_POST['selected_products']
                : [];
            $ackDup = !empty($_POST['acknowledge_duplicate']);

            $result = $salesService->confirmImport($importId, $selectedProducts, $ackDup, $usuarioId);
            $_SESSION['mensagem'] = mensagem(
                $result['skipped_insufficient'] > 0 ? 'warning' : 'success',
                implode(' ', $result['messages']) .
                ($result['skipped_insufficient'] > 0 ? " ({$result['skipped_insufficient']} produto(s) ignorado(s) por estoque insuficiente.)" : '')
            );
            redirect('/pages/vendas/historico.php?id=' . urlencode($importId));
        }

        if ($action === 'cancel_import' && $importId !== '') {
            $stmt = $conn->prepare("UPDATE sales_imports SET status = 'cancelled' WHERE id = ? AND status = 'preview'");
            $stmt->execute([$importId]);
            $_SESSION['mensagem'] = mensagem('secondary', 'Prévia de importação cancelada. Nenhuma baixa foi realizada.');
            redirect('/pages/vendas/index.php');
        }
    } catch (Throwable $e) {
        $_SESSION['mensagem'] = mensagem('danger', $e->getMessage());
        redirect('/pages/vendas/index.php' . ($importId ? '?import_id=' . urlencode($importId) : ''));
    }
}

$preview = null;
if ($importId !== '') {
    try {
        $preview = $salesService->recalculatePreview($importId);
        if ($preview['import']['status'] !== 'preview') {
            redirect('/pages/vendas/historico.php?id=' . urlencode($importId));
        }
    } catch (Throwable $e) {
        $_SESSION['mensagem'] = mensagem('danger', $e->getMessage());
        $preview = null;
    }
}

// Fetch official products for resolution dropdowns
ensureProductActiveColumn($conn);
$allProducts = $conn->query("
    SELECT p.id, p.name, p.stock, p.is_active, mf.name AS manufacturer_name
    FROM products p
    LEFT JOIN manufacturers mf ON p.manufacturer_id = mf.id
    ORDER BY p.is_active DESC, p.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$productsByManufacturer = [];
$productsWithoutManufacturer = [];
foreach ($allProducts as $prod) {
    $manufacturerName = trim((string)($prod['manufacturer_name'] ?? ''));
    if ($manufacturerName === '') {
        $productsWithoutManufacturer[] = $prod;
    } else {
        $productsByManufacturer[$manufacturerName][] = $prod;
    }
}
uksort($productsByManufacturer, 'strnatcasecmp');
if (!empty($productsWithoutManufacturer)) {
    $productsByManufacturer['Sem fabricante'] = $productsWithoutManufacturer;
}

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
        <div>
            <h1 class="h3 mb-1"><i class="bi bi-file-earmark-spreadsheet me-2 text-primary"></i>Importar Planilha de Vendas</h1>
            <p class="text-muted mb-0">Envie a planilha de vendas (XLS, XLSX ou CSV), confira os agrupamentos e confirme a baixa no estoque.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= url('/pages/vendas/vinculos.php') ?>" class="btn btn-outline-primary">
                <i class="bi bi-link-45deg me-1"></i> Vínculos de Códigos
            </a>
            <a href="<?= url('/pages/vendas/historico.php') ?>" class="btn btn-outline-secondary">
                <i class="bi bi-clock-history me-1"></i> Histórico de Importações
            </a>
        </div>
    </div>

    <?php if (isset($_SESSION['mensagem'])): ?>
        <?= $_SESSION['mensagem']; unset($_SESSION['mensagem']); ?>
    <?php endif; ?>

    <!-- Formulário de Upload -->
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white py-3">
            <h5 class="mb-0"><i class="bi bi-cloud-upload me-2"></i>Enviar Nova Planilha</h5>
        </div>
        <div class="card-body">
            <form method="POST" enctype="multipart/form-data" class="row g-3 align-items-end">
                <?= campoCsrf() ?>
                <input type="hidden" name="action" value="upload">
                <div class="col-md-6">
                    <label for="planilha" class="form-label fw-semibold">Arquivo da Planilha (.xls, .xlsx, .csv) <span class="text-danger">*</span></label>
                    <input type="file" class="form-control" id="planilha" name="planilha" accept=".xls,.xlsx,.csv" required>
                    <div class="form-text">Colunas obrigatórias: <strong>Produto</strong>, <strong>Código</strong> e <strong>Quantidade</strong>. Opcionais: <em>Loja</em>, <em>Nota/Pedido</em>.</div>
                </div>
                <div class="col-md-3">
                    <label for="store_code" class="form-label fw-semibold">Loja / Canal (opcional)</label>
                    <input type="text" class="form-control" id="store_code" name="store_code" placeholder="Ex.: ML, Loja 1 (ou vazio = global)">
                    <div class="form-text">Evita conflito entre códigos iguais de lojas diferentes.</div>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-search me-1"></i> Ler e Gerar Prévia
                    </button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($preview): 
        $imp = $preview['import'];
        $sum = $preview['summary'];
        $grouped = $preview['grouped_matched'];
        $pending = $preview['pending_items'];
        $errors = $preview['error_items'];
        $needsDupAck = (!$sum['has_sale_identifiers']) || ($sum['previous_same_file'] !== null);
        $validMatchedCount = count(array_filter($grouped, static fn($g) => $g['status'] === 'matched'));
    ?>
    <!-- Resumo da Prévia -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="text-muted small">Linhas Lidas</div>
                    <div class="h4 mb-0 fw-bold"><?= (int)$sum['total_rows'] ?></div>
                    <div class="small text-muted">Qtd total planilha: <strong><?= number_format((float)$sum['total_quantity'], 0, ',', '.') ?></strong></div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100 border-start border-success border-4">
                <div class="card-body">
                    <div class="text-muted small">Produtos Reconhecidos</div>
                    <div class="h4 mb-0 fw-bold text-success"><?= (int)$sum['recognized_products_count'] ?></div>
                    <div class="small text-muted">Qtd pronta p/ baixa: <strong><?= (int)$sum['recognized_quantity'] ?></strong></div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100 border-start border-warning border-4">
                <div class="card-body">
                    <div class="text-muted small">Pendências / Conferência</div>
                    <div class="h4 mb-0 fw-bold text-warning"><?= (int)$sum['pending_rows_count'] ?></div>
                    <div class="small text-muted">Não serão baixadas até revisão</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100 border-start border-danger border-4">
                <div class="card-body">
                    <div class="text-muted small">Erros / Estoque Insuficiente</div>
                    <div class="h4 mb-0 fw-bold text-danger"><?= (int)$sum['error_rows_count'] + (int)$sum['insufficient_stock_count'] ?></div>
                    <div class="small text-muted">Arquivo: <code><?= htmlspecialchars($imp['filename']) ?></code></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Alertas de Duplicidade (Requisito 11) -->
    <?php if ($sum['previous_same_file']): ?>
        <div class="alert alert-danger d-flex align-items-start gap-2">
            <i class="bi bi-exclamation-octagon-fill fs-4"></i>
            <div>
                <strong>Atenção — Arquivo já importado anteriormente!</strong><br>
                Um arquivo idêntico (<code><?= htmlspecialchars($sum['previous_same_file']['filename']) ?></code>) já foi processado em
                <strong><?= formatarData($sum['previous_same_file']['confirmed_at'] ?: $sum['previous_same_file']['created_at']) ?></strong>
                (status: <?= htmlspecialchars($sum['previous_same_file']['status']) ?>).
                Confirme apenas se tiver certeza de que deseja registrar uma nova baixa.
            </div>
        </div>
    <?php endif; ?>

    <?php if (!$sum['has_sale_identifiers']): ?>
        <div class="alert alert-warning d-flex align-items-start gap-2">
            <i class="bi bi-exclamation-triangle-fill fs-4"></i>
            <div>
                <strong>Detecção de duplicidade limitada:</strong> Esta planilha não possui coluna de identificador único de venda/NF/pedido.
                Não é possível garantir automaticamente se estas vendas já foram lançadas antes. Confira o período do relatório antes de confirmar.
            </div>
        </div>
    <?php endif; ?>

    <!-- Abas de Prévia / Pendências / Erros -->
    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item">
            <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-reconhecidos" type="button">
                <i class="bi bi-check-circle me-1 text-success"></i> Produtos Reconhecidos (<?= count($grouped) ?>)
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-pendentes" type="button">
                <i class="bi bi-exclamation-circle me-1 text-warning"></i> Pendências &amp; Conferência (<?= count($pending) ?>)
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-erros" type="button">
                <i class="bi bi-x-circle me-1 text-danger"></i> Erros &amp; Duplicidades (<?= count($errors) ?>)
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <!-- TAB 1: RECONHECIDOS -->
        <div class="tab-pane fade show active" id="tab-reconhecidos">
            <form method="POST" id="confirmImportForm">
                <?= campoCsrf() ?>
                <input type="hidden" name="action" value="confirm_import">
                <input type="hidden" name="import_id" value="<?= htmlspecialchars($imp['id']) ?>">

                <div class="card shadow-sm mb-3">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 40px;"><input type="checkbox" class="form-check-input" id="selectAllMatched" checked></th>
                                        <th>Produto Oficial</th>
                                        <th>Códigos Encontrados</th>
                                        <th class="text-center">Qtd Baixa</th>
                                        <th class="text-center">Estoque Atual → Após</th>
                                        <th>Nomes Originais Recebidos</th>
                                        <th>Linhas</th>
                                        <th>Situação</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($grouped)): ?>
                                        <tr><td colspan="9" class="text-center py-4 text-muted">Nenhum produto pronto para baixa. Resolva as pendências na aba ao lado.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($grouped as $idx => $g): 
                                            $isInsufficient = $g['status'] === 'insufficient_stock';
                                        ?>
                                        <tr class="<?= $isInsufficient ? 'table-danger' : '' ?>">
                                            <td>
                                                <input type="checkbox"
                                                       class="form-check-input matched-checkbox"
                                                       name="selected_products[]"
                                                       value="<?= htmlspecialchars($g['product_id']) ?>"
                                                       <?= $isInsufficient ? 'disabled' : 'checked' ?>>
                                            </td>
                                            <td>
                                                <div class="fw-semibold"><?= htmlspecialchars($g['product_name']) ?></div>
                                                <small class="text-muted"><?= htmlspecialchars($g['manufacturer_name'] ?: 'Sem fabricante') ?></small>
                                            </td>
                                            <td>
                                                <?php foreach ($g['codes'] as $c): ?>
                                                    <span class="badge bg-light text-dark border font-monospace me-1"><?= htmlspecialchars($c) ?></span>
                                                <?php endforeach; ?>
                                            </td>
                                            <td class="text-center fw-bold fs-6"><?= (int)$g['total_quantity'] ?></td>
                                            <td class="text-center">
                                                <span class="badge bg-secondary"><?= (int)$g['current_stock'] ?></span>
                                                <i class="bi bi-arrow-right mx-1"></i>
                                                <span class="badge <?= $isInsufficient ? 'bg-danger' : 'bg-success' ?>"><?= (int)$g['stock_after'] ?></span>
                                            </td>
                                            <td><small><?= htmlspecialchars(implode(' | ', $g['original_names'])) ?></small></td>
                                            <td><small class="font-monospace"><?= htmlspecialchars(implode(' | ', $g['source_rows'])) ?></small></td>
                                            <td>
                                                <?php if ($isInsufficient): ?>
                                                    <span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Estoque insuficiente</span>
                                                <?php else: ?>
                                                    <span class="badge bg-success"><i class="bi bi-check2 me-1"></i>Pronto</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-info"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#linesModal"
                                                        data-product="<?= htmlspecialchars($g['product_name']) ?>"
                                                        data-lines='<?= htmlspecialchars(json_encode($g['lines'], JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>'>
                                                    <i class="bi bi-list-ul"></i> Detalhes
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Barra de Confirmação Explícita -->
                <div class="card shadow-sm border-primary">
                    <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
                        <div>
                            <?php if ($needsDupAck): ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="acknowledge_duplicate" value="1" id="ackDup" required>
                                    <label class="form-check-label fw-semibold text-danger" for="ackDup">
                                        Confirmo que verifiquei possíveis repetições e desejo efetivar as baixas selecionadas.
                                    </label>
                                </div>
                            <?php else: ?>
                                <span class="text-muted small"><i class="bi bi-shield-check text-success me-1"></i> Somente os produtos selecionados acima com estoque suficiente terão baixa registrada.</span>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-success btn-lg" <?= $validMatchedCount === 0 ? 'disabled' : '' ?>>
                                <i class="bi bi-check2-all me-1"></i> Confirmar Baixa no Estoque (<?= $validMatchedCount ?>)
                            </button>
                        </div>
                    </div>
                </div>
            </form>

            <form method="POST" class="mt-2 text-end">
                <?= campoCsrf() ?>
                <input type="hidden" name="action" value="cancel_import">
                <input type="hidden" name="import_id" value="<?= htmlspecialchars($imp['id']) ?>">
                <button type="submit" class="btn btn-outline-secondary btn-sm" onclick="return confirm('Descartar esta prévia de importação?');">
                    <i class="bi bi-x-lg me-1"></i> Cancelar Prévia
                </button>
            </form>
        </div>

        <!-- TAB 2: PENDÊNCIAS & CONFERÊNCIA -->
        <div class="tab-pane fade" id="tab-pendentes">
            <form method="POST" id="resolveMappingsForm">
                <?= campoCsrf() ?>
                <input type="hidden" name="action" value="resolve_mappings_batch">
                <input type="hidden" name="import_id" value="<?= htmlspecialchars($imp['id']) ?>">
                <input type="hidden" name="mappings_json" id="mappingsJsonInput" value="">

                <div class="card shadow-sm">
                    <?php if (!empty($pending)): ?>
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="text-muted small">
                            <i class="bi bi-info-circle me-1"></i>
                            Selecione os produtos oficiais desejados e clique em <strong>Salvar &amp; Confirmar</strong> para aplicar todas as associações de uma vez.
                        </span>
                        <button type="submit" class="btn btn-primary pending-save-btn" disabled>
                            <i class="bi bi-save me-1"></i> Salvar &amp; Confirmar (<span class="pending-selected-count">0</span>)
                        </button>
                    </div>
                    <?php endif; ?>

                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>Linha</th>
                                        <th>Loja</th>
                                        <th>Código</th>
                                        <th>Nome na Planilha</th>
                                        <th class="text-center">Qtd</th>
                                        <th>Situação / Observação</th>
                                        <th style="min-width: 320px;">Associar Produto Oficial</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($pending)): ?>
                                        <tr><td colspan="7" class="text-center py-4 text-muted">Nenhuma pendência encontrada!</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($pending as $idx => $p): ?>
                                        <tr>
                                            <td class="font-monospace"><?= (int)$p['row_number'] ?></td>
                                            <td><?= $p['store_code'] !== '' ? htmlspecialchars($p['store_code']) : '<span class="text-muted">Global</span>' ?></td>
                                            <td><span class="badge bg-light text-dark border font-monospace"><?= htmlspecialchars($p['external_code']) ?></span></td>
                                            <td><?= htmlspecialchars($p['original_name']) ?></td>
                                            <td class="text-center fw-bold"><?= (int)$p['quantity'] ?></td>
                                            <td>
                                                <span class="badge bg-warning text-dark mb-1"><?= htmlspecialchars($p['status']) ?></span><br>
                                                <small class="text-muted"><?= htmlspecialchars($p['status_message']) ?></small>
                                            </td>
                                            <td>
                                                <input type="hidden" name="mappings[<?= $idx ?>][external_code]" value="<?= htmlspecialchars($p['external_code']) ?>">
                                                <input type="hidden" name="mappings[<?= $idx ?>][store_code]" value="<?= htmlspecialchars($p['store_code']) ?>">
                                                <input type="hidden" name="mappings[<?= $idx ?>][expected_name]" value="<?= htmlspecialchars($p['original_name']) ?>">
                                                <input type="hidden" name="mappings[<?= $idx ?>][mapping_id]" value="<?= htmlspecialchars((string)$p['mapping_id']) ?>">
                                                <select name="mappings[<?= $idx ?>][product_id]"
                                                        class="form-select form-select-sm pending-product-select"
                                                        data-external-code="<?= htmlspecialchars($p['external_code']) ?>"
                                                        data-store-code="<?= htmlspecialchars($p['store_code']) ?>"
                                                        data-expected-name="<?= htmlspecialchars($p['original_name']) ?>"
                                                        data-mapping-id="<?= htmlspecialchars((string)$p['mapping_id']) ?>">
                                                    <option value="">-- Escolha o produto --</option>
                                                    <?php foreach ($productsByManufacturer as $manufacturerLabel => $manufacturerProducts): ?>
                                                        <optgroup label="<?= htmlspecialchars($manufacturerLabel) ?>">
                                                            <?php foreach ($manufacturerProducts as $prod): ?>
                                                                <option value="<?= htmlspecialchars($prod['id']) ?>" <?= ($p['product_id'] === $prod['id']) ? 'selected' : '' ?>>
                                                                    <?= htmlspecialchars($prod['name']) ?> (Est: <?= (int)$prod['stock'] ?>)<?= ((int)($prod['is_active'] ?? 1) === 0) ? ' [Inativo]' : '' ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                        </optgroup>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <?php if (!empty($pending)): ?>
                    <div class="card-footer bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="text-muted small">
                            Somente as linhas com produto oficial selecionado serão salvas e confirmadas.
                        </span>
                        <button type="submit" class="btn btn-primary pending-save-btn" disabled>
                            <i class="bi bi-save me-1"></i> Salvar &amp; Confirmar (<span class="pending-selected-count">0</span>)
                        </button>
                    </div>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- TAB 3: ERROS & DUPLICIDADES -->
        <div class="tab-pane fade" id="tab-erros">
            <div class="card shadow-sm">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Linha</th>
                                    <th>Código</th>
                                    <th>Nome na Planilha</th>
                                    <th>Qtd Recebida</th>
                                    <th>Motivo</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($errors)): ?>
                                    <tr><td colspan="5" class="text-center py-4 text-muted">Nenhum erro ou duplicidade detectada.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($errors as $e): ?>
                                    <tr class="table-danger">
                                        <td class="font-monospace"><?= (int)$e['row_number'] ?></td>
                                        <td><span class="badge bg-light text-dark border font-monospace"><?= htmlspecialchars($e['external_code']) ?></span></td>
                                        <td><?= htmlspecialchars($e['original_name']) ?></td>
                                        <td><code><?= htmlspecialchars($e['quantity_raw']) ?></code></td>
                                        <td><?= htmlspecialchars($e['status_message']) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Modal Detalhes das Linhas -->
<div class="modal fade" id="linesModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="linesModalTitle">Detalhes das Linhas</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body p-0">
                <table class="table table-sm table-striped mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Linha</th>
                            <th>Loja</th>
                            <th>Código</th>
                            <th>Nome Original</th>
                            <th class="text-center">Qtd</th>
                            <th>ID Venda</th>
                        </tr>
                    </thead>
                    <tbody id="linesModalBody"></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const selectAll = document.getElementById('selectAllMatched');
    if (selectAll) {
        selectAll.addEventListener('change', function () {
            document.querySelectorAll('.matched-checkbox:not(:disabled)').forEach(cb => {
                cb.checked = selectAll.checked;
            });
        });
    }

    const linesModal = document.getElementById('linesModal');
    if (linesModal) {
        linesModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            const product = btn.getAttribute('data-product');
            const lines = JSON.parse(btn.getAttribute('data-lines') || '[]');
            document.getElementById('linesModalTitle').textContent = 'Linhas agrupadas: ' + product;
            const tbody = document.getElementById('linesModalBody');
            tbody.innerHTML = '';
            lines.forEach(l => {
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td class="font-monospace">${l.row_number}</td>
                    <td>${l.store_code || '<span class="text-muted">Global</span>'}</td>
                    <td><code>${escapeHtml(l.external_code)}</code></td>
                    <td>${escapeHtml(l.original_name)}</td>
                    <td class="text-center fw-bold">${parseInt(l.quantity, 10)}</td>
                    <td>${l.sale_identifier ? escapeHtml(l.sale_identifier) : '-'}</td>
                `;
                tbody.appendChild(tr);
            });
        });
    }

    const resolveMappingsForm = document.getElementById('resolveMappingsForm');
    if (resolveMappingsForm) {
        const selects = resolveMappingsForm.querySelectorAll('.pending-product-select');
        const saveBtns = resolveMappingsForm.querySelectorAll('.pending-save-btn');
        const countBadges = resolveMappingsForm.querySelectorAll('.pending-selected-count');
        const jsonInput = document.getElementById('mappingsJsonInput');

        const updatePendingCount = () => {
            let count = 0;
            selects.forEach(sel => {
                if (sel.value !== '') count++;
            });
            countBadges.forEach(el => { el.textContent = count; });
            saveBtns.forEach(btn => { btn.disabled = count === 0; });
        };

        selects.forEach(sel => sel.addEventListener('change', updatePendingCount));
        updatePendingCount();

        resolveMappingsForm.addEventListener('submit', function (e) {
            const payload = [];
            selects.forEach(sel => {
                if (sel.value !== '') {
                    payload.push({
                        external_code: sel.dataset.externalCode || '',
                        store_code: sel.dataset.storeCode || '',
                        expected_name: sel.dataset.expectedName || '',
                        mapping_id: sel.dataset.mappingId || '',
                        product_id: sel.value
                    });
                }
            });

            if (payload.length === 0) {
                e.preventDefault();
                return;
            }

            if (jsonInput) {
                jsonInput.value = JSON.stringify(payload);
                resolveMappingsForm.querySelectorAll('[name^="mappings["]').forEach(el => {
                    el.disabled = true;
                });
            }
        });
    }

    function escapeHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
