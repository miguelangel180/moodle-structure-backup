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
    public int $maxParallel;
    public bool $runSubdirectory;
    public string $runDirectoryPrefix;
    public int $courseTimeoutSeconds;
    public int $retryFailed;
    public string $verifyLevel;
    public bool $writeSha256;
    /** @var list<string> */
    public array $teacherRoles;
    public string $teacherIdField;
    /** @var list<string> */
    public array $roleListingRoles;
    public bool $teacherIdInFilename;
    public bool $excludeSiteAdmins;
    public string $semesterSource;
    public string $periodSource;
    public string $careerSource;
    public string $listingDelimiter;
    public string $listingSubdirectory;
    public string $stateSubdirectory;
    public string $phpBinary;
    public string $sourcePath;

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
        $config->runSubdirectory = self::boolean($values, 'RUN_SUBDIRECTORY', true);
        // Empty prefix (default): the run directory takes the name of BACKUP_ROOT's last folder,
        // e.g. BACKUP_ROOT=/srv/backups/moodle/arquitectura -> arquitectura_20261215_013000.
        $config->runDirectoryPrefix = trim((string) ($values['RUN_DIRECTORY_PREFIX'] ?? ''));
        if ($config->runDirectoryPrefix === '') {
            $config->runDirectoryPrefix = (new PathSanitizer(60))->sanitize(basename(rtrim($config->backupRoot, '/')));
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{1,60}$/', $config->runDirectoryPrefix)) {
            throw new InvalidArgumentException(
                'RUN_DIRECTORY_PREFIX solo puede contener letras sin tildes, números, guion y guion bajo.'
            );
        }
        $config->maxParallel = self::boundedInt($values, 'MAX_PARALLEL', 2, 1, 32);
        $config->courseTimeoutSeconds = self::nonNegativeInt($values, 'COURSE_TIMEOUT_SECONDS', 7200);
        $config->retryFailed = self::boundedInt($values, 'RETRY_FAILED', 1, 0, 5);
        $config->verifyLevel = strtolower(trim((string) ($values['VERIFY_LEVEL'] ?? BackupVerifier::LEVEL_FULL)));
        $config->writeSha256 = self::boolean($values, 'WRITE_SHA256', true);
        $config->teacherRoles = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) ($values['TEACHER_ROLES'] ?? 'editingteacher'))
        ), static fn (string $role): bool => $role !== ''));
        $config->roleListingRoles = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) ($values['ROLE_LISTING_ROLES'] ?? 'editingteacher,manager,teacher,profesor_anexo'))
        ), static fn (string $role): bool => $role !== ''));
        $config->teacherIdInFilename = self::boolean($values, 'TEACHER_ID_IN_FILENAME', true);
        $config->teacherIdField = trim((string) ($values['TEACHER_ID_FIELD'] ?? 'idnumber'));
        $config->excludeSiteAdmins = self::boolean($values, 'TEACHER_EXCLUDE_SITE_ADMINS', true);
        $config->periodSource = trim((string) ($values['PERIOD_SOURCE'] ?? 'category_level:1'));
        $config->careerSource = trim((string) ($values['CAREER_SOURCE'] ?? 'category_level:2'));
        $config->semesterSource = trim((string) ($values['SEMESTER_SOURCE'] ?? 'category_level:3'));
        $config->listingDelimiter = (string) ($values['LISTING_DELIMITER'] ?? ';');
        $config->listingSubdirectory = trim((string) ($values['LISTING_SUBDIRECTORY'] ?? '_listados'));
        $config->stateSubdirectory = trim((string) ($values['STATE_SUBDIRECTORY'] ?? '_estado'));
        $config->phpBinary = trim((string) ($values['PHP_BINARY'] ?? PHP_BINARY));
        $config->sourcePath = $path;

        if (!in_array($config->verifyLevel, [BackupVerifier::LEVEL_BASIC, BackupVerifier::LEVEL_FULL], true)) {
            throw new InvalidArgumentException('VERIFY_LEVEL debe ser basic o full.');
        }
        if ($config->teacherRoles === []) {
            throw new InvalidArgumentException('TEACHER_ROLES debe indicar al menos un rol, por ejemplo editingteacher.');
        }
        if (!preg_match('/^(idnumber|username|email|profile_field:[A-Za-z0-9_]+)$/', $config->teacherIdField)) {
            throw new InvalidArgumentException(
                'TEACHER_ID_FIELD debe ser idnumber, username, email o profile_field:NOMBRE_CORTO.'
            );
        }
        foreach (['PERIOD_SOURCE' => $config->periodSource, 'CAREER_SOURCE' => $config->careerSource,
                     'SEMESTER_SOURCE' => $config->semesterSource] as $key => $source) {
            if (!preg_match('/^(none|category|category_level:[1-9][0-9]?|customfield:[A-Za-z0-9_]+|shortname_regex:.+)$/',
                $source)) {
                throw new InvalidArgumentException(
                    "{$key} debe ser none, category, category_level:N, customfield:NOMBRE_CORTO " .
                    'o shortname_regex:/EXPRESION/.'
                );
            }
            if (str_starts_with($source, 'shortname_regex:') && @preg_match(substr($source, 16), '') === false) {
                throw new InvalidArgumentException("{$key} contiene una expresión regular inválida.");
            }
        }
        if ($config->listingDelimiter === '\\t') {
            $config->listingDelimiter = "\t";
        }
        if (!in_array($config->listingDelimiter, [';', ',', "\t", '|'], true)) {
            throw new InvalidArgumentException('LISTING_DELIMITER debe ser ;  ,  |  o \\t.');
        }
        foreach (['LISTING_SUBDIRECTORY' => $config->listingSubdirectory,
                     'STATE_SUBDIRECTORY' => $config->stateSubdirectory] as $key => $value) {
            if (!preg_match('/^[A-Za-z0-9_()\-]+$/', $value)) {
                throw new InvalidArgumentException(
                    "{$key} solo puede contener letras, números, guiones, guion bajo y paréntesis."
                );
            }
        }
        if (!is_file($config->phpBinary) || !is_executable($config->phpBinary)) {
            throw new InvalidArgumentException("PHP_BINARY no es un ejecutable válido: {$config->phpBinary}");
        }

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
