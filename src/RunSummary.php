<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

final class RunSummary
{
    private int $selected = 0;
    private int $succeeded = 0;
    private int $failed = 0;
    private int $simulated = 0;
    private int $skipped = 0;
    private int $retried = 0;
    private int $totalBytes = 0;

    /** @var array<string, array{planned:int, succeeded:int, failed:int, bytes:int}> */
    private array $directories = [];

    public function setSelected(int $selected): void
    {
        $this->selected = $selected;
    }

    public function addPlanned(string $relativeDirectory): void
    {
        $this->ensureDirectory($relativeDirectory);
        $this->directories[$relativeDirectory]['planned']++;
        $this->simulated++;
    }

    public function addSuccess(string $relativeDirectory, int $bytes): void
    {
        $this->ensureDirectory($relativeDirectory);
        $this->directories[$relativeDirectory]['planned']++;
        $this->directories[$relativeDirectory]['succeeded']++;
        $this->directories[$relativeDirectory]['bytes'] += $bytes;
        $this->succeeded++;
        $this->totalBytes += $bytes;
    }

    public function addFailure(string $relativeDirectory): void
    {
        $this->ensureDirectory($relativeDirectory);
        $this->directories[$relativeDirectory]['planned']++;
        $this->directories[$relativeDirectory]['failed']++;
        $this->failed++;
    }

    /** A course not backed up in this run because it was unchanged or already done. */
    public function addSkipped(): void
    {
        $this->skipped++;
    }

    public function addRetry(): void
    {
        $this->retried++;
    }

    public function failures(): int
    {
        return $this->failed;
    }

    public function writeTo(LogWriter $logger, float $durationSeconds, bool $dryRun): void
    {
        $logger->separator('RESUMEN POR DIRECTORIO');
        ksort($this->directories, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($this->directories as $directory => $stats) {
            $logger->info($dryRun ? 'Directorio simulado' : 'Directorio procesado', [
                'directory' => $directory,
                'planned' => $stats['planned'],
                'success' => $stats['succeeded'],
                'failed' => $stats['failed'],
                'bytes' => $stats['bytes'],
            ]);
        }

        $logger->separator('RESUMEN GLOBAL');
        $notProcessed = max(
            0,
            $this->selected - $this->succeeded - $this->failed - $this->simulated - $this->skipped
        );
        $logger->info('Totales de la ejecución', [
            'selected' => $this->selected,
            'success' => $this->succeeded,
            'failed' => $this->failed,
            'simulated' => $this->simulated,
            'skipped' => $this->skipped,
            'retries' => $this->retried,
            'not_processed' => $notProcessed,
            'bytes' => $this->totalBytes,
            'duration_seconds' => round($durationSeconds, 2),
        ]);
    }

    private function ensureDirectory(string $relativeDirectory): void
    {
        if (!isset($this->directories[$relativeDirectory])) {
            $this->directories[$relativeDirectory] = [
                'planned' => 0,
                'succeeded' => 0,
                'failed' => 0,
                'bytes' => 0,
            ];
        }
    }
}
