<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;
use Throwable;

final class BackupService
{
    /** @var list<string> optional settings this Moodle version does not have */
    private array $unavailableSettings = [];

    /** @return list<string> */
    public function unavailableSettings(): array
    {
        return array_values(array_unique($this->unavailableSettings));
    }

    public function __construct(
        private int $adminUserId,
        private int $fileMode,
        private bool $requireEmptyGroups,
        private bool $requireQuestionBank,
        private Logger $logger,
        private ?BackupVerifier $verifier = null,
        private bool $writeSha256 = true
    ) {
    }

    public function backupCourse(\stdClass $course, string $destination, bool $courseHasGroups): BackupResult
    {
        $startedAt = microtime(true);
        $controller = null;
        $storedFile = null;
        $completed = false;
        // The archive is written as .part and only renamed after verification, so a
        // half-written or unverified file never appears with the .mbz extension.
        $partial = $destination . '.part';
        $hashFile = $destination . '.sha256';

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
            // Moodle 4.x has a root "questionbank" setting. Moodle 5.0+ removed it: question banks
            // are mod_qbank activities (and quiz-private banks), included with activities=1.
            // In both cases the verifier counts the questions in the .mbz afterwards.
            $hasQuestionBankSetting = $this->findSetting($plan, 'questionbank') !== null;
            if ($hasQuestionBankSetting) {
                $this->applySetting($plan, 'questionbank', 1, $this->requireQuestionBank);
            }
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

            if ($this->requireQuestionBank && $hasQuestionBankSetting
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

            if (!$storedFile->copy_content_to($partial)) {
                throw new RuntimeException("No se pudo copiar el respaldo a: {$partial}");
            }

            clearstatcache(true, $partial);
            $bytes = filesize($partial);
            if ($bytes === false || $bytes <= 0) {
                throw new RuntimeException("El archivo generado está vacío o no es legible: {$partial}");
            }

            $verification = null;
            if ($this->verifier !== null) {
                $verification = $this->verifier->verify(
                    $partial,
                    (int) $course->id,
                    (string) $storedFile->get_contenthash()
                );
                $this->compareActivityCount((int) $course->id, $verification['activities']);
                $this->assertQuestionBank((int) $course->id, $verification['questions']);
            }
            $sha256 = $verification['sha256'] ?? hash_file('sha256', $partial);

            if (file_exists($destination)) {
                throw new RuntimeException("El destino ya existe y no se sobrescribe: {$destination}");
            }
            if (!rename($partial, $destination)) {
                throw new RuntimeException("No se pudo publicar el respaldo verificado en: {$destination}");
            }
            if (!chmod($destination, $this->fileMode)) {
                $this->logger->warning('No se pudo aplicar el modo configurado al archivo.', [
                    'file' => $destination,
                    'mode' => decoct($this->fileMode),
                ]);
            }

            if ($this->writeSha256) {
                // Same format as sha256sum, so `sha256sum -c archivo.mbz.sha256` works.
                $line = $sha256 . '  ' . basename($destination) . "\n";
                if (file_put_contents($hashFile, $line, LOCK_EX) !== strlen($line)) {
                    throw new RuntimeException("No se pudo escribir el archivo hash: {$hashFile}");
                }
                @chmod($hashFile, $this->fileMode);
            }

            $completed = true;

            return new BackupResult(
                $destination,
                (int) $bytes,
                microtime(true) - $startedAt,
                $effectiveSettings,
                $sha256,
                $verification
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
            if (!$completed) {
                foreach ([$partial, $destination, $hashFile] as $leftover) {
                    if (is_file($leftover)) {
                        @unlink($leftover);
                    }
                }
            }
        }
    }

    /**
     * Activities that Moodle can not back up (for example a plugin without backup support)
     * are reported as a warning so they show up in the log and in the course listing.
     */
    private function compareActivityCount(int $courseId, int $activitiesInBackup): void
    {
        global $DB;

        $activitiesInCourse = $DB->count_records_sql(
            'SELECT COUNT(1)
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course = :courseid AND cm.deletioninprogress = 0 AND m.visible = 1',
            ['courseid' => $courseId]
        );
        if ($activitiesInBackup < $activitiesInCourse) {
            $this->logger->warning('El respaldo contiene menos actividades que el curso.', [
                'courseid' => $courseId,
                'activities_course' => $activitiesInCourse,
                'activities_backup' => $activitiesInBackup,
            ]);
        }
    }

    /**
     * Every question stored in the course's own banks (course context and its activities)
     * must be in the backup. Questions from shared banks used by quizzes are added by Moodle,
     * so the backup may hold more, never fewer.
     */
    private function assertQuestionBank(int $courseId, int $questionsInBackup): void
    {
        global $DB;

        $context = \context_course::instance($courseId);
        $questionsInCourse = $DB->count_records_sql(
            'SELECT COUNT(1)
               FROM {question_bank_entries} qbe
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
               JOIN {context} ctx ON ctx.id = qc.contextid
              WHERE ctx.id = :contextid OR ' . $DB->sql_like('ctx.path', ':pathprefix'),
            ['contextid' => $context->id, 'pathprefix' => $context->path . '/%']
        );

        if ($questionsInBackup < $questionsInCourse) {
            $message = "El respaldo contiene {$questionsInBackup} preguntas y los bancos del curso tienen " .
                "{$questionsInCourse}.";
            if ($this->requireQuestionBank) {
                throw new RuntimeException('Verificación fallida: faltan preguntas. ' . $message);
            }
            $this->logger->warning('Faltan preguntas en el respaldo.', ['courseid' => $courseId, 'detail' => $message]);
            return;
        }
        $this->logger->info('Banco de preguntas verificado.', [
            'courseid' => $courseId,
            'questions_course' => $questionsInCourse,
            'questions_backup' => $questionsInBackup,
        ]);
    }

    private function applySetting(object $plan, string $name, int|string $desiredValue, bool $required): void
    {
        $setting = $this->findSetting($plan, $name);
        if ($setting === null) {
            if ($required) {
                throw new RuntimeException("La versión instalada de Moodle no expone el ajuste requerido: {$name}.");
            }
            // Reported once per run by the parent process, not once per course.
            $this->unavailableSettings[] = $name;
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
