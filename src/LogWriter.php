<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;

final class LogWriter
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
        $this->write('INFO', $message, $context);
    }

    /** @param array<string, scalar|null> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->write('WARN', $message, $context);
    }

    /** @param array<string, scalar|null> $context */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    public function separator(string $title): void
    {
        $this->write('INFO', str_repeat('=', 16) . " {$title} " . str_repeat('=', 16));
    }

    /** @param array<string, scalar|null> $context */
    private function write(string $level, string $message, array $context = []): void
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
