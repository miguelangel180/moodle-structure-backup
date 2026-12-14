<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use Throwable;

final class Application
{
    private const MOODLE_42_VERSION = 2023042400;

    public function __construct(
        private Config $config,
        private \moodle_database $database,
        private int $moodleVersion
    ) {
    }

    public function run(?int $categoryId, bool $dryRun): int
    {
        date_default_timezone_set($this->config->timezone);
        $startedAt = microtime(true);
        $runTimestamp = date('Ymd_His');

        Filesystem::ensureDirectory($this->config->backupRoot, $this->config->directoryMode);
        $logDirectory = $this->config->backupRoot . DIRECTORY_SEPARATOR . $this->config->logSubdirectory;
        Filesystem::ensureDirectory($logDirectory, $this->config->directoryMode);
        $logPath = Filesystem::uniqueFilePath(
            $logDirectory,
            'respaldo_moodle_' . $runTimestamp . ($dryRun ? '_dry-run' : '') . '.log'
        );
        $logger = new LogWriter($logPath);
        chmod($logPath, $this->config->fileMode);

        $lock = new RunLock();
        try {
            $this->assertMoodleVersion();
            $lock->acquire($this->config->backupRoot);

            $logger->separator('INICIO');
            $logger->info('Proceso de respaldo estructural iniciado.', [
                'moodle_version_db' => $this->moodleVersion,
                'categoryid' => $categoryId,
                'dry_run' => $dryRun,
                'include_hidden_courses' => $this->config->includeHiddenCourses,
                'include_hidden_categories' => $this->config->includeHiddenCategories,
                'backup_root' => $this->config->backupRoot,
            ]);

            $catalog = new CourseCatalog($this->database);
            $selection = $catalog->select(
                $categoryId,
                $this->config->includeHiddenCourses,
                $this->config->includeHiddenCategories
            );
            $logger->info('Selección de cursos finalizada.', $selection->stats);

            $sanitizer = new PathSanitizer($this->config->maximumNameLength);
            $planner = new CategoryPathPlanner(
                $selection->categories,
                $sanitizer,
                $runTimestamp,
                $categoryId
            );
            $planner->prepare($selection->courses);

            $summary = new RunSummary();
            $summary->setSelected(count($selection->courses));
            $admin = get_admin();
            if (!$admin || empty($admin->id)) {
                throw new \RuntimeException('Moodle no devolvió una cuenta administradora válida.');
            }

            $backupService = new BackupService(
                (int) $admin->id,
                $this->config->fileMode,
                $this->config->requireEmptyGroups,
                $this->config->requireQuestionBank,
                $logger
            );

            $total = count($selection->courses);
            $plannedPaths = [];
            foreach ($selection->courses as $index => $course) {
                $relativeDirectory = $planner->relativePath((int) $course->category);
                $absoluteDirectory = $this->config->backupRoot . DIRECTORY_SEPARATOR . $relativeDirectory;
                $courseTimestamp = date('Ymd_His');
                $filename = $sanitizer->sanitize((string) $course->fullname) . '_' . $courseTimestamp . '.mbz';

                if ($dryRun) {
                    $plannedPath = Filesystem::uniqueFilePath($absoluteDirectory, $filename, $plannedPaths);
                    $plannedPaths[$plannedPath] = true;
                    $logger->info('Respaldo simulado.', [
                        'progress' => ($index + 1) . '/' . $total,
                        'courseid' => (int) $course->id,
                        'course' => (string) $course->fullname,
                        'visible' => (bool) $course->visible,
                        'file' => $plannedPath,
                    ]);
                    $summary->addPlanned($relativeDirectory);
                    continue;
                }

                try {
                    Filesystem::assertFreeSpace($this->config->backupRoot, $this->config->minimumFreeBytes);
                    Filesystem::ensureDirectory($absoluteDirectory, $this->config->directoryMode);
                    $destination = Filesystem::uniqueFilePath($absoluteDirectory, $filename);
                    $hasGroups = $this->database->record_exists('groups', ['courseid' => (int) $course->id]);

                    $logger->info('Respaldando curso.', [
                        'progress' => ($index + 1) . '/' . $total,
                        'courseid' => (int) $course->id,
                        'course' => (string) $course->fullname,
                        'visible' => (bool) $course->visible,
                        'destination' => $destination,
                    ]);

                    $result = $backupService->backupCourse($course, $destination, $hasGroups);
                    $summary->addSuccess($relativeDirectory, $result->bytes);
                    $logger->info('Curso respaldado correctamente.', [
                        'courseid' => (int) $course->id,
                        'file' => $result->path,
                        'bytes' => $result->bytes,
                        'duration_seconds' => round($result->durationSeconds, 2),
                        'effective_settings' => json_encode(
                            $result->effectiveSettings,
                            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                        ),
                    ]);
                } catch (Throwable $exception) {
                    $summary->addFailure($relativeDirectory);
                    $logger->error('Falló el respaldo del curso; se conserva el resto del lote.', [
                        'courseid' => (int) $course->id,
                        'course' => (string) $course->fullname,
                        'error' => $exception->getMessage(),
                    ]);
                    if ($this->config->verboseErrors) {
                        $logger->error('Traza de diagnóstico.', ['trace' => $exception->getTraceAsString()]);
                    }
                    if ($this->config->stopOnError) {
                        $logger->warning('La ejecución se detuvo por STOP_ON_ERROR=true.');
                        break;
                    }
                } finally {
                    gc_collect_cycles();
                }
            }

            $summary->writeTo($logger, microtime(true) - $startedAt, $dryRun);
            $logger->info('Proceso finalizado.', ['log' => $logger->path()]);

            return $summary->failures() > 0 ? 2 : 0;
        } catch (Throwable $exception) {
            $logger->error('El proceso terminó por un error global.', ['error' => $exception->getMessage()]);
            if ($this->config->verboseErrors) {
                $logger->error('Traza de diagnóstico.', ['trace' => $exception->getTraceAsString()]);
            }
            return 1;
        } finally {
            $lock->release();
        }
    }

    private function assertMoodleVersion(): void
    {
        if ($this->moodleVersion < self::MOODLE_42_VERSION) {
            throw new \RuntimeException(
                'Este proyecto requiere Moodle 4.2 o superior. Versión de base de datos detectada: ' .
                $this->moodleVersion
            );
        }
    }
}
