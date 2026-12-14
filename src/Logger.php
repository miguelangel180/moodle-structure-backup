<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

interface Logger
{
    /** @param array<string, scalar|null> $context */
    public function info(string $message, array $context = []): void;

    /** @param array<string, scalar|null> $context */
    public function warning(string $message, array $context = []): void;

    /** @param array<string, scalar|null> $context */
    public function error(string $message, array $context = []): void;
}
