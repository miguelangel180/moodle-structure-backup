<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

final class BackupResult
{
    /** @param array<string, int|string|bool> $effectiveSettings */
    public function __construct(
        public string $path,
        public int $bytes,
        public float $durationSeconds,
        public array $effectiveSettings
    ) {
    }
}
