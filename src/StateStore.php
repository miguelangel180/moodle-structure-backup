<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;

/**
 * Persistent state kept in BACKUP_ROOT/STATE_SUBDIRECTORY/estado.json.
 *
 * - courses: last successful backup of each course (time, file, bytes, hash). Used by
 *   --only-modified and to process the largest courses first.
 * - run: the current or last run and the courses it finished. Used by --resume.
 *
 * Only the parent process writes this file, and always atomically (temporary file + rename).
 */
final class StateStore
{
    private const VERSION = 1;

    /** @var array{version:int, courses:array<string, array<string, mixed>>, run:array<string, mixed>|null} */
    private array $data;

    private function __construct(private string $path, private int $fileMode)
    {
        $this->data = ['version' => self::VERSION, 'courses' => [], 'run' => null];
    }

    public static function open(string $directory, int $fileMode): self
    {
        $store = new self($directory . DIRECTORY_SEPARATOR . 'estado.json', $fileMode);
        if (is_file($store->path)) {
            $raw = file_get_contents($store->path);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($decoded) || !isset($decoded['courses']) || !is_array($decoded['courses'])) {
                throw new RuntimeException(
                    "El archivo de estado está dañado: {$store->path}. Renómbralo para empezar de cero."
                );
            }
            $store->data['courses'] = $decoded['courses'];
            $store->data['run'] = isset($decoded['run']) && is_array($decoded['run']) ? $decoded['run'] : null;
        }

        return $store;
    }

    /** @return array<string, mixed>|null */
    public function lastSuccess(int $courseId): ?array
    {
        $entry = $this->data['courses'][(string) $courseId] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /**
     * Course ids finished by the previous run when it had the same scope. After an
     * interrupted run these are the courses already done; after a run with failures,
     * --resume therefore repeats only the failed and unprocessed courses.
     *
     * @return array<int, true>|null null when there is nothing to resume.
     */
    public function resumableCourses(?int $categoryId): ?array
    {
        $run = $this->data['run'];
        if (!is_array($run)) {
            return null;
        }
        if (($run['categoryid'] ?? null) !== $categoryId) {
            return null;
        }
        $done = [];
        foreach ((array) ($run['done'] ?? []) as $courseId) {
            $done[(int) $courseId] = true;
        }

        return $done;
    }

    /** @return array<string, mixed>|null */
    public function previousRun(): ?array
    {
        return $this->data['run'];
    }

    /** @param array<int, true> $alreadyDone */
    public function beginRun(string $runId, ?int $categoryId, array $alreadyDone, string $directory = ''): void
    {
        $this->data['run'] = [
            'id' => $runId,
            'directory' => $directory,
            'categoryid' => $categoryId,
            'started' => time(),
            'finished' => false,
            'done' => array_map('intval', array_keys($alreadyDone)),
        ];
        $this->save();
    }

    public function recordSuccess(int $courseId, int $startedAt, string $file, int $bytes, string $sha256): void
    {
        $this->data['courses'][(string) $courseId] = [
            'time' => $startedAt,
            'file' => $file,
            'bytes' => $bytes,
            'sha256' => $sha256,
        ];
        $this->markDone($courseId);
    }

    /** A course skipped because it did not change also counts as done for --resume. */
    public function markDone(int $courseId): void
    {
        if (is_array($this->data['run'])) {
            $this->data['run']['done'][] = $courseId;
            $this->data['run']['done'] = array_values(array_unique($this->data['run']['done']));
        }
        $this->save();
    }

    public function finishRun(): void
    {
        if (is_array($this->data['run'])) {
            $this->data['run']['finished'] = true;
            $this->data['run']['ended'] = time();
        }
        $this->save();
    }

    private function save(): void
    {
        $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('No se pudo serializar el estado.');
        }
        $temporary = $this->path . '.tmp';
        if (file_put_contents($temporary, $json, LOCK_EX) === false || !rename($temporary, $this->path)) {
            throw new RuntimeException("No se pudo guardar el estado en: {$this->path}");
        }
        @chmod($this->path, $this->fileMode);
    }
}
