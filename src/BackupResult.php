<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

final class BackupResult
{
    /**
     * @param array<string, int|string|bool> $effectiveSettings
     * @param array{sha256:string, entries:int, activities:int, sections:int, questions:int, level:string}|null $verification
     */
    public function __construct(
        public string $path,
        public int $bytes,
        public float $durationSeconds,
        public array $effectiveSettings,
        public string $sha256 = '',
        public ?array $verification = null
    ) {
    }
}
