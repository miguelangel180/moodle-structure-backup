<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

/**
 * Logger used inside a worker process: keeps the messages so the parent process
 * can copy them to the run log in order, without two processes writing one file.
 */
final class BufferLogger implements Logger
{
    /** @var list<array{level:string, message:string, context:array<string, scalar|null>}> */
    private array $entries = [];

    public function info(string $message, array $context = []): void
    {
        $this->entries[] = ['level' => 'INFO', 'message' => $message, 'context' => $context];
    }

    public function warning(string $message, array $context = []): void
    {
        $this->entries[] = ['level' => 'WARN', 'message' => $message, 'context' => $context];
    }

    public function error(string $message, array $context = []): void
    {
        $this->entries[] = ['level' => 'ERROR', 'message' => $message, 'context' => $context];
    }

    /** @return list<array{level:string, message:string, context:array<string, scalar|null>}> */
    public function entries(): array
    {
        return $this->entries;
    }
}
