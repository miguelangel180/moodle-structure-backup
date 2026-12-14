#!/usr/bin/env php
<?php

declare(strict_types=1);

use MoodleStructureBackup\CategoryPathPlanner;
use MoodleStructureBackup\CourseListing;
use MoodleStructureBackup\PathSanitizer;
use MoodleStructureBackup\StateStore;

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
    'Arbol_Nino_Util_A-1',
    $sanitizer->sanitize('Árbol Niño Ütil (A-1)'),
    'Debe eliminar tildes y reemplazar espacios.'
);
assertSameValue(
    'Curso_Practico_2026',
    $sanitizer->sanitize('Curso: "Práctico" / 2026'),
    'Debe eliminar comillas y sustituir caracteres especiales.'
);
assertMatches(
    '/^[A-Za-z0-9_\-]+$/',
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

$scratch = sys_get_temp_dir() . '/msb_smoke_' . getmypid();
mkdir($scratch, 0700, true);

// Listado: BOM, separador, varios profesores y celdas que parecen fórmulas.
$listing = new CourseListing('/srv/backups/plataforma', ';');
$listing->addCourse(
    (object) ['id' => 10, 'shortname' => '=CMD()', 'fullname' => 'Teoría; "Comunicación"', 'visible' => 1],
    'Periodo / Carrera / Primer Semestre',
    'Julio a Diciembre 2026',
    'Carrera',
    'Primer Semestre',
    [
        ['id' => '1700000001', 'name' => 'Ana Pérez', 'email' => 'ana@example.edu.ec'],
        ['id' => '1700000002', 'name' => 'Luis Núñez', 'email' => 'luis@example.edu.ec'],
    ]
);
$listing->update(10, CourseListing::STATUS_OK, ['file' => '/srv/backups/plataforma/Facultad/curso.mbz', 'bytes' => 42]);
$listingPath = $scratch . '/listado.csv';
$listing->write($listingPath, 0640);
$csv = (string) file_get_contents($listingPath);
assertSameValue("\xEF\xBB\xBF", substr($csv, 0, 3), 'El listado debe empezar con BOM UTF-8.');
$lines = explode("\n", trim(substr($csv, 3)));
$row = str_getcsv($lines[1], ';', '"', '');
assertSameValue('RESPALDADO', $row[0], 'El estado debe actualizarse.');
assertSameValue("'=CMD()", $row[2], 'Una celda que empieza con = no debe ejecutarse como fórmula.');
assertSameValue('Teoría; "Comunicación"', $row[3], 'Separador y comillas deben quedar escapados.');
assertSameValue('Julio a Diciembre 2026', $row[5], 'El periodo va en su columna.');
assertSameValue('1700000001 | 1700000002', $row[9], 'Las cédulas de varios profesores van en orden.');
assertSameValue('Facultad/curso.mbz', $row[12], 'La ruta del archivo es relativa a BACKUP_ROOT.');

// Estado: éxito, reanudación y persistencia.
$state = StateStore::open($scratch, 0640);
$state->beginRun('20260101_000000', 5, []);
$state->recordSuccess(10, 1000, '/x/curso.mbz', 42, 'abc');
$reopened = StateStore::open($scratch, 0640);
assertSameValue(42, $reopened->lastSuccess(10)['bytes'] ?? null, 'El estado debe guardar el último respaldo.');
assertSameValue([10 => true], $reopened->resumableCourses(5), 'Con el mismo alcance se puede reanudar.');
assertSameValue(null, $reopened->resumableCourses(null), 'Con otro alcance no se reanuda.');

array_map('unlink', glob($scratch . '/*') ?: []);
rmdir($scratch);

echo "OK: pruebas básicas superadas.\n";
