<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use InvalidArgumentException;

final class CourseCatalog
{
    public function __construct(private \moodle_database $database)
    {
    }

    public function select(
        ?int $categoryId,
        bool $includeHiddenCourses,
        bool $includeHiddenCategories
    ): CourseSelection {
        /** @var array<int, \stdClass> $categories */
        $categories = $this->database->get_records(
            'course_categories',
            null,
            'sortorder ASC',
            'id,name,path,parent,visible,sortorder'
        );

        if ($categoryId !== null && !isset($categories[$categoryId])) {
            throw new InvalidArgumentException("No existe la categoría con id={$categoryId}.");
        }

        $scopeCategoryIds = [];
        $scopePath = $categoryId !== null ? (string) $categories[$categoryId]->path : null;
        $hiddenCategoriesExcluded = 0;
        foreach ($categories as $category) {
            $inScope = $scopePath === null
                || (int) $category->id === $categoryId
                || str_starts_with((string) $category->path, $scopePath . '/');
            if (!$inScope) {
                continue;
            }
            if (!$includeHiddenCategories && !(bool) $category->visible) {
                $hiddenCategoriesExcluded++;
                continue;
            }
            $scopeCategoryIds[(int) $category->id] = true;
        }

        /** @var array<int, \stdClass> $allCourses */
        $allCourses = $this->database->get_records_select(
            'course',
            'id <> :siteid AND category <> 0',
            ['siteid' => SITEID],
            'sortorder ASC',
            'id,category,fullname,shortname,visible,sortorder'
        );

        $courses = [];
        $hiddenCoursesExcluded = 0;
        $coursesExcludedByCategory = 0;
        foreach ($allCourses as $course) {
            if (!isset($scopeCategoryIds[(int) $course->category])) {
                $coursesExcludedByCategory++;
                continue;
            }
            if (!$includeHiddenCourses && !(bool) $course->visible) {
                $hiddenCoursesExcluded++;
                continue;
            }
            $courses[] = $course;
        }

        usort($courses, static function (\stdClass $left, \stdClass $right) use ($categories): int {
            $leftPath = (string) ($categories[(int) $left->category]->path ?? '');
            $rightPath = (string) ($categories[(int) $right->category]->path ?? '');
            $pathOrder = strnatcasecmp($leftPath, $rightPath);
            if ($pathOrder !== 0) {
                return $pathOrder;
            }

            $sortOrder = (int) $left->sortorder <=> (int) $right->sortorder;
            return $sortOrder !== 0 ? $sortOrder : (int) $left->id <=> (int) $right->id;
        });

        return new CourseSelection($categories, $courses, [
            'site_courses' => count($allCourses),
            'selected_courses' => count($courses),
            'hidden_courses_excluded' => $hiddenCoursesExcluded,
            'hidden_categories_excluded' => $hiddenCategoriesExcluded,
            'courses_excluded_by_category' => $coursesExcludedByCategory,
        ]);
    }
}
