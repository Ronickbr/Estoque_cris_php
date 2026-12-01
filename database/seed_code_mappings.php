<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../vendor/autoload.php';

use Estoque\Services\SalesImportService;

$csvPath = __DIR__ . '/../outputs/produtos/produtos_agrupados.csv';

try {
    $service = new SalesImportService($conn);
    $result = $service->seedFromGroupedCsv($csvPath, 1);

    echo "=== CARGA INICIAL DE VÍNCULOS CONCLUÍDA ===\n";
    echo "Códigos inseridos: {$result['inserted']}\n";
    echo "Códigos já existentes (ignorados): {$result['skipped']}\n";
    echo "Com produto sugerido por nome: {$result['matched_products']}\n";
    echo "Marcados para conferência obrigatória: {$result['needs_confirmation']}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Erro na carga inicial: " . $e->getMessage() . "\n");
    exit(1);
}
