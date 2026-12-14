<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use InvalidArgumentException;
use RuntimeException;

final class Config
{
    public string $moodleRoot;
    public string $backupRoot;
    public bool $includeHiddenCourses;
    public bool $includeHiddenCategories;
    public bool $stopOnError;
    public bool $requireEmptyGroups;
    public bool $requireQuestionBank;
    public bool $verboseErrors;
    public string $timezone;
    public string $logSubdirectory;
    public int $directoryMode;
    public int $fileMode;
    public int $minimumFreeBytes;
    public int $maximumNameLength;

    private function __construct()
    {
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException(
                "No se puede leer el archivo de configuración: {$path}. " .
                'Copia .env_respaldos.example como .env_respaldos y ajusta sus rutas.'
            );
        }

        $values = parse_ini_file($path, false, INI_SCANNER_RAW);
        if ($values === false) {
            throw new RuntimeException("El archivo de configuración no es válido: {$path}");
        }

        $config = new self();
        $config->moodleRoot = self::requiredAbsolutePath($values, 'MOODLE_ROOT');
        $config->backupRoot = self::requiredAbsolutePath($values, 'BACKUP_ROOT');
        $config->includeHiddenCourses = self::boolean($values, 'INCLUDE_HIDDEN_COURSES', true);
        $config->includeHiddenCategories = self::boolean($values, 'INCLUDE_HIDDEN_CATEGORIES', true);
        $config->stopOnError = self::boolean($values, 'STOP_ON_ERROR', false);
        $config->requireEmptyGroups = self::boolean($values, 'REQUIRE_EMPTY_GROUPS', true);
        $config->requireQuestionBank = self::boolean($values, 'REQUIRE_QUESTION_BANK', true);
        $config->verboseErrors = self::boolean($values, 'VERBOSE_ERRORS', false);
        $config->timezone = trim((string) ($values['BACKUP_TIMEZONE'] ?? 'UTC'));
        $config->logSubdirectory = trim((string) ($values['LOG_SUBDIRECTORY'] ?? '_logs'));
        $config->directoryMode = self::octalMode($values, 'DIRECTORY_MODE', '0750');
        $config->fileMode = self::octalMode($values, 'FILE_MODE', '0640');
        $config->minimumFreeBytes = self::nonNegativeInt($values, 'MINIMUM_FREE_SPACE_MB', 0) * 1024 * 1024;
        $config->maximumNameLength = self::boundedInt($values, 'MAXIMUM_NAME_LENGTH', 180, 40, 220);

        if (!in_array($config->timezone, timezone_identifiers_list(), true)) {
            throw new InvalidArgumentException("BACKUP_TIMEZONE no es válida: {$config->timezone}");
        }
        if (!preg_match('/^[A-Za-z0-9_()\-]+$/', $config->logSubdirectory)) {
            throw new InvalidArgumentException(
                'LOG_SUBDIRECTORY solo puede contener letras, números, guiones, guion bajo y paréntesis.'
            );
        }
        if (!is_dir($config->moodleRoot) || !is_file($config->moodleRoot . '/config.php')) {
            throw new InvalidArgumentException(
                "MOODLE_ROOT no contiene una instalación de Moodle válida: {$config->moodleRoot}"
            );
        }

        $realMoodleRoot = realpath($config->moodleRoot);
        if ($realMoodleRoot === false) {
            throw new InvalidArgumentException("No se puede resolver MOODLE_ROOT: {$config->moodleRoot}");
        }
        $config->moodleRoot = rtrim($realMoodleRoot, DIRECTORY_SEPARATOR);
        $config->backupRoot = rtrim($config->backupRoot, DIRECTORY_SEPARATOR);

        return $config;
    }

    /** @param array<string, mixed> $values */
    private static function requiredAbsolutePath(array $values, string $key): string
    {
        $value = trim((string) ($values[$key] ?? ''));
        if ($value === '') {
            throw new InvalidArgumentException("Falta la variable obligatoria {$key}.");
        }
        if ($value[0] !== DIRECTORY_SEPARATOR) {
            throw new InvalidArgumentException("{$key} debe ser una ruta absoluta de Linux: {$value}");
        }
        if (str_contains($value, '/RUTA/ABSOLUTA/')) {
            throw new InvalidArgumentException("Debes reemplazar el valor de ejemplo de {$key}: {$value}");
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private static function boolean(array $values, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $values)) {
            return $default;
        }

        $parsed = filter_var($values[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new InvalidArgumentException("{$key} debe ser true o false.");
        }

        return $parsed;
    }

    /** @param array<string, mixed> $values */
    private static function octalMode(array $values, string $key, string $default): int
    {
        $value = trim((string) ($values[$key] ?? $default));
        if (!preg_match('/^0[0-7]{3}$/', $value)) {
            throw new InvalidArgumentException("{$key} debe tener formato octal, por ejemplo 0750.");
        }

        return intval($value, 8);
    }

    /** @param array<string, mixed> $values */
    private static function nonNegativeInt(array $values, string $key, int $default): int
    {
        $value = $values[$key] ?? $default;
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
            throw new InvalidArgumentException("{$key} debe ser un entero mayor o igual a cero.");
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $values */
    private static function boundedInt(array $values, string $key, int $default, int $min, int $max): int
    {
        $value = self::nonNegativeInt($values, $key, $default);
        if ($value < $min || $value > $max) {
            throw new InvalidArgumentException("{$key} debe estar entre {$min} y {$max}.");
        }

        return $value;
    }
}
