<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use Throwable;

final class Application
{
    private const MOODLE_42_VERSION = 2023042400;

    /** Set by STOP_ON_ERROR: no more courses are started. */
    private bool $stopped = false;

    /** @var list<array{courseid:int, course:string, error:string}> final failures, listed at the end of the log */
    private array $failures = [];

    /** @var array<string, true> optional backup settings already reported as unavailable */
    private array $reportedSettings = [];

    /** Where this run writes its .mbz tree: BACKUP_ROOT or BACKUP_ROOT/<prefix>_<timestamp>. */
    private string $runRoot = '';

    public function __construct(
        private Config $config,
        private \moodle_database $database,
        private int $moodleVersion,
        private string $workerScript
    ) {
    }

    public function run(
        ?int $categoryId,
        bool $dryRun,
        bool $resume = false,
        bool $onlyModified = false,
        ?int $parallelOverride = null
    ): int {
        global $CFG;

        date_default_timezone_set($this->config->timezone);
        $startedAt = microtime(true);
        $runTimestamp = date('Ymd_His');
        $maxParallel = $parallelOverride ?? $this->config->maxParallel;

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

            $stateDirectory = $this->config->backupRoot . DIRECTORY_SEPARATOR . $this->config->stateSubdirectory;
            $listingDirectory = $this->config->backupRoot . DIRECTORY_SEPARATOR . $this->config->listingSubdirectory;
            Filesystem::ensureDirectory($stateDirectory, $this->config->directoryMode);
            Filesystem::ensureDirectory($listingDirectory, $this->config->directoryMode);
            $state = StateStore::open($stateDirectory, $this->config->fileMode);

            $moodleTemp = !empty($CFG->backuptempdir) ? (string) $CFG->backuptempdir : (string) $CFG->tempdir;

            $logger->separator('INICIO');
            $logger->info('Proceso de respaldo estructural iniciado.', [
                'moodle_version_db' => $this->moodleVersion,
                'moodle_release' => isset($CFG->release) ? (string) $CFG->release : null,
                'categoryid' => $categoryId,
                'dry_run' => $dryRun,
                'resume' => $resume,
                'only_modified' => $onlyModified,
                'max_parallel' => $maxParallel,
                'course_timeout_seconds' => $this->config->courseTimeoutSeconds,
                'retry_failed' => $this->config->retryFailed,
                'verify_level' => $this->config->verifyLevel,
                'include_hidden_courses' => $this->config->includeHiddenCourses,
                'include_hidden_categories' => $this->config->includeHiddenCategories,
                'backup_root' => $this->config->backupRoot,
                'moodle_backup_temp' => $moodleTemp,
                'zip_format_forced' => !empty($CFG->usezipbackups),
            ]);

            $catalog = new CourseCatalog($this->database);
            $selection = $catalog->select(
                $categoryId,
                $this->config->includeHiddenCourses,
                $this->config->includeHiddenCategories
            );
            $logger->info('Selección de cursos finalizada.', $selection->stats);

            $sanitizer = new PathSanitizer($this->config->maximumNameLength);
            $planner = new CategoryPathPlanner($selection->categories, $sanitizer, $runTimestamp, $categoryId);
            $planner->prepare($selection->courses);

            $metadata = new CourseMetadata(
                $this->database,
                $selection->categories,
                $this->config->teacherRoles,
                $this->config->teacherIdField,
                [
                    'period' => $this->config->periodSource,
                    'career' => $this->config->careerSource,
                    'semester' => $this->config->semesterSource,
                ],
                $logger,
                $this->config->excludeSiteAdmins,
                $this->config->roleListingRoles
            );
            $metadata->load($selection->courses);

            $listing = new CourseListing($this->config->backupRoot, $this->config->listingDelimiter);
            foreach ($selection->courses as $course) {
                $listing->addCourse(
                    $course,
                    $metadata->categoryPath((int) $course->category),
                    $metadata->value('period', (int) $course->id),
                    $metadata->value('career', (int) $course->id),
                    $metadata->value('semester', (int) $course->id),
                    $metadata->teachers((int) $course->id)
                );
            }

            $summary = new RunSummary();
            $summary->setSelected(count($selection->courses));

            // Courses already finished by an interrupted run (--resume).
            $alreadyDone = [];
            if ($resume) {
                $resumable = $state->resumableCourses($categoryId);
                if ($resumable === null) {
                    $logger->warning('No hay una ejecución anterior con el mismo alcance; se procesa todo.', [
                        'previous_run' => json_encode($state->previousRun()),
                    ]);
                } else {
                    $alreadyDone = $resumable;
                    $logger->info('Reanudando la ejecución anterior.', ['courses_done' => count($alreadyDone)]);
                }
            }

            // Each run writes into its own directory, so running twice never mixes files.
            // --resume continues in the directory of the run it resumes.
            $this->runRoot = $this->config->backupRoot;
            if ($this->config->runSubdirectory) {
                $previousDirectory = (string) ($state->previousRun()['directory'] ?? '');
                if ($alreadyDone !== [] && $previousDirectory !== '' && is_dir($previousDirectory)) {
                    $this->runRoot = $previousDirectory;
                } else {
                    $this->runRoot = Filesystem::uniqueFilePath(
                        $this->config->backupRoot,
                        $this->config->runDirectoryPrefix . '_' . $runTimestamp
                    );
                }
                $logger->info('Directorio de esta ejecución.', [
                    'directory' => $this->runRoot,
                    'created' => !$dryRun && !is_dir($this->runRoot),
                ]);
            }

            $changeDetector = $onlyModified ? new ChangeDetector($this->database, $logger) : null;
            $jobs = [];
            foreach ($selection->courses as $course) {
                $courseId = (int) $course->id;
                $relativeDirectory = $planner->relativePath((int) $course->category);
                $previous = $state->lastSuccess($courseId);
                $previousFileExists = $previous !== null && is_file((string) ($previous['file'] ?? ''));

                if (isset($alreadyDone[$courseId]) && $previousFileExists) {
                    $this->markSkipped($listing, $summary, $courseId, CourseListing::STATUS_RESUMED, $previous,
                        'Respaldado en la ejecución anterior (--resume).');
                    continue;
                }
                if ($changeDetector !== null && $previousFileExists
                    && !$changeDetector->isModifiedSince($courseId, (int) $previous['time'])) {
                    $this->markSkipped($listing, $summary, $courseId, CourseListing::STATUS_UNCHANGED, $previous,
                        'Sin cambios desde ' . date('Y-m-d H:i:s', (int) $previous['time']) . '.');
                    if (!$dryRun) {
                        $alreadyDone[$courseId] = true;
                    }
                    $logger->info('Curso sin cambios; se conserva el respaldo anterior.', [
                        'courseid' => $courseId,
                        'course' => (string) $course->fullname,
                        'previous_file' => (string) $previous['file'],
                    ]);
                    continue;
                }

                $teacherId = $this->config->teacherIdInFilename
                    ? $metadata->primaryTeacherId($courseId) : '';
                $jobs[] = [
                    'course' => $course,
                    // Sanitized like the rest of the name; empty when the course has no teacher id.
                    'filename_base' => $sanitizer->sanitize((string) $course->fullname) .
                        ($teacherId !== '' ? '_' . $sanitizer->sanitize($teacherId) : ''),
                    'courseid' => $courseId,
                    'relative' => $relativeDirectory,
                    'hasgroups' => $metadata->hasGroups($courseId),
                    'estimate' => $previous !== null ? (int) ($previous['bytes'] ?? 0) : null,
                    'attempt' => 1,
                ];
            }

            // With several workers, start the largest courses first (sizes from the previous run;
            // courses never backed up go first) so that one big course does not end the run alone.
            if ($maxParallel > 1) {
                $position = 0;
                foreach ($jobs as &$job) {
                    $job['position'] = $position++;
                }
                unset($job);
                usort($jobs, static function (array $left, array $right): int {
                    $leftSize = $left['estimate'] ?? PHP_INT_MAX;
                    $rightSize = $right['estimate'] ?? PHP_INT_MAX;
                    return [$rightSize, $left['position']] <=> [$leftSize, $right['position']];
                });
            }

            $logger->info('Plan de ejecución.', [
                'to_backup' => count($jobs),
                'skipped' => count($selection->courses) - count($jobs),
            ]);

            if ($dryRun) {
                $this->simulate($jobs, $listing, $summary, $logger, $sanitizer);
            } else {
                Filesystem::ensureDirectory($this->runRoot, $this->config->directoryMode);
                $state->beginRun($runTimestamp, $categoryId, $alreadyDone, $this->runRoot);
                $this->execute($jobs, $listing, $summary, $logger, $sanitizer, $state, $maxParallel, $moodleTemp);
            }

            // The listing goes inside the run directory; a dry run creates no directory, so its
            // listing goes to LISTING_SUBDIRECTORY.
            $listingPath = Filesystem::uniqueFilePath(
                $dryRun || !$this->config->runSubdirectory ? $listingDirectory : $this->runRoot,
                'listado_cursos_' . $runTimestamp . ($dryRun ? '_dry-run' : '') . '.csv'
            );
            $listing->write($listingPath, $this->config->fileMode);
            if ($this->config->roleListingRoles !== []) {
                $rolesPath = Filesystem::uniqueFilePath(
                    dirname($listingPath),
                    'listado_roles_' . $runTimestamp . ($dryRun ? '_dry-run' : '') . '.csv'
                );
                $roleRows = RoleListing::write(
                    $rolesPath,
                    $selection->courses,
                    $metadata,
                    $listing,
                    $this->config->listingDelimiter,
                    $this->config->fileMode
                );
                $logger->info('Listado de roles por curso.', [
                    'file' => $rolesPath,
                    'rows' => $roleRows,
                    'roles' => implode(',', $this->config->roleListingRoles),
                ]);
            }

            if ($this->failures !== []) {
                $logger->separator('CURSOS FALLIDOS');
                foreach ($this->failures as $failure) {
                    $logger->error('Curso fallido', $failure);
                }
            }
            $summary->writeTo($logger, microtime(true) - $startedAt, $dryRun);
            $logger->info('Listado general de cursos.', array_merge(['file' => $listingPath], $listing->counts()));
            if (!$dryRun && !$this->stopped) {
                $state->finishRun();
            }
            $logger->info('Proceso finalizado.', ['log' => $logger->path()]);
            $this->logDuration($logger, $startedAt);

            return $summary->failures() > 0 ? 2 : 0;
        } catch (Throwable $exception) {
            $logger->error('El proceso terminó por un error global.', ['error' => $exception->getMessage()]);
            $this->logDuration($logger, $startedAt);
            if ($this->config->verboseErrors) {
                $logger->error('Traza de diagnóstico.', ['trace' => $exception->getTraceAsString()]);
            }
            return 1;
        } finally {
            $lock->release();
        }
    }

    /** @param list<array<string, mixed>> $jobs */
    private function simulate(
        array $jobs,
        CourseListing $listing,
        RunSummary $summary,
        LogWriter $logger,
        PathSanitizer $sanitizer
    ): void {
        $plannedPaths = [];
        $total = count($jobs);
        foreach ($jobs as $index => $job) {
            $course = $job['course'];
            $directory = $this->runRoot . DIRECTORY_SEPARATOR . $job['relative'];
            $filename = $job['filename_base'] . '_' . date('Ymd_His') . '.mbz';
            $plannedPath = Filesystem::uniqueFilePath($directory, $filename, $plannedPaths);
            $plannedPaths[$plannedPath] = true;
            $logger->info('Respaldo simulado.', [
                'progress' => ($index + 1) . '/' . $total,
                'courseid' => $job['courseid'],
                'course' => (string) $course->fullname,
                'visible' => (bool) $course->visible,
                'has_groups' => $job['hasgroups'],
                'previous_bytes' => $job['estimate'],
                'file' => $plannedPath,
            ]);
            $summary->addPlanned($job['relative']);
            $listing->update($job['courseid'], CourseListing::STATUS_SIMULATED, ['file' => $plannedPath]);
        }
    }

    /** @param list<array<string, mixed>> $jobs */
    private function execute(
        array $jobs,
        CourseListing $listing,
        RunSummary $summary,
        LogWriter $logger,
        PathSanitizer $sanitizer,
        StateStore $state,
        int $maxParallel,
        string $moodleTemp
    ): void {
        $scratch = $this->config->backupRoot . DIRECTORY_SEPARATOR . $this->config->stateSubdirectory .
            DIRECTORY_SEPARATOR . 'tmp';
        Filesystem::ensureDirectory($scratch, 0700);

        $pool = new WorkerPool(
            $this->config->phpBinary,
            $this->workerScript,
            $this->config->sourcePath,
            $scratch,
            $maxParallel,
            $this->config->courseTimeoutSeconds
        );

        // Ctrl+C or a kill of this process also stops the workers; the state already lists the
        // finished courses, so the run can continue later with --resume.
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $onSignal = static function (int $signal) use ($pool, $logger): void {
                $logger->warning('Ejecución interrumpida por una señal; se detienen los cursos en proceso. ' .
                    'Usa --resume para continuar.', ['signal' => $signal]);
                $pool->terminateAll();
                exit(130);
            };
            pcntl_signal(SIGINT, $onSignal);
            pcntl_signal(SIGTERM, $onSignal);
        }

        $queue = $jobs;
        $retries = [];
        $reservedPaths = [];
        $total = count($jobs);
        $dispatched = 0;

        while (true) {
            if ($queue === [] && $retries !== [] && $pool->isIdle()) {
                $logger->info('Reintentando cursos fallidos.', ['courses' => count($retries)]);
                $queue = $retries;
                $retries = [];
            }

            while (!$this->stopped && $queue !== [] && $pool->hasCapacity()) {
                $job = array_shift($queue);
                $course = $job['course'];
                $directory = $this->runRoot . DIRECTORY_SEPARATOR . $job['relative'];
                try {
                    Filesystem::assertFreeSpace($this->config->backupRoot, $this->config->minimumFreeBytes);
                    Filesystem::assertFreeSpace($moodleTemp, $this->config->minimumFreeBytes);
                    Filesystem::ensureDirectory($directory, $this->config->directoryMode);
                    $filename = $job['filename_base'] . '_' . date('Ymd_His') . '.mbz';
                    $destination = Filesystem::uniqueFilePath($directory, $filename, $reservedPaths);
                    $reservedPaths[$destination] = true;
                } catch (Throwable $exception) {
                    $this->recordFailure($job, $exception->getMessage(), $listing, $summary, $logger, $queue, $retries);
                    continue;
                }

                $job['destination'] = $destination;
                $job['started'] = time();
                if ($job['attempt'] === 1) {
                    $dispatched++;
                }
                $logger->info('Respaldando curso.', [
                    'progress' => $job['attempt'] > 1
                        ? 'reintento ' . ($job['attempt'] - 1)
                        : $dispatched . '/' . $total,
                    'courseid' => $job['courseid'],
                    'course' => (string) $course->fullname,
                    'visible' => (bool) $course->visible,
                    'destination' => $destination,
                    'workers' => $pool->runningCount() + 1,
                ]);
                $pool->start([
                    'courseid' => $job['courseid'],
                    'destination' => $destination,
                    'hasgroups' => (bool) $job['hasgroups'],
                ] + $job);
            }

            if ($pool->isIdle()) {
                if ($queue === [] && $retries === []) {
                    break;
                }
                if ($this->stopped) {
                    break;
                }
                continue;
            }

            foreach ($pool->waitForAny() as $finished) {
                $job = $finished['job'];
                $result = $finished['result'];
                foreach ((array) ($result['unavailable_settings'] ?? []) as $setting) {
                    if (!isset($this->reportedSettings[(string) $setting])) {
                        $this->reportedSettings[(string) $setting] = true;
                        $logger->info('Ajuste de respaldo que no existe en esta versión de Moodle; se omite.', [
                            'setting' => (string) $setting,
                        ]);
                    }
                }
                foreach ((array) ($result['log'] ?? []) as $entry) {
                    $logger->write((string) $entry['level'], (string) $entry['message'], (array) $entry['context']);
                }

                if ($result !== null && !empty($result['ok']) && $finished['exitcode'] === 0) {
                    $verification = is_array($result['verification'] ?? null) ? $result['verification'] : [];
                    $summary->addSuccess($job['relative'], (int) $result['bytes']);
                    $state->recordSuccess(
                        $job['courseid'],
                        (int) $job['started'],
                        (string) $result['path'],
                        (int) $result['bytes'],
                        (string) $result['sha256']
                    );
                    $listing->update($job['courseid'], CourseListing::STATUS_OK, [
                        'file' => (string) $result['path'],
                        'bytes' => (int) $result['bytes'],
                        'sha256' => (string) $result['sha256'],
                        'verification' => $verification !== [] ? 'OK (' . $verification['level'] . ')' : 'no',
                        'activities' => $verification['activities'] ?? '',
                        'questions' => $verification['questions'] ?? '',
                        'duration' => round((float) $result['duration'], 1),
                        'detail' => $job['attempt'] > 1 ? 'Correcto en el reintento.' : '',
                    ]);
                    $logger->info('Curso respaldado y verificado.', [
                        'courseid' => $job['courseid'],
                        'file' => (string) $result['path'],
                        'bytes' => (int) $result['bytes'],
                        'sha256' => (string) $result['sha256'],
                        'archive_entries' => $verification['entries'] ?? null,
                        'activities' => $verification['activities'] ?? null,
                        'sections' => $verification['sections'] ?? null,
                        'questions' => $verification['questions'] ?? null,
                        'duration_seconds' => round((float) $result['duration'], 2),
                        'memory_peak_mb' => round(((int) ($result['memory_peak'] ?? 0)) / 1048576, 1),
                        'effective_settings' => json_encode(
                            $result['effective_settings'] ?? [],
                            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                        ),
                    ]);
                    continue;
                }

                // The worker may have died before cleaning up (fatal error, SIGKILL).
                foreach ([$job['destination'] . '.part', $job['destination'] . '.sha256', $job['destination']] as $file) {
                    if (is_file($file) && ($result === null || empty($result['ok']))) {
                        @unlink($file);
                    }
                }
                $message = (string) ($result['error'] ?? '');
                if ($finished['timedout']) {
                    $message = 'Superó COURSE_TIMEOUT_SECONDS=' . $this->config->courseTimeoutSeconds .
                        ' y se detuvo. ' . $message;
                } elseif ($message === '') {
                    $message = 'El proceso del curso terminó sin resultado (código ' . $finished['exitcode'] .
                        '). Salida: ' . ($finished['output'] !== '' ? $finished['output'] : '(vacía)');
                }
                if ($this->config->verboseErrors && isset($result['trace'])) {
                    $logger->error('Traza de diagnóstico.', ['trace' => (string) $result['trace']]);
                }
                $this->recordFailure($job, $message, $listing, $summary, $logger, $queue, $retries);
            }
        }

        if ($this->stopped && $queue !== []) {
            $logger->warning('Cursos no procesados por STOP_ON_ERROR=true.', ['courses' => count($queue)]);
        }
    }

    /**
     * @param array<string, mixed> $job
     * @param list<array<string, mixed>> $queue
     * @param list<array<string, mixed>> $retries
     */
    private function recordFailure(
        array $job,
        string $message,
        CourseListing $listing,
        RunSummary $summary,
        LogWriter $logger,
        array &$queue,
        array &$retries
    ): void {
        $canRetry = $job['attempt'] <= $this->config->retryFailed && !$this->config->stopOnError;
        $context = [
            'courseid' => $job['courseid'],
            'course' => (string) $job['course']->fullname,
            'attempt' => $job['attempt'],
            'error' => $message,
        ];
        // A first failure that will be retried is a warning; ERROR is only for courses that end failed.
        if ($canRetry) {
            $logger->warning('Falló el respaldo del curso; se reintentará al final.', $context);
        } else {
            $logger->error('Falló el respaldo del curso; se conserva el resto del lote.', $context);
            $this->failures[] = [
                'courseid' => (int) $job['courseid'],
                'course' => (string) $job['course']->fullname,
                'error' => $message,
            ];
        }

        if ($canRetry) {
            $job['attempt']++;
            unset($job['destination'], $job['started']);
            $retries[] = $job;
            $summary->addRetry();
            return;
        }

        $summary->addFailure($job['relative']);
        $listing->update($job['courseid'], CourseListing::STATUS_FAILED, ['detail' => $message]);
        if ($this->config->stopOnError) {
            $logger->warning('La ejecución se detendrá por STOP_ON_ERROR=true cuando terminen los cursos en curso.');
            $this->stopped = true;
            $queue = [];
        }
    }

    /** @param array<string, mixed> $previous */
    private function markSkipped(
        CourseListing $listing,
        RunSummary $summary,
        int $courseId,
        string $status,
        array $previous,
        string $detail
    ): void {
        $summary->addSkipped();
        $listing->update($courseId, $status, [
            'file' => (string) ($previous['file'] ?? ''),
            'bytes' => (int) ($previous['bytes'] ?? 0),
            'sha256' => (string) ($previous['sha256'] ?? ''),
            'detail' => $detail,
        ]);
    }

    /** Last line of every run: start, end and total time in a readable form. */
    private function logDuration(LogWriter $logger, float $startedAt): void
    {
        $seconds = (int) round(microtime(true) - $startedAt);
        $parts = [];
        if ($seconds >= 3600) {
            $parts[] = intdiv($seconds, 3600) . ' h';
        }
        if ($seconds >= 60) {
            $parts[] = intdiv($seconds % 3600, 60) . ' min';
        }
        $parts[] = ($seconds % 60) . ' s';
        $logger->separator('DURACIÓN');
        $logger->info('Tiempo de ejecución', [
            'inicio' => date('Y-m-d H:i:s', (int) $startedAt),
            'fin' => date('Y-m-d H:i:s'),
            'duracion_total' => implode(' ', $parts),
            'segundos' => $seconds,
        ]);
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
