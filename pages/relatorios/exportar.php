<?php
// Limpar qualquer buffer de saída anterior
while (ob_get_level()) {
    ob_end_clean();
}

require_once __DIR__ . '/../../includes/funcoes.php';
require_once __DIR__ . '/../../config/database.php';

verificarLogin();

// Parâmetros de filtro
$dataInicio = $_GET['data_inicio'] ?? date('Y-m-d', strtotime('-30 days'));
$dataFim = $_GET['data_fim'] ?? date('Y-m-d');
$product_id = isset($_GET['product_id']) && !empty($_GET['product_id']) ? (int)$_GET['product_id'] : null;
$type = isset($_GET['type']) && in_array($_GET['type'], ['entrada', 'saida']) ? $_GET['type'] : null;
$manufacturer_id = isset($_GET['manufacturer_id']) && !empty($_GET['manufacturer_id']) ? (int)$_GET['manufacturer_id'] : null;

try {
    $sql = "SELECT m.id, m.product_id, m.type, m.quantity, m.created_at, m.notes, 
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

} catch (PDOException $e) {
    die('Erro ao buscar dados para exportação: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
}

// Totais gerais
$totalGeralRegistros = count($movements);
$totalGeralEntradas = 0;
$totalGeralSaidas = 0;

$movementsByManufacturer = [];

foreach ($movements as $mov) {
    $qtd = (int)$mov['quantity'];
    if ($mov['type'] === 'entrada') {
        $totalGeralEntradas += $qtd;
    } else {
        $totalGeralSaidas += $qtd;
    }

    $mfName = trim($mov['manufacturer_name'] ?? '');
    if ($mfName === '') {
        $mfName = 'Sem Fabricante';
    }
    $movementsByManufacturer[$mfName][] = $mov;
}

$saldoGeral = $totalGeralEntradas - $totalGeralSaidas;

// Ordenar fabricantes em ordem alfabética, mantendo "Sem Fabricante" no final
uksort($movementsByManufacturer, function($a, $b) {
    if ($a === 'Sem Fabricante') return 1;
    if ($b === 'Sem Fabricante') return -1;
    return strcoll(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8'));
});

// Funções utilitárias para XML Spreadsheet 2003
function xmlEscape($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_XML1, 'UTF-8');
}

$usedSheetNames = ['resumo geral' => true];

function sanitizeSheetName(string $name, array &$usedNames): string {
    // Caracteres proibidos no Excel em nomes de abas: \ / ? * : [ ]
    $cleaned = preg_replace('/[\\\\\\/\?\*\:\[\]]/', ' ', $name);
    $cleaned = preg_replace('/\s+/', ' ', $cleaned);
    $cleaned = trim($cleaned, " '");
    if ($cleaned === '') {
        $cleaned = 'Fabricante';
    }
    
    $baseName = mb_substr($cleaned, 0, 31, 'UTF-8');
    $finalName = $baseName;
    $counter = 2;
    
    while (isset($usedNames[mb_strtolower($finalName, 'UTF-8')])) {
        $suffix = " ({$counter})";
        $maxBaseLen = 31 - mb_strlen($suffix, 'UTF-8');
        $finalName = mb_substr($baseName, 0, $maxBaseLen, 'UTF-8') . $suffix;
        $counter++;
    }
    
    $usedNames[mb_strtolower($finalName, 'UTF-8')] = true;
    return $finalName;
}

$dataInicioFmt = date('d/m/Y', strtotime($dataInicio));
$dataFimFmt = date('d/m/Y', strtotime($dataFim));
$dataGeracaoFmt = date('d/m/Y H:i:s');
$filename = 'relatorio_movimentacoes_' . date('Y-m-d_His') . '.xls';

// Cabeçalhos HTTP com codificação UTF-8 explícita
header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');
header('Cache-Control: must-revalidate, post-check=0, pre-check=0');

// Início do documento XML Spreadsheet 2003
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<?mso-application progid="Excel.Sheet"?>' . "\n";
?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
 xmlns:o="urn:schemas-microsoft-com:office:office"
 xmlns:x="urn:schemas-microsoft-com:office:excel"
 xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"
 xmlns:html="http://www.w3.org/TR/REC-html40">
 <DocumentProperties xmlns="urn:schemas-microsoft-com:office:office">
  <Title>Relatório de Movimentações de Estoque</Title>
  <Author>Sistema de Estoque</Author>
  <Created><?= gmdate('Y-m-d\TH:i:s\Z') ?></Created>
 </DocumentProperties>
 <Styles>
  <Style ss:ID="Default" ss:Name="Normal">
   <Alignment ss:Vertical="Center"/>
   <Borders/>
   <Font ss:FontName="Calibri" x:Family="Swiss" ss:Size="10" ss:Color="#1E293B"/>
   <Interior/>
   <NumberFormat/>
   <Protection/>
  </Style>
  <Style ss:ID="Title">
   <Alignment ss:Horizontal="Left" ss:Vertical="Center"/>
   <Font ss:FontName="Calibri" ss:Size="14" ss:Color="#1E3A8A" ss:Bold="1"/>
  </Style>
  <Style ss:ID="Subtitle">
   <Alignment ss:Horizontal="Left" ss:Vertical="Center"/>
   <Font ss:FontName="Calibri" ss:Size="9" ss:Color="#64748B" ss:Italic="1"/>
  </Style>
  <Style ss:ID="SectionHeader">
   <Alignment ss:Horizontal="Left" ss:Vertical="Center"/>
   <Font ss:FontName="Calibri" ss:Size="11" ss:Color="#0F172A" ss:Bold="1"/>
  </Style>
  <Style ss:ID="CardTitle">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="9" ss:Color="#475569" ss:Bold="1"/>
   <Interior ss:Color="#F8FAFC" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="CardValTotal">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="13" ss:Color="#0F172A" ss:Bold="1"/>
   <NumberFormat ss:Format="#,##0"/>
  </Style>
  <Style ss:ID="CardValEntrada">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="13" ss:Color="#15803D" ss:Bold="1"/>
   <NumberFormat ss:Format="#,##0"/>
  </Style>
  <Style ss:ID="CardValSaida">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="13" ss:Color="#B91C1C" ss:Bold="1"/>
   <NumberFormat ss:Format="#,##0"/>
  </Style>
  <Style ss:ID="CardValSaldo">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="13" ss:Color="#1D4ED8" ss:Bold="1"/>
   <NumberFormat ss:Format="#,##0"/>
  </Style>
  <Style ss:ID="TableHeader">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#FFFFFF" ss:Bold="1"/>
   <Interior ss:Color="#1E3A8A" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="CellText">
   <Alignment ss:Horizontal="Left" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#1E293B"/>
  </Style>
  <Style ss:ID="CellCenter">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#1E293B"/>
  </Style>
  <Style ss:ID="CellNumber">
   <Alignment ss:Horizontal="Right" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#1E293B"/>
   <NumberFormat ss:Format="#,##0"/>
  </Style>
  <Style ss:ID="CellEntrada">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#15803D" ss:Bold="1"/>
   <Interior ss:Color="#DCFCE7" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="CellSaida">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#B91C1C" ss:Bold="1"/>
   <Interior ss:Color="#FEE2E2" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="TotalLabel">
   <Alignment ss:Horizontal="Right" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>
    <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#0F172A" ss:Bold="1"/>
   <Interior ss:Color="#F1F5F9" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="TotalNumber">
   <Alignment ss:Horizontal="Right" ss:Vertical="Center"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>
    <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>
    <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>
    <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>
   </Borders>
   <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#0F172A" ss:Bold="1"/>
   <Interior ss:Color="#F1F5F9" ss:Pattern="Solid"/>
   <NumberFormat ss:Format="#,##0"/>
  </Style>
  <Style ss:ID="EmptyNotice">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Font ss:FontName="Calibri" ss:Size="11" ss:Color="#64748B" ss:Italic="1"/>
  </Style>
 </Styles>

 <!-- ABA 1: RESUMO GERAL -->
 <Worksheet ss:Name="Resumo Geral">
  <Table ss:DefaultRowHeight="20">
   <Column ss:Width="110"/>
   <Column ss:Width="230"/>
   <Column ss:Width="170"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="260"/>

   <!-- Título -->
   <Row ss:Height="26">
    <Cell ss:MergeAcross="5" ss:StyleID="Title">
     <Data ss:Type="String">RELATÓRIO GERAL DE MOVIMENTAÇÕES DE ESTOQUE</Data>
    </Cell>
   </Row>
   <Row ss:Height="18">
    <Cell ss:MergeAcross="5" ss:StyleID="Subtitle">
     <Data ss:Type="String">Período: <?= xmlEscape($dataInicioFmt) ?> a <?= xmlEscape($dataFimFmt) ?> | Gerado em: <?= xmlEscape($dataGeracaoFmt) ?></Data>
    </Cell>
   </Row>
   <Row ss:Height="8"/>

   <!-- Painel de Métricas / Cards de Totais -->
   <Row ss:Height="18">
    <Cell ss:StyleID="CardTitle"><Data ss:Type="String">TOTAL DE REGISTROS</Data></Cell>
    <Cell ss:StyleID="CardTitle"><Data ss:Type="String">TOTAL DE ENTRADAS</Data></Cell>
    <Cell ss:StyleID="CardTitle"><Data ss:Type="String">TOTAL DE SAÍDAS</Data></Cell>
    <Cell ss:StyleID="CardTitle"><Data ss:Type="String">SALDO LÍQUIDO</Data></Cell>
   </Row>
   <Row ss:Height="24">
    <Cell ss:StyleID="CardValTotal"><Data ss:Type="Number"><?= (int)$totalGeralRegistros ?></Data></Cell>
    <Cell ss:StyleID="CardValEntrada"><Data ss:Type="Number"><?= (int)$totalGeralEntradas ?></Data></Cell>
    <Cell ss:StyleID="CardValSaida"><Data ss:Type="Number"><?= (int)$totalGeralSaidas ?></Data></Cell>
    <Cell ss:StyleID="CardValSaldo"><Data ss:Type="Number"><?= (int)$saldoGeral ?></Data></Cell>
   </Row>
   <Row ss:Height="12"/>

   <!-- Cabeçalho da Lista Completa de Movimentações -->
   <Row ss:Height="20">
    <Cell ss:MergeAcross="5" ss:StyleID="SectionHeader">
     <Data ss:Type="String">TODAS AS MOVIMENTAÇÕES</Data>
    </Cell>
   </Row>
   <Row ss:Height="22">
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Data / Hora</Data></Cell>
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Produto</Data></Cell>
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Fabricante</Data></Cell>
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Tipo</Data></Cell>
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Quantidade</Data></Cell>
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Observações</Data></Cell>
   </Row>

   <?php if (count($movements) > 0): ?>
    <?php foreach ($movements as $mov): 
        $tipoStyle = ($mov['type'] === 'entrada') ? 'CellEntrada' : 'CellSaida';
        $tipoNome = ($mov['type'] === 'entrada') ? 'Entrada' : 'Saída';
        $dataMovFmt = date('d/m/Y H:i', strtotime($mov['created_at']));
        $fabNome = !empty($mov['manufacturer_name']) ? $mov['manufacturer_name'] : 'Sem Fabricante';
    ?>
    <Row ss:Height="20">
     <Cell ss:StyleID="CellCenter"><Data ss:Type="String"><?= xmlEscape($dataMovFmt) ?></Data></Cell>
     <Cell ss:StyleID="CellText"><Data ss:Type="String"><?= xmlEscape($mov['product_name']) ?></Data></Cell>
     <Cell ss:StyleID="CellText"><Data ss:Type="String"><?= xmlEscape($fabNome) ?></Data></Cell>
     <Cell ss:StyleID="<?= $tipoStyle ?>"><Data ss:Type="String"><?= xmlEscape($tipoNome) ?></Data></Cell>
     <Cell ss:StyleID="CellNumber"><Data ss:Type="Number"><?= (int)$mov['quantity'] ?></Data></Cell>
     <Cell ss:StyleID="CellText"><Data ss:Type="String"><?= xmlEscape($mov['notes'] ?? '-') ?></Data></Cell>
    </Row>
    <?php endforeach; ?>

    <!-- Linha de Totais da Tabela Geral -->
    <Row ss:Height="22">
     <Cell ss:MergeAcross="3" ss:StyleID="TotalLabel"><Data ss:Type="String">Total Geral Movimentado:</Data></Cell>
     <Cell ss:StyleID="TotalNumber"><Data ss:Type="Number"><?= (int)($totalGeralEntradas + $totalGeralSaidas) ?></Data></Cell>
     <Cell ss:StyleID="TotalLabel"><Data ss:Type="String"></Data></Cell>
    </Row>

   <?php else: ?>
    <Row ss:Height="30">
     <Cell ss:MergeAcross="5" ss:StyleID="EmptyNotice">
      <Data ss:Type="String">Nenhuma movimentação encontrada para o período e filtros selecionados.</Data>
     </Cell>
    </Row>
   <?php endif; ?>
  </Table>
 </Worksheet>

 <!-- ABAS INDIVIDUAIS POR FABRICANTE -->
 <?php foreach ($movementsByManufacturer as $fabNome => $fabMovements): 
     $sheetTitle = sanitizeSheetName($fabNome, $usedSheetNames);
     $fabRegistros = count($fabMovements);
     $fabEntradas = 0;
     $fabSaidas = 0;

     foreach ($fabMovements as $fMov) {
         if ($fMov['type'] === 'entrada') {
             $fabEntradas += (int)$fMov['quantity'];
         } else {
             $fabSaidas += (int)$fMov['quantity'];
         }
     }
     $fabSaldo = $fabEntradas - $fabSaidas;
 ?>
 <Worksheet ss:Name="<?= xmlEscape($sheetTitle) ?>">
  <Table ss:DefaultRowHeight="20">
   <Column ss:Width="110"/>
   <Column ss:Width="260"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="280"/>

   <!-- Cabeçalho do Fabricante -->
   <Row ss:Height="26">
    <Cell ss:MergeAcross="4" ss:StyleID="Title">
     <Data ss:Type="String">FABRICANTE: <?= xmlEscape(mb_strtoupper($fabNome, 'UTF-8')) ?></Data>
    </Cell>
   </Row>
   <Row ss:Height="18">
    <Cell ss:MergeAcross="4" ss:StyleID="Subtitle">
     <Data ss:Type="String">Período: <?= xmlEscape($dataInicioFmt) ?> a <?= xmlEscape($dataFimFmt) ?> | Registros deste fabricante: <?= $fabRegistros ?></Data>
    </Cell>
   </Row>
   <Row ss:Height="8"/>

   <!-- Métricas do Fabricante -->
   <Row ss:Height="18">
    <Cell ss:StyleID="CardTitle"><Data ss:Type="String">REGISTROS</Data></Cell>
    <Cell ss:StyleID="CardTitle"><Data ss:Type="String">TOTAL DE ENTRADAS</Data></Cell>
    <Cell ss:StyleID="CardTitle"><Data ss:Type="String">TOTAL DE SAÍDAS</Data></Cell>
    <Cell ss:StyleID="CardTitle"><Data ss:Type="String">SALDO LÍQUIDO</Data></Cell>
   </Row>
   <Row ss:Height="24">
    <Cell ss:StyleID="CardValTotal"><Data ss:Type="Number"><?= (int)$fabRegistros ?></Data></Cell>
    <Cell ss:StyleID="CardValEntrada"><Data ss:Type="Number"><?= (int)$fabEntradas ?></Data></Cell>
    <Cell ss:StyleID="CardValSaida"><Data ss:Type="Number"><?= (int)$fabSaidas ?></Data></Cell>
    <Cell ss:StyleID="CardValSaldo"><Data ss:Type="Number"><?= (int)$fabSaldo ?></Data></Cell>
   </Row>
   <Row ss:Height="12"/>

   <!-- Tabela de Itens do Fabricante -->
   <Row ss:Height="20">
    <Cell ss:MergeAcross="4" ss:StyleID="SectionHeader">
     <Data ss:Type="String">MOVIMENTAÇÕES DO FABRICANTE</Data>
    </Cell>
   </Row>
   <Row ss:Height="22">
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Data / Hora</Data></Cell>
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Produto</Data></Cell>
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Tipo</Data></Cell>
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Quantidade</Data></Cell>
    <Cell ss:StyleID="TableHeader"><Data ss:Type="String">Observações</Data></Cell>
   </Row>

   <?php foreach ($fabMovements as $mov): 
       $tipoStyle = ($mov['type'] === 'entrada') ? 'CellEntrada' : 'CellSaida';
       $tipoNome = ($mov['type'] === 'entrada') ? 'Entrada' : 'Saída';
       $dataMovFmt = date('d/m/Y H:i', strtotime($mov['created_at']));
   ?>
   <Row ss:Height="20">
    <Cell ss:StyleID="CellCenter"><Data ss:Type="String"><?= xmlEscape($dataMovFmt) ?></Data></Cell>
    <Cell ss:StyleID="CellText"><Data ss:Type="String"><?= xmlEscape($mov['product_name']) ?></Data></Cell>
    <Cell ss:StyleID="<?= $tipoStyle ?>"><Data ss:Type="String"><?= xmlEscape($tipoNome) ?></Data></Cell>
    <Cell ss:StyleID="CellNumber"><Data ss:Type="Number"><?= (int)$mov['quantity'] ?></Data></Cell>
    <Cell ss:StyleID="CellText"><Data ss:Type="String"><?= xmlEscape($mov['notes'] ?? '-') ?></Data></Cell>
   </Row>
   <?php endforeach; ?>

   <!-- Linha de Totais do Fabricante -->
   <Row ss:Height="22">
    <Cell ss:MergeAcross="2" ss:StyleID="TotalLabel"><Data ss:Type="String">Total Deste Fabricante:</Data></Cell>
    <Cell ss:StyleID="TotalNumber"><Data ss:Type="Number"><?= (int)($fabEntradas + $fabSaidas) ?></Data></Cell>
    <Cell ss:StyleID="TotalLabel"><Data ss:Type="String"></Data></Cell>
   </Row>
  </Table>
 </Worksheet>
 <?php endforeach; ?>

</Workbook>
<?php exit; ?>
