<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

/**
 * General list of the run's courses: one row per course with its category, period, career, semester,
 * teachers, backup file, size, SHA-256 and verification result.
 *
 * UTF-8 with BOM and ";" by default, so Excel in Spanish opens it with accents and columns.
 * Several teachers of one course are joined with " | " in the same order in each teacher column.
 */
final class CourseListing
{
    public const STATUS_OK = 'RESPALDADO';
    public const STATUS_UNCHANGED = 'SIN_CAMBIOS';
    public const STATUS_RESUMED = 'YA_RESPALDADO';
    public const STATUS_FAILED = 'FALLIDO';
    public const STATUS_SIMULATED = 'SIMULADO';
    public const STATUS_NOT_PROCESSED = 'NO_PROCESADO';

    private const COLUMNS = [
        'estado' => 'estado',
        'courseid' => 'id_curso',
        'shortname' => 'nombre_corto',
        'fullname' => 'nombre_completo',
        'category' => 'categoria',
        'period' => 'periodo_academico',
        'career' => 'carrera',
        'semester' => 'semestre',
        'visible' => 'visible',
        'teacher_ids' => 'profesor_cedula',
        'teacher_names' => 'profesor_nombres',
        'teacher_emails' => 'profesor_correo',
        'file' => 'archivo',
        'bytes' => 'tamano_bytes',
        'sha256' => 'sha256',
        'verification' => 'verificacion',
        'activities' => 'actividades',
        'questions' => 'preguntas',
        'duration' => 'duracion_segundos',
        'detail' => 'detalle',
    ];

    /** @var array<int, array<string, string>> */
    private array $rows = [];

    public function __construct(private string $backupRoot, private string $delimiter)
    {
    }

    /** @param list<array{id:string, name:string, email:string}> $teachers */
    public function addCourse(
        \stdClass $course,
        string $categoryPath,
        string $period,
        string $career,
        string $semester,
        array $teachers
    ): void
    {
        $this->rows[(int) $course->id] = [
            'estado' => self::STATUS_NOT_PROCESSED,
            'courseid' => (string) $course->id,
            'shortname' => (string) $course->shortname,
            'fullname' => (string) $course->fullname,
            'category' => $categoryPath,
            'period' => $period,
            'career' => $career,
            'semester' => $semester,
            'visible' => (bool) $course->visible ? 'si' : 'no',
            'teacher_ids' => implode(' | ', array_column($teachers, 'id')),
            'teacher_names' => implode(' | ', array_column($teachers, 'name')),
            'teacher_emails' => implode(' | ', array_column($teachers, 'email')),
            'file' => '',
            'bytes' => '',
            'sha256' => '',
            'verification' => '',
            'activities' => '',
            'questions' => '',
            'duration' => '',
            'detail' => '',
        ];
    }

    /** @param array<string, string|int|float|null> $values keys from COLUMNS */
    public function update(int $courseId, string $status, array $values = []): void
    {
        if (!isset($this->rows[$courseId])) {
            return;
        }
        $this->rows[$courseId]['estado'] = $status;
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, self::COLUMNS)) {
                continue;
            }
            if ($key === 'file' && is_string($value)) {
                $value = $this->relative($value);
            }
            $this->rows[$courseId][$key] = $value === null ? '' : (string) $value;
        }
    }

    public function write(string $path, int $fileMode): void
    {
        CsvWriter::write(
            $path,
            array_values(self::COLUMNS),
            array_map(static fn (array $row): array => array_values($row), array_values($this->rows)),
            $this->delimiter,
            $fileMode
        );
    }

    /** The course's row, for other listings (file, status, category columns). */
    public function row(int $courseId): array
    {
        return $this->rows[$courseId] ?? [];
    }

    /** @return array<string, int> counts per status */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->rows as $row) {
            $counts[$row['estado']] = ($counts[$row['estado']] ?? 0) + 1;
        }

        return $counts;
    }

    private function relative(string $path): string
    {
        $prefix = rtrim($this->backupRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
    }
}
