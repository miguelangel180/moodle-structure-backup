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
    /** @var array<string, array<int, string>> values per field: period, career, semester */
    private array $values = [];

    /** @var array<int, list<array{id:string, name:string, email:string}>> */
    private array $teachers = [];

    /** @var array<int, list<array{role:string, rolename:string, id:string, name:string, email:string}>> */
    private array $roleAssignments = [];

    /** @var array<int, true> */
    private array $coursesWithGroups = [];

    /** @var array<int, string> */
    private array $categoryPaths = [];

    /**
     * @param array<int, \stdClass> $categories
     * @param list<string> $teacherRoles
     * @param list<string> $listingRoles roles written to the roles listing
     * @param array<string, string> $sources field => source, e.g. ['semester' => 'category_level:3']
     */
    public function __construct(
        private \moodle_database $database,
        private array $categories,
        private array $teacherRoles,
        private string $teacherIdField,
        private array $sources,
        private Logger $logger,
        private bool $excludeSiteAdmins = true,
        private array $listingRoles = []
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

        foreach ($this->sources as $field => $source) {
            $this->values[$field] = $this->resolve($courses, $source);
        }
    }

    public function hasGroups(int $courseId): bool
    {
        return isset($this->coursesWithGroups[$courseId]);
    }

    /** Value of a listing field (period, career, semester) for a course. */
    public function value(string $field, int $courseId): string
    {
        return $this->values[$field][$courseId] ?? '';
    }

    /** @return list<array{id:string, name:string, email:string}> */
    public function teachers(int $courseId): array
    {
        return $this->teachers[$courseId] ?? [];
    }

    /**
     * People with one of the listing roles in the course, one entry per person and role.
     *
     * @return list<array{role:string, rolename:string, id:string, name:string, email:string}>
     */
    public function roleAssignments(int $courseId): array
    {
        return $this->roleAssignments[$courseId] ?? [];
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

        $roles = array_values(array_unique(array_merge($this->teacherRoles, $this->listingRoles)));
        [$roleSql, $roleParams] = $this->database->get_in_or_equal($roles, SQL_PARAMS_NAMED, 'r');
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

        $sql = "SELECT ra.id AS raid, ctx.instanceid AS courseid, u.id AS userid, u.email, {$nameFields},
                       r.id AS roleid, r.shortname AS roleshortname, r.name AS rolename, r.sortorder AS rolesortorder
                       {$idSelect}
                  FROM {role_assignments} ra
                  JOIN {role} r ON r.id = ra.roleid
                  JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :contextlevel
                  JOIN {user} u ON u.id = ra.userid AND u.deleted = 0
                  {$idJoin}
                 WHERE r.shortname {$roleSql} AND ctx.instanceid {$courseSql}
              ORDER BY ctx.instanceid, r.sortorder, u.lastname, u.firstname, u.id";
        $params = array_merge(['contextlevel' => CONTEXT_COURSE], $roleParams, $courseParams, $idParams);

        $seen = [];
        $seenRoles = [];
        $teacherRoles = array_flip($this->teacherRoles);
        $listingRoles = array_flip($this->listingRoles);
        $roleNames = [];
        $teachersByCourse = [];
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
                $userId = (int) $record->userid;
                if (isset($siteAdmins[$userId])) {
                    continue;
                }
                $person = [
                    'id' => trim((string) ($record->teacheridvalue ?? '')),
                    'name' => trim(fullname($record)),
                    'email' => trim((string) $record->email),
                    'lastname' => (string) $record->lastname,
                    'firstname' => (string) $record->firstname,
                    'userid' => $userId,
                ];
                $shortname = (string) $record->roleshortname;

                if (isset($teacherRoles[$shortname]) && !isset($seen[$courseId . ':' . $userId])) {
                    $seen[$courseId . ':' . $userId] = true;
                    $teachersByCourse[$courseId][] = $person;
                }
                $roleKey = $courseId . ':' . $userId . ':' . $shortname;
                if (isset($listingRoles[$shortname]) && !isset($seenRoles[$roleKey])) {
                    $seenRoles[$roleKey] = true;
                    if (!isset($roleNames[$shortname])) {
                        $roleNames[$shortname] = role_get_name((object) [
                            'id' => (int) $record->roleid,
                            'name' => (string) $record->rolename,
                            'shortname' => $shortname,
                        ], null, ROLENAME_ORIGINAL);
                    }
                    $this->roleAssignments[$courseId][] = [
                        'role' => $shortname,
                        'rolename' => $roleNames[$shortname],
                        'id' => $person['id'],
                        'name' => $person['name'],
                        'email' => $person['email'],
                    ];
                }
            }
        } finally {
            $records->close();
        }

        // Teachers in a stable order (surname, first name) whatever their roles' order.
        foreach ($teachersByCourse as $courseId => $people) {
            usort($people, static fn (array $a, array $b): int =>
                [$a['lastname'], $a['firstname'], $a['userid']] <=> [$b['lastname'], $b['firstname'], $b['userid']]);
            $this->teachers[$courseId] = array_map(static fn (array $p): array => [
                'id' => $p['id'],
                'name' => $p['name'],
                'email' => $p['email'],
            ], $people);
        }
    }

    /** Teacher id used in the .mbz name: the first teacher that has one, or ''. */
    public function primaryTeacherId(int $courseId): string
    {
        foreach ($this->teachers($courseId) as $teacher) {
            if ($teacher['id'] !== '') {
                return $teacher['id'];
            }
        }

        return '';
    }

    /**
     * @param list<\stdClass> $courses
     * @return array<int, string>
     */
    private function resolve(array $courses, string $sourceSpec): array
    {
        [$source, $argument] = array_pad(explode(':', $sourceSpec, 2), 2, '');
        $values = [];

        switch ($source) {
            case 'category':
                foreach ($courses as $course) {
                    $values[(int) $course->id] = trim((string) $this->categories[(int) $course->category]->name);
                }
                break;
            case 'category_level':
                $level = (int) $argument;
                foreach ($courses as $course) {
                    $ids = $this->categoryIds((int) $course->category);
                    $id = $ids[$level - 1] ?? null;
                    $values[(int) $course->id] = $id !== null ? trim((string) $this->categories[$id]->name) : '';
                }
                break;
            case 'shortname_regex':
                foreach ($courses as $course) {
                    $matches = [];
                    $value = '';
                    if (preg_match($argument, (string) $course->shortname, $matches)) {
                        $value = $matches[1] ?? $matches[0];
                    }
                    $values[(int) $course->id] = trim((string) $value);
                }
                break;
            case 'customfield':
                $values = $this->resolveCustomField($courses, $argument, $sourceSpec);
                break;
        }

        return $values;
    }

    /**
     * @param list<\stdClass> $courses
     * @return array<int, string>
     */
    private function resolveCustomField(array $courses, string $shortname, string $sourceSpec): array
    {
        $values = [];
        try {
            $handler = \core_course\customfield\course_handler::create();
            $fieldExists = false;
            foreach ($handler->get_fields() as $field) {
                if ($field->get('shortname') === $shortname) {
                    $fieldExists = true;
                }
            }
            if (!$fieldExists) {
                $this->logger->warning('No existe el campo personalizado de curso indicado; la columna quedará vacía.', [
                    'source' => $sourceSpec,
                ]);
                return [];
            }

            $ids = array_map(static fn (\stdClass $course): int => (int) $course->id, $courses);
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach ($handler->get_instances_data($chunk, true) as $courseId => $fields) {
                    foreach ($fields as $data) {
                        if ($data->get_field()->get('shortname') !== $shortname) {
                            continue;
                        }
                        $value = $data->export_value();
                        $values[(int) $courseId] = trim(html_entity_decode(
                            strip_tags((string) $value),
                            ENT_QUOTES | ENT_HTML5,
                            'UTF-8'
                        ));
                    }
                }
            }
        } catch (Throwable $exception) {
            $this->logger->warning('No se pudo leer el campo personalizado de curso.', [
                'source' => $sourceSpec,
                'error' => $exception->getMessage(),
            ]);
        }

        return $values;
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
