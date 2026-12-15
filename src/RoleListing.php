<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

/**
 * Companion of the course listing: one row per person and role in each course
 * (ROLE_LISTING_ROLES), so the course listing keeps exactly one row per course.
 */
final class RoleListing
{
    private const HEADER = [
        'id_curso', 'nombre_corto', 'nombre_completo', 'periodo_academico', 'carrera', 'semestre',
        'rol', 'rol_nombre', 'cedula', 'nombres', 'correo', 'estado_curso', 'archivo',
    ];

    /**
     * @param list<\stdClass> $courses
     */
    public static function write(
        string $path,
        array $courses,
        CourseMetadata $metadata,
        CourseListing $courseListing,
        string $delimiter,
        int $fileMode
    ): int {
        $rows = [];
        foreach ($courses as $course) {
            $courseId = (int) $course->id;
            $courseRow = $courseListing->row($courseId);
            foreach ($metadata->roleAssignments($courseId) as $assignment) {
                $rows[] = [
                    (string) $courseId,
                    (string) $course->shortname,
                    (string) $course->fullname,
                    (string) ($courseRow['period'] ?? ''),
                    (string) ($courseRow['career'] ?? ''),
                    (string) ($courseRow['semester'] ?? ''),
                    $assignment['role'],
                    $assignment['rolename'],
                    $assignment['id'],
                    $assignment['name'],
                    $assignment['email'],
                    (string) ($courseRow['estado'] ?? ''),
                    (string) ($courseRow['file'] ?? ''),
                ];
            }
        }
        CsvWriter::write($path, self::HEADER, $rows, $delimiter, $fileMode);

        return count($rows);
    }
}
