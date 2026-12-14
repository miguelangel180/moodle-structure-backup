<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;

final class RunLock
{
    /** @var resource|null */
    private $handle = null;

    public function acquire(string $backupRoot): void
    {
        $path = $backupRoot . DIRECTORY_SEPARATOR . '.moodle_structure_backup.lock';
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new RuntimeException("No se puede abrir el archivo de bloqueo: {$path}");
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('Ya existe otro proceso de respaldo ejecutándose.');
        }
        ftruncate($handle, 0);
        fwrite($handle, (string) getmypid());
        fflush($handle);
        $this->handle = $handle;
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
