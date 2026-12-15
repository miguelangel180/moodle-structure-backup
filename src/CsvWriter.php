<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;

/** UTF-8 CSV with BOM, safe to open in Excel (no cell runs as a formula). */
final class CsvWriter
{
    /**
     * @param list<string> $header
     * @param iterable<list<string>> $rows
     */
    public static function write(string $path, array $header, iterable $rows, string $delimiter, int $fileMode): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException("No se puede crear el archivo: {$path}");
        }
        try {
            fwrite($handle, "\xEF\xBB\xBF");
            self::putRow($handle, $header, $delimiter);
            foreach ($rows as $row) {
                self::putRow($handle, $row, $delimiter);
            }
        } finally {
            fclose($handle);
        }
        @chmod($path, $fileMode);
    }

    /**
     * @param resource $handle
     * @param list<string> $values
     */
    private static function putRow($handle, array $values, string $delimiter): void
    {
        $values = array_map(static function (string $value): string {
            $value = str_replace(["\r\n", "\r", "\n"], ' ', $value);
            // Keep spreadsheet programs from running a cell as a formula.
            if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true) && !is_numeric($value)) {
                $value = "'" . $value;
            }
            return $value;
        }, $values);
        if (fputcsv($handle, $values, $delimiter, '"', '') === false) {
            throw new RuntimeException('No se pudo escribir una fila del CSV.');
        }
    }
}
