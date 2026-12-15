#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Prepares BACKUP_ROOT from .env_respaldos: creates the folders, assigns the Moodle web user
 * as owner and sets the permissions. Run it once per platform with sudo:
 *
 *   sudo php bin/setup.php [--env=/ruta/.env_respaldos] [--yes]
 */

use MoodleStructureBackup\Config;
use MoodleStructureBackup\Setup;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este programa solo puede ejecutarse desde CLI.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);
require_once $projectRoot . '/autoload.php';

$envPath = $projectRoot . '/.env_respaldos';
$assumeYes = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--yes' || $argument === '-y') {
        $assumeYes = true;
    } elseif (str_starts_with($argument, '--env=')) {
        $envPath = substr($argument, 6);
        if ($envPath !== '' && $envPath[0] !== DIRECTORY_SEPARATOR) {
            $envPath = getcwd() . DIRECTORY_SEPARATOR . $envPath;
        }
    } elseif ($argument === '-h' || $argument === '--help') {
        echo "Uso: sudo php bin/setup.php [--env=/ruta/.env_respaldos] [--yes]\n";
        echo "Crea BACKUP_ROOT y sus subcarpetas con el usuario de Moodle como dueño.\n";
        exit(0);
    } else {
        fwrite(STDERR, "Opción no reconocida: {$argument}\n");
        exit(1);
    }
}

if (!is_file($envPath) && is_file($projectRoot . '/.env_respaldos.example') && Setup::isInteractive()) {
    fwrite(STDOUT, "No existe {$envPath}. ¿Crearlo desde .env_respaldos.example? [S/n]: ");
    $answer = strtolower(trim((string) fgets(STDIN)));
    if ($answer === '' || in_array($answer, ['s', 'si', 'sí', 'y'], true)) {
        copy($projectRoot . '/.env_respaldos.example', $envPath);
        fwrite(STDOUT, "Creado. Edita MOODLE_ROOT y BACKUP_ROOT en {$envPath} y vuelve a ejecutar este comando.\n");
        exit(0);
    }
}

try {
    $config = Config::fromFile($envPath);
    exit((new Setup($config, $projectRoot, $assumeYes || !Setup::isInteractive()))->run());
} catch (Throwable $exception) {
    fwrite(STDERR, '[ERROR] ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
