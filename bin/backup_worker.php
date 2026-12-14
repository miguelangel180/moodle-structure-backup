#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Backs up ONE course. Started by bin/backup_courses.php, one process per course;
 * not meant to be run by hand. Writes its outcome as JSON to --result.
 */

use MoodleStructureBackup\BackupService;
use MoodleStructureBackup\BackupVerifier;
use MoodleStructureBackup\BufferLogger;
use MoodleStructureBackup\Config;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este programa solo puede ejecutarse desde CLI.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);
require_once $projectRoot . '/autoload.php';

$arguments = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z]+)=(.*)$/s', $argument, $matches)) {
        $arguments[$matches[1]] = $matches[2];
    }
}
foreach (['env', 'courseid', 'destination', 'hasgroups', 'result'] as $required) {
    if (!isset($arguments[$required]) || $arguments[$required] === '') {
        fwrite(STDERR, "Falta --{$required}.\n");
        exit(1);
    }
}

$resultPath = $arguments['result'];
$logger = new BufferLogger();
$writeResult = static function (array $payload) use ($resultPath, $logger): void {
    $payload['log'] = $logger->entries();
    file_put_contents(
        $resultPath,
        json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
    );
};

// A timeout from the parent arrives as SIGTERM: turn it into an exception so that the
// finally blocks still destroy the backup controller and remove partial files.
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function (): void {
        throw new RuntimeException('El curso superó COURSE_TIMEOUT_SECONDS y se detuvo.');
    });
}

try {
    $config = Config::fromFile($arguments['env']);
    date_default_timezone_set($config->timezone);

    define('CLI_SCRIPT', true);
    require $config->moodleRoot . '/config.php';
    require_once $CFG->libdir . '/clilib.php';
    require_once $CFG->dirroot . '/backup/util/includes/backup_includes.php';
    date_default_timezone_set($config->timezone);

    $courseId = (int) $arguments['courseid'];
    $course = $DB->get_record('course', ['id' => $courseId], 'id, category, fullname, shortname, visible', MUST_EXIST);

    $admin = get_admin();
    if (!$admin || empty($admin->id)) {
        throw new RuntimeException('Moodle no devolvió una cuenta administradora válida.');
    }
    \core\session\manager::set_user($admin);

    $scratchRoot = !empty($CFG->backuptempdir) ? $CFG->backuptempdir : $CFG->tempdir . '/backup';
    $verifier = new BackupVerifier($config->verifyLevel, $scratchRoot, $logger);
    $service = new BackupService(
        (int) $admin->id,
        $config->fileMode,
        $config->requireEmptyGroups,
        $config->requireQuestionBank,
        $logger,
        $verifier,
        $config->writeSha256
    );

    $result = $service->backupCourse($course, $arguments['destination'], $arguments['hasgroups'] === '1');
    $writeResult([
        'unavailable_settings' => $service->unavailableSettings(),
        'ok' => true,
        'path' => $result->path,
        'bytes' => $result->bytes,
        'duration' => $result->durationSeconds,
        'sha256' => $result->sha256,
        'verification' => $result->verification,
        'effective_settings' => $result->effectiveSettings,
        'memory_peak' => memory_get_peak_usage(true),
    ]);
    exit(0);
} catch (Throwable $exception) {
    $writeResult([
        'unavailable_settings' => isset($service) ? $service->unavailableSettings() : [],
        'ok' => false,
        'error' => $exception->getMessage(),
        'trace' => $exception->getTraceAsString(),
    ]);
    exit(3);
}
