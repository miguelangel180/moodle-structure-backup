#!/usr/bin/env php
<?php

declare(strict_types=1);

use MoodleStructureBackup\Application;
use MoodleStructureBackup\Config;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este programa solo puede ejecutarse desde CLI.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);
require_once $projectRoot . '/autoload.php';

$help = <<<'HELP'
Respaldo masivo de la estructura de cursos Moodle 4.2+

Uso:
  php bin/backup_courses.php [--categoryid=ID] [--dry-run] [--env=/ruta/.env_respaldos]

Opciones:
  --categoryid=ID   Respalda la categoría indicada y todas sus subcategorías.
                    Si se omite, procesa todos los cursos del sitio excepto SITEID.
  --dry-run         Muestra y registra lo que se procesaría sin crear directorios de categorías ni .mbz.
  --env=RUTA        Usa otro archivo de configuración. Por defecto: .env_respaldos
  -h, --help        Muestra esta ayuda.

Ejemplos:
  sudo -u www-data php bin/backup_courses.php --dry-run --categoryid=123
  sudo -u www-data php bin/backup_courses.php --categoryid=123
  sudo -u www-data php bin/backup_courses.php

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
    define('CLI_SCRIPT', true);
    require $config->moodleRoot . '/config.php';

    require_once $CFG->libdir . '/clilib.php';
    require_once $CFG->dirroot . '/backup/util/includes/backup_includes.php';

    [$options, $unrecognized] = cli_get_params([
        'categoryid' => false,
        'dry-run' => false,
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

    $moodleVersion = isset($CFG->version) ? (int) $CFG->version : 0;
    $application = new Application($config, $DB, $moodleVersion);
    exit($application->run($categoryId, (bool) $options['dry-run']));
} catch (Throwable $exception) {
    fwrite(STDERR, '[ERROR] ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
