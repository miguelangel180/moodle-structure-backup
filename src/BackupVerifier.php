<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;
use Throwable;

/**
 * Checks a finished .mbz before it is published in BACKUP_ROOT.
 *
 * - The copied file is byte-identical to the one Moodle produced (SHA-1 of Moodle's file pool).
 * - The archive can be read with Moodle's own packer (zip or tgz).
 * - moodle_backup.xml belongs to the expected course and declares users=0.
 * - questions.xml is counted, so the caller can compare it with the course's question banks.
 * - VERIFY_LEVEL=full: every file in the archive is extracted, as a restore would do.
 */
final class BackupVerifier
{
    public const LEVEL_BASIC = 'basic';
    public const LEVEL_FULL = 'full';

    public function __construct(
        private string $level,
        private string $scratchRoot,
        private Logger $logger
    ) {
    }

    /**
     * @return array{sha256:string, entries:int, activities:int, sections:int, questions:int, level:string}
     */
    public function verify(string $archivePath, int $courseId, string $expectedSha1): array
    {
        [$sha1, $sha256] = $this->hashFile($archivePath);
        if ($expectedSha1 !== '' && !hash_equals($expectedSha1, $sha1)) {
            throw new RuntimeException(
                'Verificación fallida: la copia no coincide con el archivo generado por Moodle (SHA-1 distinto).'
            );
        }

        $packer = get_file_packer('application/vnd.moodle.backup');
        $listing = $packer->list_files($archivePath);
        if (!is_array($listing) || $listing === []) {
            throw new RuntimeException('Verificación fallida: el archivo .mbz no se puede leer o está vacío.');
        }
        $entries = 0;
        $hasManifest = false;
        foreach ($listing as $info) {
            if (empty($info->is_directory)) {
                $entries++;
            }
            if (($info->pathname ?? '') === 'moodle_backup.xml') {
                $hasManifest = true;
            }
        }
        if (!$hasManifest) {
            throw new RuntimeException('Verificación fallida: el .mbz no contiene moodle_backup.xml.');
        }

        $scratch = $this->makeScratchDirectory($courseId);
        try {
            $onlyFiles = $this->level === self::LEVEL_FULL ? null : ['moodle_backup.xml', 'questions.xml'];
            $extracted = $packer->extract_to_pathname($archivePath, $scratch, $onlyFiles);
            if (!is_array($extracted)) {
                throw new RuntimeException('Verificación fallida: Moodle no pudo extraer el .mbz.');
            }
            foreach ($extracted as $name => $status) {
                if ($status !== true) {
                    throw new RuntimeException(
                        "Verificación fallida: no se pudo extraer {$name} del .mbz: " . (string) $status
                    );
                }
            }

            $manifest = $this->readManifest($scratch . '/moodle_backup.xml', $courseId);
            $questions = $this->countQuestions($scratch . '/questions.xml');

            return [
                'sha256' => $sha256,
                'entries' => $entries,
                'activities' => $manifest['activities'],
                'sections' => $manifest['sections'],
                'questions' => $questions,
                'level' => $this->level,
            ];
        } finally {
            $this->removeDirectory($scratch);
        }
    }

    /** @return array{0:string, 1:string} SHA-1 and SHA-256 computed in a single read. */
    private function hashFile(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Verificación fallida: no se puede leer {$path}.");
        }
        $sha1 = hash_init('sha1');
        $sha256 = hash_init('sha256');
        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 8 * 1024 * 1024);
                if ($chunk === false) {
                    throw new RuntimeException("Verificación fallida: error de lectura en {$path}.");
                }
                hash_update($sha1, $chunk);
                hash_update($sha256, $chunk);
            }
        } finally {
            fclose($handle);
        }

        return [hash_final($sha1), hash_final($sha256)];
    }

    /** @return array{activities:int, sections:int} */
    private function readManifest(string $path, int $courseId): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('Verificación fallida: moodle_backup.xml no se extrajo.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_file($path, 'SimpleXMLElement', LIBXML_NONET);
        } finally {
            libxml_use_internal_errors($previous);
        }
        if ($xml === false || !isset($xml->information)) {
            throw new RuntimeException('Verificación fallida: moodle_backup.xml no es un XML válido.');
        }

        $info = $xml->information;
        if ((int) $info->original_course_id !== $courseId) {
            throw new RuntimeException(sprintf(
                'Verificación fallida: el .mbz pertenece al curso %d y se esperaba el curso %d.',
                (int) $info->original_course_id,
                $courseId
            ));
        }
        $type = (string) ($info->details->detail->type ?? '');
        if ($type !== 'course') {
            throw new RuntimeException("Verificación fallida: el tipo de respaldo es '{$type}', no 'course'.");
        }

        $users = null;
        foreach ($info->settings->setting ?? [] as $setting) {
            if ((string) $setting->level === 'root' && (string) $setting->name === 'users') {
                $users = (string) $setting->value;
            }
        }
        if ($users !== '0') {
            throw new RuntimeException(
                'Verificación fallida: moodle_backup.xml no declara users=0; el archivo se descarta.'
            );
        }

        return [
            'activities' => isset($info->contents->activities)
                ? count($info->contents->activities->activity) : 0,
            'sections' => isset($info->contents->sections)
                ? count($info->contents->sections->section) : 0,
        ];
    }

    /** Question bank entries in questions.xml, read as a stream because the file can be large. */
    private function countQuestions(string $path): int
    {
        if (!is_file($path)) {
            return 0;
        }
        $reader = new \XMLReader();
        if (!$reader->open($path, null, LIBXML_NONET)) {
            throw new RuntimeException('Verificación fallida: no se puede leer questions.xml.');
        }
        $count = 0;
        $previous = libxml_use_internal_errors(true);
        try {
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::ELEMENT && $reader->name === 'question_bank_entry') {
                    $count++;
                }
            }
            if (libxml_get_errors() !== []) {
                throw new RuntimeException('Verificación fallida: questions.xml no es un XML válido.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $reader->close();
        }

        return $count;
    }

    private function makeScratchDirectory(int $courseId): string
    {
        $path = $this->scratchRoot . DIRECTORY_SEPARATOR . 'verify_' . $courseId . '_' . getmypid() . '_' .
            bin2hex(random_bytes(4));
        if (!mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException("No se pudo crear el directorio temporal de verificación: {$path}");
        }

        return $path;
    }

    private function removeDirectory(string $path): void
    {
        try {
            if (function_exists('fulldelete')) {
                fulldelete($path);
                return;
            }
        } catch (Throwable $exception) {
            $this->logger->warning('No se pudo borrar el directorio temporal de verificación.', [
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
