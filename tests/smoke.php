#!/usr/bin/env php
<?php

declare(strict_types=1);

use MoodleStructureBackup\CategoryPathPlanner;
use MoodleStructureBackup\PathSanitizer;

require_once dirname(__DIR__) . '/autoload.php';

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FALLO: {$message}\nEsperado: {$expected}\nActual: {$actual}\n");
        exit(1);
    }
}

function assertMatches(string $pattern, string $actual, string $message): void
{
    if (!preg_match($pattern, $actual)) {
        fwrite(STDERR, "FALLO: {$message}\nValor: {$actual}\n");
        exit(1);
    }
}

$sanitizer = new PathSanitizer(180);
assertSameValue(
    'Arbol_Nino_Util_(A-1)',
    $sanitizer->sanitize('Árbol Niño Ütil (A-1)'),
    'Debe eliminar tildes y reemplazar espacios.'
);
assertSameValue(
    'Curso_Practico_2026',
    $sanitizer->sanitize('Curso: "Práctico" / 2026'),
    'Debe eliminar comillas y sustituir caracteres especiales.'
);
assertMatches(
    '/^[A-Za-z0-9_()\-]+$/',
    $sanitizer->sanitize('Teoría & Comunicación'),
    'Solo debe producir caracteres permitidos.'
);

$categories = [
    1 => (object) ['id' => 1, 'name' => 'Facultad', 'path' => '/1', 'parent' => 0, 'sortorder' => 1],
    2 => (object) ['id' => 2, 'name' => 'Área', 'path' => '/1/2', 'parent' => 1, 'sortorder' => 2],
    3 => (object) ['id' => 3, 'name' => 'Area', 'path' => '/1/3', 'parent' => 1, 'sortorder' => 3],
];
$courses = [
    (object) ['id' => 10, 'category' => 2],
    (object) ['id' => 11, 'category' => 3],
];
$planner = new CategoryPathPlanner($categories, $sanitizer, '20260828_153000', null);
$planner->prepare($courses);
assertSameValue('Facultad/Area', $planner->relativePath(2), 'La primera categoría conserva el nombre saneado.');
assertSameValue(
    'Facultad/Area_20260828_153000',
    $planner->relativePath(3),
    'Una categoría hermana duplicada recibe fecha y hora.'
);

echo "OK: pruebas básicas superadas.\n";
