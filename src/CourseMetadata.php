<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use Throwable;

/**
 * Loads, with a few bulk queries, the data shown in the course listing and the
 * per-course facts the run needs (groups), instead of one query per course.
 */
final class CourseMetadata
{
    /** @var array<int, string> */
    private array $semesters = [];

    /** @var array<int, list<array{id:string, name:string, email:string}>> */
    private array $teachers = [];

    /** @var array<int, true> */
    private array $coursesWithGroups = [];

    /** @var array<int, string> */
    private array $categoryPaths = [];

    /**
     * @param array<int, \stdClass> $categories
     * @param list<string> $teacherRoles
     */
    public function __construct(
        private \moodle_database $database,
        private array $categories,
        private array $teacherRoles,
        private string $teacherIdField,
        private string $semesterSource,
        private Logger $logger,
        private bool $excludeSiteAdmins = true
    ) {
    }

    /** @param list<\stdClass> $courses */
    public function load(array $courses): void
    {
        $courseIds = array_map(static fn (\stdClass $course): int => (int) $course->id, $courses);
        if ($courseIds === []) {
            return;
        }

        foreach (array_chunk($courseIds, 500) as $chunk) {
            [$inSql, $params] = $this->database->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'c');
            foreach ($this->database->get_fieldset_select('groups', 'DISTINCT courseid', "courseid {$inSql}", $params)
                as $courseId) {
                $this->coursesWithGroups[(int) $courseId] = true;
            }
            $this->loadTeachers($chunk);
        }

        $this->loadSemesters($courses);
    }

    public function hasGroups(int $courseId): bool
    {
        return isset($this->coursesWithGroups[$courseId]);
    }

    public function semester(int $courseId): string
    {
        return $this->semesters[$courseId] ?? '';
    }

    /** @return list<array{id:string, name:string, email:string}> */
    public function teachers(int $courseId): array
    {
        return $this->teachers[$courseId] ?? [];
    }

    /** Category names from the top level down, e.g. "Facultad / Carrera / Semestre". */
    public function categoryPath(int $categoryId): string
    {
        if (isset($this->categoryPaths[$categoryId])) {
            return $this->categoryPaths[$categoryId];
        }
        $names = [];
        foreach ($this->categoryIds($categoryId) as $id) {
            $names[] = trim((string) $this->categories[$id]->name);
        }

        return $this->categoryPaths[$categoryId] = implode(' / ', $names);
    }

    private bool $profileFieldChecked = false;

    /** @param list<int> $courseIds */
    private function loadTeachers(array $courseIds): void
    {
        if (!$this->profileFieldChecked && str_starts_with($this->teacherIdField, 'profile_field:')) {
            $this->profileFieldChecked = true;
            $shortname = substr($this->teacherIdField, strlen('profile_field:'));
            if (!$this->database->record_exists('user_info_field', ['shortname' => $shortname])) {
                $this->logger->warning('No existe el campo de perfil indicado para la cédula; la columna quedará vacía.', [
                    'teacher_id_field' => $this->teacherIdField,
                ]);
            }
        }

        [$roleSql, $roleParams] = $this->database->get_in_or_equal($this->teacherRoles, SQL_PARAMS_NAMED, 'r');
        [$courseSql, $courseParams] = $this->database->get_in_or_equal($courseIds, SQL_PARAMS_NAMED, 'c');

        $nameFields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $idSelect = '';
        $idJoin = '';
        $idParams = [];
        if (str_starts_with($this->teacherIdField, 'profile_field:')) {
            $idSelect = ', uid.data AS teacheridvalue';
            $idJoin = 'LEFT JOIN {user_info_field} uif ON uif.shortname = :profilefield
                       LEFT JOIN {user_info_data} uid ON uid.fieldid = uif.id AND uid.userid = u.id';
            $idParams['profilefield'] = substr($this->teacherIdField, strlen('profile_field:'));
        } else {
            $idSelect = ', u.' . $this->teacherIdField . ' AS teacheridvalue';
        }

        $sql = "SELECT ra.id AS raid, ctx.instanceid AS courseid, u.id AS userid, u.email, {$nameFields}
                       {$idSelect}
                  FROM {role_assignments} ra
                  JOIN {role} r ON r.id = ra.roleid
                  JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :contextlevel
                  JOIN {user} u ON u.id = ra.userid AND u.deleted = 0
                  {$idJoin}
                 WHERE r.shortname {$roleSql} AND ctx.instanceid {$courseSql}
              ORDER BY ctx.instanceid, u.lastname, u.firstname, u.id";
        $params = array_merge(['contextlevel' => CONTEXT_COURSE], $roleParams, $courseParams, $idParams);

        $seen = [];
        $siteAdmins = [];
        if ($this->excludeSiteAdmins) {
            global $CFG;
            foreach (explode(',', (string) ($CFG->siteadmins ?? '')) as $adminId) {
                $siteAdmins[(int) $adminId] = true;
            }
        }
        $records = $this->database->get_recordset_sql($sql, $params);
        try {
            foreach ($records as $record) {
                $courseId = (int) $record->courseid;
                $key = $courseId . ':' . (int) $record->userid;
                if (isset($seen[$key]) || isset($siteAdmins[(int) $record->userid])) {
                    continue;
                }
                $seen[$key] = true;
                $this->teachers[$courseId][] = [
                    'id' => trim((string) ($record->teacheridvalue ?? '')),
                    'name' => trim(fullname($record)),
                    'email' => trim((string) $record->email),
                ];
            }
        } finally {
            $records->close();
        }
    }

    /** @param list<\stdClass> $courses */
    private function loadSemesters(array $courses): void
    {
        [$source, $argument] = array_pad(explode(':', $this->semesterSource, 2), 2, '');

        switch ($source) {
            case 'none':
                return;
            case 'category':
                foreach ($courses as $course) {
                    $this->semesters[(int) $course->id] = trim((string) $this->categories[(int) $course->category]->name);
                }
                return;
            case 'category_level':
                $level = (int) $argument;
                foreach ($courses as $course) {
                    $ids = $this->categoryIds((int) $course->category);
                    $id = $ids[$level - 1] ?? null;
                    $this->semesters[(int) $course->id] = $id !== null ? trim((string) $this->categories[$id]->name) : '';
                }
                return;
            case 'shortname_regex':
                foreach ($courses as $course) {
                    $matches = [];
                    $value = '';
                    if (preg_match($argument, (string) $course->shortname, $matches)) {
                        $value = $matches[1] ?? $matches[0];
                    }
                    $this->semesters[(int) $course->id] = trim((string) $value);
                }
                return;
            case 'customfield':
                $this->loadSemesterFromCustomField($courses, $argument);
                return;
        }
    }

    /** @param list<\stdClass> $courses */
    private function loadSemesterFromCustomField(array $courses, string $shortname): void
    {
        try {
            $handler = \core_course\customfield\course_handler::create();
            $fieldExists = false;
            foreach ($handler->get_fields() as $field) {
                if ($field->get('shortname') === $shortname) {
                    $fieldExists = true;
                }
            }
            if (!$fieldExists) {
                $this->logger->warning('No existe el campo personalizado de curso para el semestre; la columna quedará vacía.', [
                    'semester_source' => $this->semesterSource,
                ]);
                return;
            }

            $ids = array_map(static fn (\stdClass $course): int => (int) $course->id, $courses);
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach ($handler->get_instances_data($chunk, true) as $courseId => $fields) {
                    foreach ($fields as $data) {
                        if ($data->get_field()->get('shortname') !== $shortname) {
                            continue;
                        }
                        $value = $data->export_value();
                        $this->semesters[(int) $courseId] = trim(html_entity_decode(
                            strip_tags((string) $value),
                            ENT_QUOTES | ENT_HTML5,
                            'UTF-8'
                        ));
                    }
                }
            }
        } catch (Throwable $exception) {
            $this->logger->warning('No se pudo leer el semestre desde el campo personalizado.', [
                'semester_source' => $this->semesterSource,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /** @return list<int> */
    private function categoryIds(int $categoryId): array
    {
        if (!isset($this->categories[$categoryId])) {
            return [];
        }

        return array_values(array_filter(
            array_map('intval', explode('/', trim((string) $this->categories[$categoryId]->path, '/'))),
            fn (int $id): bool => $id > 0 && isset($this->categories[$id])
        ));
    }
}
