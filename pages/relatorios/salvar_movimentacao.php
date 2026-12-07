<?php
require_once __DIR__ . '/../../includes/funcoes.php';
require_once __DIR__ . '/../../config/database.php';

// Carregar serviço de estoque
if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
} else {
    require_once __DIR__ . '/../../src/Services/StockService.php';
}

use Estoque\Services\StockService;

verificarLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/pages/relatorios/index.php');
}

exigirCsrf('/pages/relatorios/index.php');

try {
    ensureMovementReasonsEnum($conn);
    $conn->beginTransaction();

    // Obter arrays dos itens e campos do cabeçalho (Master-Detail)
    $products = $_POST['products'] ?? [];
    $quantities = $_POST['quantities'] ?? [];

    $isMasterDetail = isset($_POST['type']) && !is_array($_POST['type']);
    $masterType = $isMasterDetail ? trim((string)$_POST['type']) : null;
    $masterReason = ($isMasterDetail && isset($_POST['movement_reason']) && trim((string)$_POST['movement_reason']) !== '')
        ? limparEntrada($_POST['movement_reason'])
        : null;
    $masterDate = $isMasterDetail ? trim((string)($_POST['movement_date'] ?? '')) : null;
    $masterNote = ($isMasterDetail && isset($_POST['notes']) && !is_array($_POST['notes']) && trim((string)$_POST['notes']) !== '')
        ? limparEntrada($_POST['notes'])
        : null;

    // Fallback para payload legado em arrays
    $types = $_POST['types'] ?? [];
    $movement_reasons = $_POST['movement_reasons'] ?? [];
    $notes = $_POST['notes'] ?? [];
    $movement_dates = $_POST['movement_dates'] ?? [];

    unset($_POST['manufacturers'], $_POST['manufacturer_id']);

    // Validar se há pelo menos uma movimentação
    if (empty($products) || !is_array($products) || !is_array($quantities)) {
        throw new Exception('É necessário informar pelo menos um produto.');
    }

    if (count($products) !== count($quantities)) {
        throw new Exception('Dados inválidos ou incompletos.');
    }

    if (!$isMasterDetail && (count($products) !== count($types) || count($products) !== count($movement_dates))) {
        throw new Exception('Dados inválidos ou incompletos.');
    }

    $currentDate = date('Y-m-d');
    $movementsList = [];
    $seenProducts = [];

    for ($i = 0; $i < count($products); $i++) {
        $pId = limparEntrada($products[$i]);
        $type = $isMasterDetail ? $masterType : ($types[$i] ?? '');
        $reason = $isMasterDetail
            ? $masterReason
            : (isset($movement_reasons[$i]) && trim((string)$movement_reasons[$i]) !== '' ? limparEntrada($movement_reasons[$i]) : null);
        $qty = (int)$quantities[$i];
        $note = $isMasterDetail
            ? $masterNote
            : (!empty($notes[$i]) ? limparEntrada($notes[$i]) : null);
        $mDate = $isMasterDetail ? $masterDate : ($movement_dates[$i] ?? '');

        if (empty($pId)) {
            throw new Exception('Produto não selecionado.');
        }

        if (isset($seenProducts[$pId])) {
            throw new Exception('Não é permitido informar o mesmo produto mais de uma vez na mesma movimentação.');
        }
        $seenProducts[$pId] = true;

        if (!empty($mDate)) {
            if ($mDate > $currentDate) {
                throw new Exception('A data da movimentação não pode ser futura.');
            }
            $datetimeToUse = (strlen($mDate) === 10) ? $mDate . ' ' . date('H:i:s') : $mDate;
        } else {
            $datetimeToUse = date('Y-m-d H:i:s');
        }

        $movementsList[] = [
            'product_id' => $pId,
            'type' => $type,
            'movement_reason' => $reason,
            'quantity' => $qty,
            'notes' => $note,
            'created_at' => $datetimeToUse
        ];
    }

    $stockService = new StockService($conn);
    $usuarioId = $_SESSION['usuario_id'] ?? '1';
    $stockService->processBatchMovements($movementsList, $usuarioId);

    $conn->commit();
    $_SESSION['mensagem'] = mensagem('success', 'Movimentações registradas e estoque atualizado com sucesso!');

} catch (Exception $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    $_SESSION['mensagem'] = mensagem('danger', 'Erro ao registrar movimentações: ' . $e->getMessage());
}

redirect('/pages/relatorios/index.php');
