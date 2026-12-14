<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;

final class LogWriter implements Logger
{
    /** @var resource */
    private $handle;

    public function __construct(private string $path)
    {
        $handle = fopen($path, 'ab');
        if ($handle === false) {
            throw new RuntimeException("No se puede crear el log: {$path}");
        }
        $this->handle = $handle;
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @param array<string, scalar|null> $context */
    public function info(string $message, array $context = []): void
    {
        $this->writeLine('INFO', $message, $context);
    }

    /** @param array<string, scalar|null> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->writeLine('WARN', $message, $context);
    }

    /** @param array<string, scalar|null> $context */
    public function error(string $message, array $context = []): void
    {
        $this->writeLine('ERROR', $message, $context);
    }

    /**
     * Writes an entry produced by a worker process.
     *
     * @param array<string, scalar|null> $context
     */
    public function write(string $level, string $message, array $context = []): void
    {
        $level = in_array($level, ['INFO', 'WARN', 'ERROR'], true) ? $level : 'INFO';
        $this->writeLine($level, $message, $context);
    }

    public function separator(string $title): void
    {
        $this->writeLine('INFO', str_repeat('=', 16) . " {$title} " . str_repeat('=', 16));
    }

    /** @param array<string, scalar|null> $context */
    private function writeLine(string $level, string $message, array $context = []): void
    {
        $suffix = '';
        if ($context !== []) {
            $parts = [];
            foreach ($context as $key => $value) {
                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                } elseif ($value === null) {
                    $value = 'null';
                }
                $parts[] = $key . '=' . str_replace(["\r", "\n"], ' ', (string) $value);
            }
            $suffix = ' | ' . implode(' | ', $parts);
        }

        $line = sprintf("[%s] %-5s %s%s\n", date('Y-m-d H:i:s'), $level, $message, $suffix);
        fwrite($this->handle, $line);
        fflush($this->handle);
        echo $line;
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }
}
