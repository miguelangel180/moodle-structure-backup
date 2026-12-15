#!/usr/bin/env php
<?php

declare(strict_types=1);

use MoodleStructureBackup\Application;
use MoodleStructureBackup\Config;
use MoodleStructureBackup\Setup;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este programa solo puede ejecutarse desde CLI.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);
require_once $projectRoot . '/autoload.php';

$help = <<<'HELP'
Respaldo masivo de la estructura de cursos Moodle 4.2+

Uso:
  php bin/backup_courses.php [--categoryid=ID] [--dry-run] [--resume] [--only-modified]
                             [--parallel=N] [--env=/ruta/.env_respaldos]

Opciones:
  --categoryid=ID   Respalda la categoría indicada y todas sus subcategorías.
                    Si se omite, procesa todos los cursos del sitio excepto SITEID.
  --dry-run         Muestra y registra lo que se procesaría, y genera el listado de cursos,
                    sin crear directorios de categorías ni .mbz.
  --resume          Continúa una ejecución interrumpida: omite los cursos que ya terminó.
  --only-modified   Omite los cursos sin cambios docentes desde su último respaldo correcto.
  --parallel=N      Cursos simultáneos; reemplaza MAX_PARALLEL de la configuración.
  --env=RUTA        Usa otro archivo de configuración. Por defecto: .env_respaldos
  -h, --help        Muestra esta ayuda.

Ejemplos:
  sudo -u www-data php bin/backup_courses.php --dry-run --categoryid=123
  sudo -u www-data php bin/backup_courses.php --categoryid=123
  sudo -u www-data php bin/backup_courses.php --parallel=4
  sudo -u www-data php bin/backup_courses.php --only-modified
  sudo -u www-data php bin/backup_courses.php --resume

HELP;

if (in_array('-h', $argv, true) || in_array('--help', $argv, true)) {
    echo $help;
    exit(0);
}

$envPath = $projectRoot . '/.env_respaldos';
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--env=')) {
        $envPath = substr($argument, 6);
        if ($envPath === '') {
            fwrite(STDERR, "--env requiere una ruta.\n");
            exit(1);
        }
        if ($envPath[0] !== DIRECTORY_SEPARATOR) {
            $envPath = getcwd() . DIRECTORY_SEPARATOR . $envPath;
        }
    }
}

try {
    $config = Config::fromFile($envPath);

    // Before loading Moodle: make sure BACKUP_ROOT is ready, and offer to prepare it.
    $setup = new Setup($config, $projectRoot);
    $interactive = Setup::isInteractive();
    if (!$setup->isReady() && !$interactive) {
        // In cron, create what this user can create (as in earlier versions) before giving up.
        try {
            $setup->createAsCurrentUser();
        } catch (Throwable) {
            // Reported just below.
        }
    }
    if (!$setup->isReady()) {
        if (!$interactive) {
            throw new RuntimeException(
                "La carpeta de respaldos no existe o no tiene permisos de escritura: {$config->backupRoot}. " .
                'Prepárala con: sudo php ' . $projectRoot . '/bin/setup.php' .
                ($envPath !== $projectRoot . '/.env_respaldos' ? ' --env=' . $envPath : '')
            );
        }
        fwrite(STDOUT, "La carpeta de respaldos no está lista: {$config->backupRoot}\n");
        if ($setup->run() !== 0 || !$setup->isReady()) {
            exit(1);
        }
    }
    if (Setup::isRoot() && $setup->webUser()['user'] !== 'root') {
        if ($interactive) {
            if (!$setup->confirmRunAsRoot()) {
                exit(1);
            }
        } else {
            fwrite(STDERR, "[AVISO] Ejecución como root; se recomienda sudo -u " . $setup->webUser()['user'] . ".\n");
        }
    }

    define('CLI_SCRIPT', true);
    require $config->moodleRoot . '/config.php';

    require_once $CFG->libdir . '/clilib.php';
    require_once $CFG->dirroot . '/backup/util/includes/backup_includes.php';

    [$options, $unrecognized] = cli_get_params([
        'categoryid' => false,
        'dry-run' => false,
        'resume' => false,
        'only-modified' => false,
        'parallel' => false,
        'env' => $envPath,
        'help' => false,
    ], [
        'h' => 'help',
    ]);

    if ($unrecognized) {
        throw new InvalidArgumentException('Opciones no reconocidas: ' . implode(', ', $unrecognized));
    }

    $categoryId = null;
    if ($options['categoryid'] !== false) {
        $rawCategoryId = (string) $options['categoryid'];
        if (!ctype_digit($rawCategoryId) || (int) $rawCategoryId <= 0) {
            throw new InvalidArgumentException('--categoryid debe ser un entero positivo.');
        }
        $categoryId = (int) $rawCategoryId;
    }

    $parallel = null;
    if ($options['parallel'] !== false) {
        $rawParallel = (string) $options['parallel'];
        if (!ctype_digit($rawParallel) || (int) $rawParallel < 1 || (int) $rawParallel > 32) {
            throw new InvalidArgumentException('--parallel debe ser un entero entre 1 y 32.');
        }
        $parallel = (int) $rawParallel;
    }

    $moodleVersion = isset($CFG->version) ? (int) $CFG->version : 0;
    $application = new Application($config, $DB, $moodleVersion, $projectRoot . '/bin/backup_worker.php');
    exit($application->run(
        $categoryId,
        (bool) $options['dry-run'],
        (bool) $options['resume'],
        (bool) $options['only-modified'],
        $parallel
    ));
} catch (Throwable $exception) {
    fwrite(STDERR, '[ERROR] ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
