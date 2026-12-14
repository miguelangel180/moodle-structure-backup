<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;

final class CategoryPathPlanner
{
    /** @var array<int, \stdClass> */
    private array $categories;

    /** @var array<int, string> */
    private array $resolvedNames = [];

    /** @var array<string, array<string, int>> */
    private array $usedNamesByParent = [];

    /**
     * @param array<int, \stdClass> $categories
     */
    public function __construct(
        array $categories,
        private PathSanitizer $sanitizer,
        private string $runTimestamp,
        private ?int $scopeCategoryId
    ) {
        $this->categories = $categories;
    }

    /** @param list<\stdClass> $courses */
    public function prepare(array $courses): void
    {
        $required = [];
        foreach ($courses as $course) {
            foreach ($this->categoryIdsForCourse((int) $course->category) as $categoryId) {
                $required[$categoryId] = true;
            }
        }

        $categoryIds = array_keys($required);
        usort($categoryIds, function (int $left, int $right): int {
            $leftDepth = substr_count((string) $this->categories[$left]->path, '/');
            $rightDepth = substr_count((string) $this->categories[$right]->path, '/');
            $depthOrder = $leftDepth <=> $rightDepth;
            if ($depthOrder !== 0) {
                return $depthOrder;
            }
            return (int) $this->categories[$left]->sortorder <=> (int) $this->categories[$right]->sortorder;
        });

        foreach ($categoryIds as $categoryId) {
            $category = $this->categories[$categoryId];
            $baseName = $this->sanitizer->sanitize((string) $category->name);
            $parentKey = (string) $this->effectiveParentId($categoryId);
            $used = $this->usedNamesByParent[$parentKey] ?? [];
            $resolved = $baseName;

            if (isset($used[$resolved]) && $used[$resolved] !== $categoryId) {
                $resolved = $baseName . '_' . $this->runTimestamp;
                $counter = 2;
                while (isset($used[$resolved]) && $used[$resolved] !== $categoryId) {
                    $resolved = $baseName . '_' . $this->runTimestamp . '_(' . $counter . ')';
                    $counter++;
                }
            }

            $this->usedNamesByParent[$parentKey][$resolved] = $categoryId;
            $this->resolvedNames[$categoryId] = $resolved;
        }
    }

    public function relativePath(int $categoryId): string
    {
        $parts = [];
        foreach ($this->categoryIdsForCourse($categoryId) as $id) {
            if (!isset($this->resolvedNames[$id])) {
                throw new RuntimeException("No se preparó el nombre de la categoría id={$id}.");
            }
            $parts[] = $this->resolvedNames[$id];
        }

        if ($parts === []) {
            throw new RuntimeException("No se pudo construir la ruta de la categoría id={$categoryId}.");
        }

        return implode(DIRECTORY_SEPARATOR, $parts);
    }

    /** @return list<int> */
    private function categoryIdsForCourse(int $categoryId): array
    {
        if (!isset($this->categories[$categoryId])) {
            throw new RuntimeException("El curso referencia una categoría inexistente: {$categoryId}.");
        }

        $ids = array_values(array_filter(
            array_map('intval', explode('/', trim((string) $this->categories[$categoryId]->path, '/'))),
            static fn (int $id): bool => $id > 0
        ));

        if ($this->scopeCategoryId !== null) {
            $position = array_search($this->scopeCategoryId, $ids, true);
            if ($position === false) {
                throw new RuntimeException(
                    "La categoría id={$categoryId} no pertenece a la categoría padre id={$this->scopeCategoryId}."
                );
            }
            $ids = array_slice($ids, $position);
        }

        return $ids;
    }

    private function effectiveParentId(int $categoryId): int
    {
        $ids = $this->categoryIdsForCourse($categoryId);
        $position = array_search($categoryId, $ids, true);
        if ($position === false || $position === 0) {
            return 0;
        }

        return $ids[$position - 1];
    }
}
