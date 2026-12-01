<?php

namespace Estoque\Services;

use PDO;
use Exception;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;

class SalesImportService
{
    private PDO $conn;
    private StockService $stockService;

    public const CONFIRMATION_NOTE_KEYWORDS = [
        'conferir',
        'peso',
        'marca',
        'fabricante',
        'dosagem',
        'apresentacao',
        'semelhanca',
    ];

    public function __construct(PDO $conn, ?StockService $stockService = null)
    {
        $this->conn = $conn;
        $this->stockService = $stockService ?? new StockService($conn);
    }

    /**
     * Parses an uploaded XLS, XLSX, or CSV spreadsheet into normalized raw rows.
     *
     * @return array{rows: array<int, array<string, mixed>>, has_sale_identifiers: bool, has_store_column: bool, headers: array<int, string>}
     */
    public function parseSpreadsheet(string $filePath, string $originalFilename): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new Exception('Arquivo enviado não encontrado ou sem permissão de leitura.');
        }

        $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xls', 'xlsx', 'csv'], true)) {
            throw new Exception('Formato de arquivo não suportado. Envie arquivos XLS, XLSX ou CSV.');
        }

        try {
            if ($ext === 'csv') {
                $reader = new CsvReader();
                $delimiter = $this->detectCsvDelimiter($filePath);
                $reader->setDelimiter($delimiter);
                $reader->setInputEncoding('UTF-8');
                $spreadsheet = $reader->load($filePath);
            } else {
                $spreadsheet = IOFactory::load($filePath);
            }
        } catch (\Throwable $e) {
            throw new Exception('Não foi possível ler a planilha: ' . $e->getMessage());
        }

        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestDataRow();
        $highestColIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        if ($highestRow < 2) {
            throw new Exception('A planilha está vazia ou não possui linhas de dados.');
        }

        // Read header row (row 1)
        $headers = [];
        $colMap = [];
        for ($col = 1; $col <= $highestColIndex; $col++) {
            $rawHeader = trim((string)$sheet->getCellByColumnAndRow($col, 1)->getFormattedValue());
            $headers[$col] = $rawHeader;
            $norm = $this->normalizeText($rawHeader);
            if ($norm === '') {
                continue;
            }

            if (!isset($colMap['product']) && in_array($norm, ['produto', 'nome', 'nome produto', 'descricao', 'descricao produto', 'item'], true)) {
                $colMap['product'] = $col;
            } elseif (!isset($colMap['code']) && in_array($norm, ['codigo', 'cod', 'codigo produto', 'sku', 'ean', 'referencia'], true)) {
                $colMap['code'] = $col;
            } elseif (!isset($colMap['quantity']) && in_array($norm, ['quantidade', 'qtd', 'qtde', 'quant', 'qtd vendida'], true)) {
                $colMap['quantity'] = $col;
            } elseif (!isset($colMap['store']) && in_array($norm, ['loja', 'filial', 'unidade', 'store', 'canal'], true)) {
                $colMap['store'] = $col;
            } elseif (!isset($colMap['sale_id']) && in_array($norm, ['nota', 'nf', 'nfe', 'numero nota', 'pedido', 'id venda', 'venda', 'cupom', 'documento', 'chave'], true)) {
                $colMap['sale_id'] = $col;
            }
        }

        $missing = [];
        if (!isset($colMap['product'])) {
            $missing[] = 'Produto';
        }
        if (!isset($colMap['code'])) {
            $missing[] = 'Código';
        }
        if (!isset($colMap['quantity'])) {
            $missing[] = 'Quantidade';
        }
        if (!empty($missing)) {
            throw new Exception(
                'Colunas obrigatórias ausentes na planilha: ' . implode(', ', $missing) .
                '. Cabeçalhos encontrados: ' . implode(', ', array_filter($headers))
            );
        }

        $rows = [];
        for ($r = 2; $r <= $highestRow; $r++) {
            $productCell = $sheet->getCellByColumnAndRow($colMap['product'], $r);
            $codeCell = $sheet->getCellByColumnAndRow($colMap['code'], $r);
            $qtyCell = $sheet->getCellByColumnAndRow($colMap['quantity'], $r);

            $originalName = trim((string)$productCell->getFormattedValue());
            $externalCode = $this->extractCodeAsString($codeCell);
            $qtyRaw = trim((string)$qtyCell->getFormattedValue());
            $qtyNumericRaw = $qtyCell->getValue();

            // Skip completely blank lines
            if ($originalName === '' && $externalCode === '' && $qtyRaw === '') {
                continue;
            }

            $storeCode = '';
            if (isset($colMap['store'])) {
                $storeCode = trim((string)$sheet->getCellByColumnAndRow($colMap['store'], $r)->getFormattedValue());
            }

            $saleIdentifier = null;
            if (isset($colMap['sale_id'])) {
                $val = trim((string)$sheet->getCellByColumnAndRow($colMap['sale_id'], $r)->getFormattedValue());
                $saleIdentifier = $val !== '' ? $val : null;
            }

            $parsedQty = $this->parseQuantity($qtyRaw, $qtyNumericRaw);

            $rows[] = [
                'row_number' => $r,
                'original_name' => $originalName,
                'external_code' => $externalCode,
                'quantity_raw' => $qtyRaw !== '' ? $qtyRaw : (string)$qtyNumericRaw,
                'quantity' => $parsedQty['value'],
                'quantity_valid' => $parsedQty['valid'],
                'quantity_error' => $parsedQty['error'],
                'store_code' => $storeCode,
                'sale_identifier' => $saleIdentifier,
            ];
        }

        if (empty($rows)) {
            throw new Exception('Nenhuma linha de venda válida encontrada na planilha.');
        }

        $hasSaleIdentifiers = isset($colMap['sale_id']) && count(array_filter($rows, static fn($row) => $row['sale_identifier'] !== null)) > 0;

        return [
            'rows' => $rows,
            'has_sale_identifiers' => $hasSaleIdentifiers,
            'has_store_column' => isset($colMap['store']),
            'headers' => array_values($headers),
        ];
    }

    /**
     * Analyzes a spreadsheet file, saves a preview import record, and returns full preview data.
     */
    public function createPreviewFromFile(
        string $filePath,
        string $originalFilename,
        string $defaultStoreCode = '',
        string $usuarioId = '1'
    ): array {
        $fileHash = hash_file('sha256', $filePath);
        $parsed = $this->parseSpreadsheet($filePath, $originalFilename);

        $importId = StockService::generateUuid();
        $now = date('Y-m-d H:i:s');
        $defaultStoreCode = trim($defaultStoreCode);

        $stmtInsertImport = $this->conn->prepare("
            INSERT INTO sales_imports
            (id, filename, file_hash, store_code, has_sale_identifiers, duplicate_warning_acknowledged, status, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, 0, 'preview', ?, ?)
        ");
        $stmtInsertImport->execute([
            $importId,
            $originalFilename,
            $fileHash,
            $defaultStoreCode,
            $parsed['has_sale_identifiers'] ? 1 : 0,
            (string)$usuarioId,
            $now,
        ]);

        $stmtInsertItem = $this->conn->prepare("
            INSERT INTO sales_import_items
            (id, import_id, `row_number`, store_code, sale_identifier, row_fingerprint, external_code, original_name, quantity_raw, quantity, product_id, mapping_id, status, status_message, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, 'matched', NULL, ?)
        ");

        foreach ($parsed['rows'] as $row) {
            $rowStore = $row['store_code'] !== '' ? $row['store_code'] : $defaultStoreCode;
            $fingerprint = hash('sha256', implode('|', [
                $row['row_number'],
                $rowStore,
                (string)$row['sale_identifier'],
                $row['external_code'],
                $row['original_name'],
                $row['quantity_raw'],
            ]));

            $stmtInsertItem->execute([
                StockService::generateUuid(),
                $importId,
                $row['row_number'],
                $rowStore,
                $row['sale_identifier'],
                $fingerprint,
                $row['external_code'],
                $row['original_name'],
                $row['quantity_raw'],
                $row['quantity'],
                $now,
            ]);
        }

        return $this->recalculatePreview($importId);
    }

    /**
     * Re-evaluates all items in a preview import against current product_code_mappings and stock.
     */
    public function recalculatePreview(string $importId): array
    {
        $stmtImp = $this->conn->prepare("SELECT * FROM sales_imports WHERE id = ?");
        $stmtImp->execute([$importId]);
        $import = $stmtImp->fetch(PDO::FETCH_ASSOC);
        if (!$import) {
            throw new Exception('Importação não encontrada.');
        }

        $stmtItems = $this->conn->prepare("SELECT * FROM sales_import_items WHERE import_id = ? ORDER BY `row_number` ASC");
        $stmtItems->execute([$importId]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        $productsById = $this->getProductsMap();
        $stmtDupSale = $this->conn->prepare("
            SELECT id, import_id FROM sales_import_items
            WHERE store_code = ? AND sale_identifier = ? AND status = 'processed' AND import_id != ?
            LIMIT 1
        ");

        $stmtUpdateItem = $this->conn->prepare("
            UPDATE sales_import_items
            SET product_id = ?, mapping_id = ?, status = ?, status_message = ?
            WHERE id = ?
        ");

        $totalQty = 0.0;
        $pendingRowsCount = 0;
        $evaluatedItems = [];

        foreach ($items as $item) {
            $qty = $item['quantity'] !== null ? (float)$item['quantity'] : null;
            $qtyValid = $qty !== null && $qty > 0 && floor($qty) == $qty;
            if ($qtyValid) {
                $totalQty += $qty;
            }

            $productId = null;
            $mappingId = null;
            $status = 'matched';
            $message = 'Pronto para baixa';

            if ($item['status'] === 'processed') {
                $evaluatedItems[] = $item;
                continue;
            }

            if (!$qtyValid) {
                $status = 'invalid_quantity';
                $message = 'Quantidade inválida ("' . $item['quantity_raw'] . '"). Deve ser um número inteiro positivo.';
                $pendingRowsCount++;
            } elseif ($item['external_code'] === '') {
                $status = 'unknown_code';
                $message = 'Linha sem código de produto.';
                $pendingRowsCount++;
            } elseif ($item['sale_identifier'] !== null && $item['sale_identifier'] !== '') {
                $stmtDupSale->execute([$item['store_code'], $item['sale_identifier'], $importId]);
                $dup = $stmtDupSale->fetch(PDO::FETCH_ASSOC);
                if ($dup) {
                    $status = 'duplicate_sale';
                    $message = 'Venda já importada anteriormente (ID venda: ' . $item['sale_identifier'] . ').';
                    $pendingRowsCount++;
                }
            }

            if ($status === 'matched') {
                $resolution = $this->resolveCode($item['external_code'], $item['store_code'], $item['original_name'], $productsById);
                $status = $resolution['status'];
                $message = $resolution['message'];
                $productId = $resolution['product_id'];
                $mappingId = $resolution['mapping_id'];

                if ($status !== 'matched') {
                    $pendingRowsCount++;
                }
            }

            $stmtUpdateItem->execute([$productId, $mappingId, $status, $message, $item['id']]);
            $item['product_id'] = $productId;
            $item['mapping_id'] = $mappingId;
            $item['status'] = $status;
            $item['status_message'] = $message;
            $evaluatedItems[] = $item;
        }

        // Group matched items by official product_id
        $groupedMatched = [];
        $pendingItems = [];
        $errorItems = [];

        foreach ($evaluatedItems as $item) {
            if ($item['status'] === 'matched' && !empty($item['product_id']) && isset($productsById[$item['product_id']])) {
                $pId = $item['product_id'];
                $prod = $productsById[$pId];
                if (!isset($groupedMatched[$pId])) {
                    $groupedMatched[$pId] = [
                        'product_id' => $pId,
                        'product_name' => $prod['name'],
                        'manufacturer_name' => $prod['manufacturer_name'] ?? '',
                        'current_stock' => (int)$prod['stock'],
                        'total_quantity' => 0,
                        'codes' => [],
                        'original_names' => [],
                        'source_rows' => [],
                        'lines' => [],
                        'status' => 'matched',
                        'notes' => [],
                    ];
                }
                $qtyInt = (int)$item['quantity'];
                $groupedMatched[$pId]['total_quantity'] += $qtyInt;
                if (!in_array($item['external_code'], $groupedMatched[$pId]['codes'], true)) {
                    $groupedMatched[$pId]['codes'][] = $item['external_code'];
                }
                if (!in_array($item['original_name'], $groupedMatched[$pId]['original_names'], true)) {
                    $groupedMatched[$pId]['original_names'][] = $item['original_name'];
                }
                $groupedMatched[$pId]['source_rows'][] = (int)$item['row_number'];
                $groupedMatched[$pId]['lines'][] = $item;
            } elseif (in_array($item['status'], ['invalid_quantity', 'duplicate_sale'], true)) {
                $errorItems[] = $item;
            } else {
                $pendingItems[] = $item;
            }
        }

        $insufficientStockCount = 0;
        $recognizedQty = 0;
        foreach ($groupedMatched as &$group) {
            $recognizedQty += $group['total_quantity'];
            $group['stock_after'] = $group['current_stock'] - $group['total_quantity'];
            if ($group['stock_after'] < 0) {
                $group['status'] = 'insufficient_stock';
                $group['status_message'] = "Estoque insuficiente (atual: {$group['current_stock']}, saída: {$group['total_quantity']}).";
                $insufficientStockCount++;
            } else {
                $group['status_message'] = 'Pronto para baixa';
            }
        }
        unset($group);

        uasort($groupedMatched, static fn($a, $b) => strcasecmp($a['product_name'], $b['product_name']));

        // Check previous imports with same file_hash
        $stmtPrevHash = $this->conn->prepare("
            SELECT id, filename, status, created_at, confirmed_at
            FROM sales_imports
            WHERE file_hash = ? AND id != ? AND status IN ('completed', 'partial')
            ORDER BY created_at DESC
            LIMIT 1
        ");
        $stmtPrevHash->execute([$import['file_hash'], $importId]);
        $previousSameFile = $stmtPrevHash->fetch(PDO::FETCH_ASSOC) ?: null;

        $summary = [
            'total_rows' => count($evaluatedItems),
            'total_quantity' => $totalQty,
            'recognized_products_count' => count($groupedMatched),
            'recognized_quantity' => $recognizedQty,
            'pending_rows_count' => count($pendingItems),
            'error_rows_count' => count($errorItems),
            'insufficient_stock_count' => $insufficientStockCount,
            'has_sale_identifiers' => (bool)$import['has_sale_identifiers'],
            'previous_same_file' => $previousSameFile,
        ];

        $stmtUpdImport = $this->conn->prepare("
            UPDATE sales_imports
            SET total_rows = ?, total_quantity = ?, recognized_products_count = ?, pending_rows_count = ?
            WHERE id = ?
        ");
        $stmtUpdImport->execute([
            $summary['total_rows'],
            $summary['total_quantity'],
            $summary['recognized_products_count'],
            $pendingRowsCount,
            $importId,
        ]);

        return [
            'import' => $import,
            'summary' => $summary,
            'grouped_matched' => array_values($groupedMatched),
            'pending_items' => $pendingItems,
            'error_items' => $errorItems,
            'all_items' => $evaluatedItems,
        ];
    }

    /**
     * Resolves a single code (+ optional store) against product_code_mappings.
     *
     * @return array{status: string, message: string, product_id: ?string, mapping_id: ?string}
     */
    private function resolveCode(string $externalCode, string $storeCode, string $originalName, array $productsById): array
    {
        // Try store-specific first, then global ('')
        $mappings = $this->findActiveMappings($externalCode, $storeCode);
        if (empty($mappings) && $storeCode !== '') {
            $mappings = $this->findActiveMappings($externalCode, '');
        }

        if (empty($mappings)) {
            return [
                'status' => 'unknown_code',
                'message' => 'Código não cadastrado para esta loja/global.',
                'product_id' => null,
                'mapping_id' => null,
            ];
        }

        // Check if multiple distinct products are linked to the same code
        $distinctProductIds = [];
        foreach ($mappings as $m) {
            if (!empty($m['product_id'])) {
                $distinctProductIds[$m['product_id']] = true;
            }
        }

        if (count($distinctProductIds) > 1) {
            return [
                'status' => 'ambiguous_code',
                'message' => 'Código associado a mais de um produto no sistema. Selecione o produto correto.',
                'product_id' => null,
                'mapping_id' => null,
            ];
        }

        $mapping = $mappings[0];
        if (empty($mapping['product_id']) || !isset($productsById[$mapping['product_id']])) {
            $note = !empty($mapping['notes']) ? ' Obs.: ' . $mapping['notes'] : '';
            $ref = !empty($mapping['reference_name']) ? ' (Ref.: ' . $mapping['reference_name'] . ')' : '';
            return [
                'status' => 'pending_confirmation',
                'message' => 'Código sem produto oficial associado.' . $ref . $note,
                'product_id' => null,
                'mapping_id' => $mapping['id'],
            ];
        }

        if ((int)$mapping['needs_confirmation'] === 1) {
            $note = !empty($mapping['notes']) ? $mapping['notes'] : 'Vínculo marcado para conferência antes da primeira baixa.';
            return [
                'status' => 'pending_confirmation',
                'message' => 'Conferência obrigatória: ' . $note,
                'product_id' => $mapping['product_id'],
                'mapping_id' => $mapping['id'],
            ];
        }

        // Check name divergence against expected_name / reference_name / product name
        $product = $productsById[$mapping['product_id']];
        if ($this->hasNameDivergence($originalName, $mapping, $product['name'])) {
            return [
                'status' => 'name_mismatch',
                'message' => 'Divergência entre o nome na planilha ("' . $originalName . '") e o vínculo cadastrado ("' . ($mapping['reference_name'] ?: $product['name']) . '").',
                'product_id' => $mapping['product_id'],
                'mapping_id' => $mapping['id'],
            ];
        }

        return [
            'status' => 'matched',
            'message' => 'Vínculo confirmado',
            'product_id' => $mapping['product_id'],
            'mapping_id' => $mapping['id'],
        ];
    }

    /**
     * Confirms and executes stock deductions for recognized items of a preview import.
     *
     * @param array<int, string> $selectedProductIds Optional subset of product IDs to process; empty = all valid matched.
     * @return array{status: string, processed_groups: int, processed_quantity: int, skipped_insufficient: int, failed_groups: int, messages: array<int, string>}
     */
    public function confirmImport(
        string $importId,
        array $selectedProductIds = [],
        bool $acknowledgeDuplicate = false,
        string $usuarioId = '1'
    ): array {
        $preview = $this->recalculatePreview($importId);
        $import = $preview['import'];

        if ($import['status'] !== 'preview') {
            throw new Exception('Esta importação já foi finalizada ou cancelada (status: ' . $import['status'] . ').');
        }

        $needsDupAck = (!$import['has_sale_identifiers']) || ($preview['summary']['previous_same_file'] !== null);
        if ($needsDupAck && !$acknowledgeDuplicate) {
            throw new Exception('Confirme a ciência sobre possível repetição de vendas antes de efetivar a baixa no estoque.');
        }

        $groupsToProcess = [];
        $skippedInsufficient = 0;

        foreach ($preview['grouped_matched'] as $group) {
            if (!empty($selectedProductIds) && !in_array($group['product_id'], $selectedProductIds, true)) {
                continue;
            }
            if ($group['status'] === 'insufficient_stock') {
                $skippedInsufficient++;
                continue;
            }
            $groupsToProcess[] = $group;
        }

        if (empty($groupsToProcess)) {
            throw new Exception('Nenhum produto válido disponível para baixa no estoque.');
        }

        $now = date('Y-m-d H:i:s');
        $shortId = substr($importId, 0, 8);
        $movements = [];
        $groupByMovementId = [];

        foreach ($groupsToProcess as $group) {
            $movementId = StockService::generateUuid();
            $codesText = implode(', ', $group['codes']);
            $rowsText = implode(', ', $group['source_rows']);
            $notes = "Importação de vendas #{$shortId} ({$import['filename']}) | Códigos: {$codesText} | Linhas: {$rowsText}";

            $movements[] = [
                'id' => $movementId,
                'product_id' => $group['product_id'],
                'type' => 'saida',
                'movement_reason' => 'venda',
                'quantity' => (int)$group['total_quantity'],
                'notes' => $notes,
                'created_at' => $now,
            ];
            $groupByMovementId[$movementId] = $group;
        }

        $this->conn->beginTransaction();
        try {
            $this->stockService->processBatchMovements($movements, $usuarioId);

            $stmtUpdateItem = $this->conn->prepare("
                UPDATE sales_import_items
                SET status = 'processed', movement_id = ?, status_message = 'Baixa registrada no estoque'
                WHERE id = ?
            ");

            $processedQty = 0;
            foreach ($groupByMovementId as $movementId => $group) {
                $processedQty += (int)$group['total_quantity'];
                foreach ($group['lines'] as $line) {
                    $stmtUpdateItem->execute([$movementId, $line['id']]);
                }
            }

            // Mark insufficient stock lines clearly
            $stmtMarkInsuff = $this->conn->prepare("
                UPDATE sales_import_items
                SET status = 'insufficient_stock', status_message = ?
                WHERE id = ?
            ");
            foreach ($preview['grouped_matched'] as $group) {
                if ($group['status'] === 'insufficient_stock') {
                    foreach ($group['lines'] as $line) {
                        $stmtMarkInsuff->execute([$group['status_message'], $line['id']]);
                    }
                }
            }

            $finalStatus = ($preview['summary']['pending_rows_count'] > 0 || $skippedInsufficient > 0) ? 'partial' : 'completed';
            $resultSummary = [
                'processed_groups' => count($groupsToProcess),
                'processed_quantity' => $processedQty,
                'skipped_insufficient' => $skippedInsufficient,
                'pending_rows_ignored' => $preview['summary']['pending_rows_count'],
                'error_rows_ignored' => $preview['summary']['error_rows_count'],
            ];

            $stmtUpdImport = $this->conn->prepare("
                UPDATE sales_imports
                SET status = ?, duplicate_warning_acknowledged = ?, processed_quantity = ?, failed_count = ?, summary_json = ?, confirmed_at = ?
                WHERE id = ?
            ");
            $stmtUpdImport->execute([
                $finalStatus,
                $acknowledgeDuplicate ? 1 : 0,
                $processedQty,
                $skippedInsufficient + $preview['summary']['error_rows_count'],
                json_encode($resultSummary, JSON_UNESCAPED_UNICODE),
                $now,
                $importId,
            ]);

            $this->conn->commit();

            return [
                'status' => $finalStatus,
                'processed_groups' => count($groupsToProcess),
                'processed_quantity' => $processedQty,
                'skipped_insufficient' => $skippedInsufficient,
                'failed_groups' => 0,
                'messages' => [
                    "Baixa registrada para " . count($groupsToProcess) . " produto(s), totalizando {$processedQty} unidade(s).",
                ],
            ];
        } catch (\Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            throw new Exception('Falha ao efetivar baixas no estoque: ' . $e->getMessage());
        }
    }

    /**
     * Saves or updates a code-to-product mapping without altering past movements.
     */
    public function saveMapping(
        string $externalCode,
        string $productId,
        string $storeCode = '',
        ?string $referenceName = null,
        ?string $expectedName = null,
        ?string $notes = null,
        bool $confirmImmediately = true,
        ?int $userId = null,
        ?string $mappingId = null
    ): string {
        $externalCode = trim($externalCode);
        $storeCode = trim($storeCode);
        if ($externalCode === '') {
            throw new Exception('O código externo não pode estar vazio.');
        }

        $stmtProd = $this->conn->prepare("SELECT id, name FROM products WHERE id = ?");
        $stmtProd->execute([$productId]);
        $product = $stmtProd->fetch(PDO::FETCH_ASSOC);
        if (!$product) {
            throw new Exception('Produto oficial não encontrado.');
        }

        $now = date('Y-m-d H:i:s');
        $needsConf = $confirmImmediately ? 0 : 1;
        $confirmedBy = $confirmImmediately ? $userId : null;
        $confirmedAt = $confirmImmediately ? $now : null;

        if ($mappingId) {
            $stmtUpd = $this->conn->prepare("
                UPDATE product_code_mappings
                SET store_code = ?, external_code = ?, product_id = ?, reference_name = ?, expected_name = ?, notes = ?,
                    needs_confirmation = ?, confirmed_by = ?, confirmed_at = ?, updated_at = ?
                WHERE id = ?
            ");
            $stmtUpd->execute([
                $storeCode,
                $externalCode,
                $productId,
                $referenceName ?? $product['name'],
                $expectedName,
                $notes,
                $needsConf,
                $confirmedBy,
                $confirmedAt,
                $now,
                $mappingId,
            ]);
            return $mappingId;
        }

        // Deactivate conflicting active mappings for same store+code if user explicitly resolves it
        $stmtDeactivate = $this->conn->prepare("
            UPDATE product_code_mappings
            SET is_active = 0, updated_at = ?
            WHERE store_code = ? AND external_code = ? AND is_active = 1
        ");
        $stmtDeactivate->execute([$now, $storeCode, $externalCode]);

        $newId = StockService::generateUuid();
        $stmtIns = $this->conn->prepare("
            INSERT INTO product_code_mappings
            (id, store_code, external_code, product_id, reference_name, expected_name, notes, needs_confirmation, confirmed_by, confirmed_at, is_active, created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
        ");
        $stmtIns->execute([
            $newId,
            $storeCode,
            $externalCode,
            $productId,
            $referenceName ?? $product['name'],
            $expectedName,
            $notes,
            $needsConf,
            $confirmedBy,
            $confirmedAt,
            $userId,
            $now,
            $now,
        ]);

        return $newId;
    }

    /**
     * Marks a pending mapping as confirmed for use in imports.
     */
    public function confirmMapping(string $mappingId, ?int $userId = null): void
    {
        $stmt = $this->conn->prepare("
            UPDATE product_code_mappings
            SET needs_confirmation = 0, confirmed_by = ?, confirmed_at = ?, updated_at = ?
            WHERE id = ? AND product_id IS NOT NULL
        ");
        $now = date('Y-m-d H:i:s');
        $stmt->execute([$userId, $now, $now, $mappingId]);
        if ($stmt->rowCount() === 0) {
            throw new Exception('Não foi possível confirmar: associe um produto oficial antes de confirmar.');
        }
    }

    /**
     * Seeds initial code mappings from produtos_agrupados.csv.
     *
     * @return array{inserted: int, skipped: int, matched_products: int, needs_confirmation: int}
     */
    public function seedFromGroupedCsv(string $csvPath, ?int $userId = null): array
    {
        if (!is_file($csvPath) || !is_readable($csvPath)) {
            throw new Exception('Arquivo produtos_agrupados.csv não encontrado em: ' . $csvPath);
        }

        $handle = fopen($csvPath, 'r');
        if ($handle === false) {
            throw new Exception('Não foi possível abrir o arquivo CSV.');
        }

        $products = $this->conn->query("SELECT id, name FROM products ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $productsNorm = [];
        foreach ($products as $p) {
            $productsNorm[] = [
                'id' => $p['id'],
                'name' => $p['name'],
                'norm' => $this->normalizeText($p['name']),
                'tokens' => $this->tokenize($p['name']),
            ];
        }

        $header = fgetcsv($handle, 0, ';');
        if ($header === false) {
            fclose($handle);
            throw new Exception('CSV vazio.');
        }

        $inserted = 0;
        $skipped = 0;
        $matchedProducts = 0;
        $needsConfCount = 0;
        $now = date('Y-m-d H:i:s');

        $stmtExists = $this->conn->prepare("
            SELECT id FROM product_code_mappings
            WHERE store_code = '' AND external_code = ? AND is_active = 1
            LIMIT 1
        ");
        $stmtInsert = $this->conn->prepare("
            INSERT INTO product_code_mappings
            (id, store_code, external_code, product_id, reference_name, expected_name, notes, needs_confirmation, confirmed_by, confirmed_at, is_active, created_by, created_at, updated_at)
            VALUES (?, '', ?, ?, ?, ?, ?, ?, NULL, NULL, 1, ?, ?, ?)
        ");

        while (($row = fgetcsv($handle, 0, ';')) !== false) {
            if (count($row) < 4) {
                continue;
            }
            $standardizedName = trim((string)$row[0]);
            $codesRaw = (string)$row[1];
            $note = trim((string)$row[3]);
            $originalNames = isset($row[4]) ? trim((string)$row[4]) : $standardizedName;

            $codes = array_filter(array_map('trim', explode('|', $codesRaw)), static fn($c) => $c !== '');
            $bestMatch = $this->findBestProductMatch($standardizedName, $productsNorm);
            $matchedProductId = $bestMatch['product_id'];

            // Requirement 8: items marked to check weight, brand, dosage, presentation or similarity require confirmation
            $noteRequiresConfirmation = $this->noteRequiresConfirmation($note);
            $needsConfirmation = ($noteRequiresConfirmation || $matchedProductId === null) ? 1 : 0;

            foreach ($codes as $code) {
                $stmtExists->execute([$code]);
                if ($stmtExists->fetchColumn()) {
                    $skipped++;
                    continue;
                }

                $stmtInsert->execute([
                    StockService::generateUuid(),
                    $code,
                    $matchedProductId,
                    $standardizedName,
                    $originalNames,
                    $note,
                    $needsConfirmation,
                    $userId,
                    $now,
                    $now,
                ]);
                $inserted++;
                if ($matchedProductId !== null) {
                    $matchedProducts++;
                }
                if ($needsConfirmation === 1) {
                    $needsConfCount++;
                }
            }
        }

        fclose($handle);

        return [
            'inserted' => $inserted,
            'skipped' => $skipped,
            'matched_products' => $matchedProducts,
            'needs_confirmation' => $needsConfCount,
        ];
    }

    public function noteRequiresConfirmation(string $note): bool
    {
        $norm = $this->normalizeText($note);
        if ($norm === '' || $norm === 'sem divergencia evidente' || $norm === 'produto sem agrupamento') {
            return false;
        }
        foreach (self::CONFIRMATION_NOTE_KEYWORDS as $kw) {
            if (strpos($norm, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listMappings(?string $search = null, ?string $filter = null): array
    {
        $sql = "
            SELECT m.*, p.name AS product_name, p.stock AS product_stock, mf.name AS manufacturer_name
            FROM product_code_mappings m
            LEFT JOIN products p ON m.product_id = p.id
            LEFT JOIN manufacturers mf ON p.manufacturer_id = mf.id
            WHERE m.is_active = 1
        ";
        $params = [];

        if ($search !== null && trim($search) !== '') {
            $like = '%' . trim($search) . '%';
            $sql .= " AND (m.external_code LIKE ? OR m.reference_name LIKE ? OR p.name LIKE ? OR m.store_code LIKE ?)";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ($filter === 'pending') {
            $sql .= " AND (m.needs_confirmation = 1 OR m.product_id IS NULL)";
        } elseif ($filter === 'confirmed') {
            $sql .= " AND m.needs_confirmation = 0 AND m.product_id IS NOT NULL";
        } elseif ($filter === 'unlinked') {
            $sql .= " AND m.product_id IS NULL";
        }

        $sql .= " ORDER BY m.needs_confirmation DESC, m.reference_name ASC, m.external_code ASC";

        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listImports(int $limit = 50): array
    {
        $stmt = $this->conn->prepare("
            SELECT si.*, u.nome AS user_name
            FROM sales_imports si
            LEFT JOIN usuarios u ON CAST(u.id AS CHAR) = si.created_by
            ORDER BY si.created_at DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getImportDetails(string $importId): array
    {
        $stmt = $this->conn->prepare("
            SELECT si.*, u.nome AS user_name
            FROM sales_imports si
            LEFT JOIN usuarios u ON CAST(u.id AS CHAR) = si.created_by
            WHERE si.id = ?
        ");
        $stmt->execute([$importId]);
        $import = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$import) {
            throw new Exception('Importação não encontrada.');
        }

        $stmtItems = $this->conn->prepare("
            SELECT sii.*, p.name AS product_name, im.created_at AS movement_date, im.quantity AS movement_quantity
            FROM sales_import_items sii
            LEFT JOIN products p ON sii.product_id = p.id
            LEFT JOIN inventory_movements im ON sii.movement_id = im.id
            WHERE sii.import_id = ?
            ORDER BY sii.`row_number` ASC
        ");
        $stmtItems->execute([$importId]);

        return [
            'import' => $import,
            'items' => $stmtItems->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    private function findActiveMappings(string $externalCode, string $storeCode): array
    {
        $stmt = $this->conn->prepare("
            SELECT * FROM product_code_mappings
            WHERE store_code = ? AND external_code = ? AND is_active = 1
        ");
        $stmt->execute([$storeCode, $externalCode]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getProductsMap(): array
    {
        $stmt = $this->conn->query("
            SELECT p.id, p.name, p.stock, mf.name AS manufacturer_name
            FROM products p
            LEFT JOIN manufacturers mf ON p.manufacturer_id = mf.id
        ");
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[$row['id']] = $row;
        }
        return $map;
    }

    private function extractCodeAsString($cell): string
    {
        $raw = $cell->getValue();
        $formatted = trim((string)$cell->getFormattedValue());
        if (is_string($raw)) {
            return trim($raw);
        }
        if ($formatted !== '') {
            return $formatted;
        }
        return trim((string)$raw);
    }

    /**
     * @return array{value: ?float, valid: bool, error: ?string}
     */
    private function parseQuantity(string $rawFormatted, $rawValue): array
    {
        $str = trim($rawFormatted !== '' ? $rawFormatted : (string)$rawValue);
        if ($str === '') {
            return ['value' => null, 'valid' => false, 'error' => 'Quantidade ausente'];
        }

        // Support Brazilian format like 1.234,00 or 9,00 as well as 9.00
        if (preg_match('/^\d{1,3}(\.\d{3})*,\d+$/', $str)) {
            $str = str_replace(['.', ','], ['', '.'], $str);
        } elseif (strpos($str, ',') !== false && strpos($str, '.') === false) {
            $str = str_replace(',', '.', $str);
        }

        if (!is_numeric($str)) {
            return ['value' => null, 'valid' => false, 'error' => 'Valor não numérico'];
        }

        $num = (float)$str;
        if ($num <= 0 || abs($num - round($num)) > 0.0001) {
            return ['value' => $num, 'valid' => false, 'error' => 'Quantidade deve ser inteiro positivo'];
        }

        return ['value' => (float)round($num), 'valid' => true, 'error' => null];
    }

    private function detectCsvDelimiter(string $filePath): string
    {
        $handle = fopen($filePath, 'r');
        $firstLine = $handle ? (string)fgets($handle) : '';
        if ($handle) {
            fclose($handle);
        }
        return substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',';
    }

    private function hasNameDivergence(string $receivedName, array $mapping, string $officialProductName): bool
    {
        $normReceived = $this->normalizeText($receivedName);
        if ($normReceived === '') {
            return false;
        }

        $candidates = [$officialProductName];
        if (!empty($mapping['reference_name'])) {
            $candidates[] = $mapping['reference_name'];
        }
        if (!empty($mapping['expected_name'])) {
            foreach (explode('|', $mapping['expected_name']) as $part) {
                $candidates[] = trim($part);
            }
        }

        $receivedTokens = $this->tokenize($receivedName);
        foreach ($candidates as $cand) {
            $normCand = $this->normalizeText($cand);
            if ($normCand === '') {
                continue;
            }
            if ($normCand === $normReceived || strpos($normCand, $normReceived) !== false || strpos($normReceived, $normCand) !== false) {
                return false;
            }
            $candTokens = $this->tokenize($cand);
            $overlap = count(array_intersect($receivedTokens, $candTokens));
            $minCount = max(1, min(count($receivedTokens), count($candTokens)));
            if (($overlap / $minCount) >= 0.4) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{product_id: ?string, score: float}
     */
    private function findBestProductMatch(string $standardizedName, array $productsNorm): array
    {
        $normTarget = $this->normalizeText($standardizedName);
        $targetTokens = $this->tokenize($standardizedName);
        $bestId = null;
        $bestScore = 0.0;

        foreach ($productsNorm as $p) {
            if ($p['norm'] === $normTarget) {
                return ['product_id' => $p['id'], 'score' => 1.0];
            }
            $intersection = count(array_intersect($targetTokens, $p['tokens']));
            $union = count(array_unique(array_merge($targetTokens, $p['tokens'])));
            $jaccard = $union > 0 ? ($intersection / $union) : 0.0;
            similar_text($normTarget, $p['norm'], $pct);
            $score = ($jaccard * 0.7) + (($pct / 100.0) * 0.3);

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestId = $p['id'];
            }
        }

        // Only suggest match if reasonably confident
        if ($bestScore < 0.45) {
            return ['product_id' => null, 'score' => $bestScore];
        }

        return ['product_id' => $bestId, 'score' => $bestScore];
    }

    private function normalizeText(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $map = [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n', '®' => '', 'µ' => 'u',
        ];
        $text = strtr($text, $map);
        $text = preg_replace('/[^a-z0-9\s]/', ' ', $text);
        return trim((string)preg_replace('/\s+/', ' ', (string)$text));
    }

    /**
     * @return array<int, string>
     */
    private function tokenize(string $text): array
    {
        $norm = $this->normalizeText($text);
        if ($norm === '') {
            return [];
        }
        $parts = explode(' ', $norm);
        return array_values(array_unique(array_filter($parts, static fn($t) => strlen($t) >= 2)));
    }
}
