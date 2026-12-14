<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;

/**
 * Runs bin/backup_worker.php, one PHP process per course, at most $maxParallel at a time.
 *
 * Each course gets a fresh process: memory and Moodle caches never pile up, and a fatal
 * error (memory exhausted, segfault) or a hang only fails that course. A worker that runs
 * longer than the timeout is stopped with SIGTERM and then SIGKILL.
 */
final class WorkerPool
{
    /** @var array<int, array{job:array<string, mixed>, process:resource, started:float, output:string, result:string, terminated:float|null}> */
    private array $running = [];

    public function __construct(
        private string $phpBinary,
        private string $workerScript,
        private string $envPath,
        private string $scratchDirectory,
        private int $maxParallel,
        private int $timeoutSeconds
    ) {
    }

    public function hasCapacity(): bool
    {
        return count($this->running) < $this->maxParallel;
    }

    public function isIdle(): bool
    {
        return $this->running === [];
    }

    public function runningCount(): int
    {
        return count($this->running);
    }

    /**
     * Stops every running worker (the parent was interrupted) and removes their partial files.
     */
    public function terminateAll(): void
    {
        foreach ($this->running as $worker) {
            proc_terminate($worker['process'], 15);
        }
        $deadline = microtime(true) + 30;
        foreach ($this->running as $courseId => $worker) {
            while (proc_get_status($worker['process'])['running'] && microtime(true) < $deadline) {
                usleep(200000);
            }
            if (proc_get_status($worker['process'])['running']) {
                proc_terminate($worker['process'], 9);
            }
            proc_close($worker['process']);
            $destination = (string) ($worker['job']['destination'] ?? '');
            if ($destination !== '' && is_file($destination . '.part')) {
                @unlink($destination . '.part');
            }
            @unlink($worker['output']);
            @unlink($worker['result']);
            unset($this->running[$courseId]);
        }
    }

    /** @param array{courseid:int, destination:string, hasgroups:bool} $job */
    public function start(array $job): void
    {
        $token = $job['courseid'] . '_' . bin2hex(random_bytes(4));
        $outputFile = $this->scratchDirectory . DIRECTORY_SEPARATOR . "worker_{$token}.out";
        $resultFile = $this->scratchDirectory . DIRECTORY_SEPARATOR . "worker_{$token}.json";

        $command = [
            $this->phpBinary,
            $this->workerScript,
            '--env=' . $this->envPath,
            '--courseid=' . $job['courseid'],
            '--destination=' . $job['destination'],
            '--hasgroups=' . ($job['hasgroups'] ? '1' : '0'),
            '--result=' . $resultFile,
        ];
        $process = proc_open(
            $command,
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $outputFile, 'w'],
                2 => ['file', $outputFile, 'a'],
            ],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException("No se pudo iniciar el proceso del curso {$job['courseid']}.");
        }

        $this->running[(int) $job['courseid']] = [
            'job' => $job,
            'process' => $process,
            'started' => microtime(true),
            'output' => $outputFile,
            'result' => $resultFile,
            'terminated' => null,
        ];
    }

    /**
     * Waits until at least one worker ends and returns the finished ones.
     *
     * @return list<array{job:array<string, mixed>, exitcode:int, result:array<string, mixed>|null, output:string, timedout:bool, seconds:float}>
     */
    public function waitForAny(): array
    {
        while (true) {
            $finished = [];
            foreach ($this->running as $courseId => &$worker) {
                $status = proc_get_status($worker['process']);
                if ($status['running']) {
                    $this->enforceTimeout($worker, (int) $status['pid']);
                    continue;
                }
                // proc_get_status() reports the real exit code only once, here.
                $exitCode = (int) $status['exitcode'];
                if ($status['signaled']) {
                    $exitCode = 128 + (int) $status['termsig'];
                }
                proc_close($worker['process']);
                $finished[] = $this->collect($worker, $exitCode);
                unset($this->running[$courseId]);
            }
            unset($worker);

            if ($finished !== []) {
                return $finished;
            }
            usleep(200000);
        }
    }

    /** @param array{job:array<string, mixed>, process:resource, started:float, output:string, result:string, terminated:float|null} $worker */
    private function enforceTimeout(array &$worker, int $pid): void
    {
        if ($this->timeoutSeconds <= 0) {
            return;
        }
        $now = microtime(true);
        if ($worker['terminated'] === null && $now - $worker['started'] > $this->timeoutSeconds) {
            $worker['terminated'] = $now;
            proc_terminate($worker['process'], 15);
        } elseif ($worker['terminated'] !== null && $now - $worker['terminated'] > 30) {
            proc_terminate($worker['process'], 9);
            if (function_exists('posix_kill')) {
                posix_kill($pid, 9);
            }
        }
    }

    /**
     * @param array{job:array<string, mixed>, process:resource, started:float, output:string, result:string, terminated:float|null} $worker
     * @return array{job:array<string, mixed>, exitcode:int, result:array<string, mixed>|null, output:string, timedout:bool, seconds:float}
     */
    private function collect(array $worker, int $exitCode): array
    {
        $result = null;
        if (is_file($worker['result'])) {
            $decoded = json_decode((string) file_get_contents($worker['result']), true);
            $result = is_array($decoded) ? $decoded : null;
            @unlink($worker['result']);
        }

        $output = '';
        if (is_file($worker['output'])) {
            $size = (int) filesize($worker['output']);
            $handle = fopen($worker['output'], 'rb');
            if ($handle !== false) {
                // Keep only the tail: enough to explain a fatal error.
                if ($size > 4000) {
                    fseek($handle, -4000, SEEK_END);
                }
                $output = trim((string) stream_get_contents($handle));
                fclose($handle);
            }
            @unlink($worker['output']);
        }

        return [
            'job' => $worker['job'],
            'exitcode' => $exitCode,
            'result' => $result,
            'output' => $output,
            'timedout' => $worker['terminated'] !== null,
            'seconds' => microtime(true) - $worker['started'],
        ];
    }
}
