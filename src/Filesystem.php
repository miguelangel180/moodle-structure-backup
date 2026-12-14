<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;

final class Filesystem
{
    public static function ensureDirectory(string $path, int $mode): void
    {
        if (!is_dir($path) && !mkdir($path, $mode, true) && !is_dir($path)) {
            throw new RuntimeException("No se pudo crear el directorio: {$path}");
        }
        if (!is_writable($path)) {
            throw new RuntimeException("El directorio no tiene permisos de escritura: {$path}");
        }
        chmod($path, $mode);
    }

    public static function assertFreeSpace(string $path, int $minimumFreeBytes): void
    {
        if ($minimumFreeBytes <= 0) {
            return;
        }

        $free = disk_free_space($path);
        if ($free === false) {
            throw new RuntimeException("No se pudo consultar el espacio libre en: {$path}");
        }
        if ($free < $minimumFreeBytes) {
            throw new RuntimeException(sprintf(
                'Espacio insuficiente en %s: libres %.2f GiB; mínimo configurado %.2f GiB.',
                $path,
                $free / 1073741824,
                $minimumFreeBytes / 1073741824
            ));
        }
    }

    /** @param array<string, bool> $reservedPaths */
    public static function uniqueFilePath(string $directory, string $filename, array $reservedPaths = []): string
    {
        $candidate = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!file_exists($candidate) && !isset($reservedPaths[$candidate])) {
            return $candidate;
        }

        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $counter = 2;
        do {
            $candidate = $directory . DIRECTORY_SEPARATOR . $base . '_(' . $counter . ')' .
                ($extension !== '' ? '.' . $extension : '');
            $counter++;
        } while (file_exists($candidate) || isset($reservedPaths[$candidate]));

        return $candidate;
    }
}
