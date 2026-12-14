<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use Throwable;

/**
 * Decides whether a course changed since its last successful backup (--only-modified).
 *
 * A course counts as modified when any of these is true:
 * - course.timemodified or course.cacherev (rebuilt on any change of sections or activities)
 *   is later than the last backup;
 * - a log store records a create/update/delete event in the course that is not a student
 *   action (edulevel "participating"), the same idea as Moodle's "skip unmodified courses"
 *   in automated backups, without student activity, which a backup with users=0 never contains.
 *
 * When in doubt (no log store, a query error) the course is treated as modified.
 */
final class ChangeDetector
{
    /** @var list<\core\log\sql_reader>|null */
    private ?array $readers = null;

    public function __construct(private \moodle_database $database, private Logger $logger)
    {
    }

    public function isModifiedSince(int $courseId, int $since): bool
    {
        try {
            $course = $this->database->get_record('course', ['id' => $courseId], 'id, timemodified, cacherev');
            if (!$course) {
                return true;
            }
            if ((int) $course->timemodified >= $since || (int) $course->cacherev >= $since) {
                return true;
            }

            $readers = $this->readers();
            if ($readers === []) {
                return true;
            }
            foreach ($readers as $reader) {
                $where = "courseid = :courseid AND timecreated >= :since AND crud <> 'r'
                          AND edulevel <> :participating AND eventname <> :backupevent";
                $params = [
                    'courseid' => $courseId,
                    'since' => $since,
                    'participating' => \core\event\base::LEVEL_PARTICIPATING,
                    'backupevent' => '\\core\\event\\course_backup_created',
                ];
                if ($reader->get_events_select_exists($where, $params)) {
                    return true;
                }
            }

            return false;
        } catch (Throwable $exception) {
            $this->logger->warning('No se pudo comprobar si el curso cambió; se respaldará.', [
                'courseid' => $courseId,
                'error' => $exception->getMessage(),
            ]);
            return true;
        }
    }

    /** @return list<\core\log\sql_reader> */
    private function readers(): array
    {
        if ($this->readers === null) {
            $this->readers = array_values(get_log_manager()->get_readers('core\log\sql_reader'));
            if ($this->readers === []) {
                $this->logger->warning(
                    'No hay un almacén de registros (logstore) activo; --only-modified respaldará todos los cursos.'
                );
            }
        }

        return $this->readers;
    }
}
