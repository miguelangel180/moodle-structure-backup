<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;
use Throwable;

final class BackupService
{
    public function __construct(
        private int $adminUserId,
        private int $fileMode,
        private bool $requireEmptyGroups,
        private bool $requireQuestionBank,
        private LogWriter $logger
    ) {
    }

    public function backupCourse(\stdClass $course, string $destination, bool $courseHasGroups): BackupResult
    {
        $startedAt = microtime(true);
        $controller = null;
        $storedFile = null;
        $completed = false;

        try {
            $controller = new \backup_controller(
                \backup::TYPE_1COURSE,
                (int) $course->id,
                \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_YES,
                \backup::MODE_GENERAL,
                $this->adminUserId
            );

            $plan = $controller->get_plan();

            // Privacy boundary: this is the one mandatory setting for a no-user backup.
            $this->applySetting($plan, 'users', 0, true);

            // Structural settings requested for a reusable classroom template.
            $this->applySetting($plan, 'activities', 1, true);
            $this->applySetting($plan, 'blocks', 1, false);
            $this->applySetting($plan, 'files', 1, false);
            $this->applySetting($plan, 'filters', 1, false);
            $this->applySetting($plan, 'permissions', 1, false);
            $this->applySetting($plan, 'badges', 1, false);
            $this->applySetting($plan, 'questionbank', 1, $this->requireQuestionBank);
            $this->applySetting($plan, 'groups', 1, false);
            $this->applySetting($plan, 'competencies', 1, false);
            $this->applySetting($plan, 'customfield', 1, false);
            $this->applySetting($plan, 'contentbankcontent', 1, false);
            $this->applySetting($plan, 'legacyfiles', 1, false);

            // Explicitly suppress settings that can contain participant data.
            foreach ([
                'anonymize',
                'role_assignments',
                'comments',
                'calendarevents',
                'userscompletion',
                'logs',
                'grade_histories',
                'xapistate',
            ] as $settingName) {
                $this->applySetting($plan, $settingName, 0, false);
            }

            $this->applySetting($plan, 'filename', basename($destination), true);
            $controller->finish_ui();

            $effectiveSettings = $this->readEffectiveSettings($plan, [
                'users', 'activities', 'blocks', 'files', 'filters', 'permissions', 'badges',
                'questionbank', 'groups', 'competencies', 'customfield', 'contentbankcontent',
                'legacyfiles', 'anonymize', 'role_assignments', 'comments', 'calendarevents',
                'userscompletion', 'logs', 'grade_histories', 'xapistate',
            ]);
            $this->assertNoUserData($effectiveSettings);

            if ($this->requireQuestionBank
                && (!array_key_exists('questionbank', $effectiveSettings)
                    || (int) $effectiveSettings['questionbank'] !== 1)) {
                throw new RuntimeException(
                    'Moodle no permitió activar el banco de preguntas en el plan de respaldo.'
                );
            }

            if ($courseHasGroups && $this->requireEmptyGroups
                && (!array_key_exists('groups', $effectiveSettings)
                    || (int) $effectiveSettings['groups'] !== 1)) {
                throw new RuntimeException(
                    'El curso contiene grupos, pero esta versión/configuración de Moodle no permite ' .
                    'incluir grupos cuando users=0. No se generó un respaldo estructural incompleto.'
                );
            }

            if ($courseHasGroups && (int) ($effectiveSettings['groups'] ?? 0) !== 1) {
                $this->logger->warning(
                    'El respaldo continuará sin grupos porque Moodle desactivó el ajuste groups.',
                    ['courseid' => (int) $course->id]
                );
            }

            $controller->execute_plan();
            $results = $controller->get_results();
            $storedFile = $results['backup_destination'] ?? null;
            if (!$storedFile instanceof \stored_file) {
                throw new RuntimeException('Moodle no devolvió el archivo backup_destination.');
            }

            if (!$storedFile->copy_content_to($destination)) {
                throw new RuntimeException("No se pudo copiar el respaldo a: {$destination}");
            }

            clearstatcache(true, $destination);
            $bytes = filesize($destination);
            if ($bytes === false || $bytes <= 0) {
                throw new RuntimeException("El archivo generado está vacío o no es legible: {$destination}");
            }
            if (!chmod($destination, $this->fileMode)) {
                $this->logger->warning('No se pudo aplicar el modo configurado al archivo.', [
                    'file' => $destination,
                    'mode' => decoct($this->fileMode),
                ]);
            }

            $completed = true;

            return new BackupResult(
                $destination,
                (int) $bytes,
                microtime(true) - $startedAt,
                $effectiveSettings
            );
        } finally {
            if ($storedFile instanceof \stored_file) {
                try {
                    $storedFile->delete();
                } catch (Throwable $exception) {
                    $this->logger->warning('No se pudo eliminar la copia temporal del área de respaldo de Moodle.', [
                        'courseid' => (int) $course->id,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
            if ($controller instanceof \backup_controller) {
                $controller->destroy();
            }
            if (!$completed && is_file($destination)) {
                unlink($destination);
            }
        }
    }

    private function applySetting(object $plan, string $name, int|string $desiredValue, bool $required): void
    {
        $setting = $this->findSetting($plan, $name);
        if ($setting === null) {
            if ($required) {
                throw new RuntimeException("La versión instalada de Moodle no expone el ajuste requerido: {$name}.");
            }
            $this->logger->warning('Ajuste no disponible; se conserva el comportamiento de la versión instalada.', [
                'setting' => $name,
            ]);
            return;
        }

        if ($this->valuesEqual($setting->get_value(), $desiredValue)) {
            return;
        }

        try {
            $setting->set_value($desiredValue);
        } catch (Throwable $exception) {
            if ($this->valuesEqual($setting->get_value(), $desiredValue)) {
                return;
            }
            if ($required) {
                throw new RuntimeException(
                    "Moodle no permitió establecer {$name}=" . (string) $desiredValue . ': ' . $exception->getMessage(),
                    0,
                    $exception
                );
            }
            $this->logger->warning('Moodle mantuvo un ajuste bloqueado o dependiente.', [
                'setting' => $name,
                'requested' => (string) $desiredValue,
                'effective' => (string) $setting->get_value(),
            ]);
        }
    }

    private function findSetting(object $plan, string $name): ?object
    {
        try {
            return $plan->get_setting($name);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param list<string> $names
     * @return array<string, int|string|bool>
     */
    private function readEffectiveSettings(object $plan, array $names): array
    {
        $settings = [];
        foreach ($names as $name) {
            $setting = $this->findSetting($plan, $name);
            if ($setting !== null) {
                $value = $setting->get_value();
                if (is_bool($value) || is_int($value) || is_string($value)) {
                    $settings[$name] = $value;
                } else {
                    $settings[$name] = (string) $value;
                }
            }
        }

        return $settings;
    }

    /** @param array<string, int|string|bool> $settings */
    private function assertNoUserData(array $settings): void
    {
        if (!array_key_exists('users', $settings) || (int) $settings['users'] !== 0) {
            throw new RuntimeException('Control de privacidad fallido: el ajuste users no quedó en 0.');
        }

        foreach ([
            'anonymize',
            'role_assignments',
            'comments',
            'calendarevents',
            'userscompletion',
            'logs',
            'grade_histories',
            'xapistate',
        ] as $name) {
            if (array_key_exists($name, $settings) && (int) $settings[$name] !== 0) {
                throw new RuntimeException("Control de privacidad fallido: {$name} no quedó en 0.");
            }
        }
    }

    private function valuesEqual(mixed $actual, int|string $desired): bool
    {
        if (is_int($desired)) {
            return (int) $actual === $desired;
        }

        return (string) $actual === $desired;
    }
}
