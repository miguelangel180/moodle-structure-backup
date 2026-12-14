<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

final class CourseSelection
{
    /**
     * @param array<int, \stdClass> $categories
     * @param list<\stdClass> $courses
     * @param array<string, int> $stats
     */
    public function __construct(
        public array $categories,
        public array $courses,
        public array $stats
    ) {
    }
}
