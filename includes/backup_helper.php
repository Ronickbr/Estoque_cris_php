<?php

/**
 * Generates a full SQL dump of all database tables into the specified file path.
 *
 * @throws RuntimeException When the backup file cannot be opened for writing.
 */
function gerarBackupSql(PDO $conn, string $caminhoArquivo): void
{
    $diretorio = dirname($caminhoArquivo);
    if (!is_dir($diretorio) && !mkdir($diretorio, 0775, true)) {
        throw new RuntimeException('Não foi possível criar o diretório de backups.');
    }

    $handle = @fopen($caminhoArquivo, 'w');
    if ($handle === false) {
        throw new RuntimeException('Não foi possível criar o arquivo de backup.');
    }

    try {
        fwrite($handle, '-- Backup gerado em ' . date('Y-m-d H:i:s') . "\n");
        fwrite($handle, "-- Sistema de Gerenciamento de Estoque\n\n");
        fwrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        $tabelas = $conn->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

        foreach ($tabelas as $tabela) {
            $tabelaSegura = str_replace('`', '``', $tabela);
            $stmt = $conn->query("SHOW CREATE TABLE `{$tabelaSegura}`");
            $createRow = $stmt->fetch(PDO::FETCH_ASSOC);

            fwrite($handle, "DROP TABLE IF EXISTS `{$tabelaSegura}`;\n");
            fwrite($handle, $createRow['Create Table'] . ";\n\n");

            $rows = $conn->query("SELECT * FROM `{$tabelaSegura}`")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                foreach ($rows as $row) {
                    $colunas = array_map(
                        static fn(string $col): string => '`' . str_replace('`', '``', $col) . '`',
                        array_keys($row)
                    );
                    $valores = array_map(
                        static fn($valor): string => $valor === null ? 'NULL' : $conn->quote((string) $valor),
                        $row
                    );

                    fwrite(
                        $handle,
                        "INSERT INTO `{$tabelaSegura}` (" . implode(', ', $colunas) . ') VALUES (' . implode(', ', $valores) . ");\n"
                    );
                }
                fwrite($handle, "\n");
            }
        }

        fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
    } finally {
        fclose($handle);
    }
}
