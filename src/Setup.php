<?php

declare(strict_types=1);

namespace MoodleStructureBackup;

use RuntimeException;

/**
 * Interactive preparation of BACKUP_ROOT from .env_respaldos: creates the folder and its
 * subfolders, gives them to the web server user (the owner of moodledata) and protects
 * .env_respaldos. Does not load Moodle, so running it as root leaves nothing owned by
 * root inside moodledata.
 */
final class Setup
{
    /** @var resource */
    private $input;

    /** @var resource */
    private $output;

    public function __construct(private Config $config, private string $projectRoot, private bool $assumeYes = false)
    {
        $this->input = STDIN;
        $this->output = STDOUT;
    }

    public static function isInteractive(): bool
    {
        return function_exists('posix_isatty') && posix_isatty(STDIN) && posix_isatty(STDOUT);
    }

    public static function isRoot(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    /** True when BACKUP_ROOT and its subfolders exist and the current user can write in them. */
    public function isReady(): bool
    {
        foreach ($this->directories() as $directory) {
            if (!is_dir($directory) || !is_writable($directory)) {
                return false;
            }
        }

        return true;
    }

    /** Creates the folders with the current user as owner (no chown), as far as it is allowed. */
    public function createAsCurrentUser(): void
    {
        foreach ($this->directories() as $directory) {
            Filesystem::ensureDirectory($directory, $this->config->directoryMode);
        }
    }

    /** @return array{user:string, group:string, source:string} */
    public function webUser(): array
    {
        $dataroot = $this->moodleDataroot();
        foreach ([$dataroot => 'moodledata', $this->config->moodleRoot => 'MOODLE_ROOT'] as $path => $source) {
            if ($path === null || !file_exists($path)) {
                continue;
            }
            $uid = fileowner($path);
            $gid = filegroup($path);
            if ($uid === false || $uid === 0 || !function_exists('posix_getpwuid')) {
                continue;
            }
            $user = posix_getpwuid($uid);
            $group = $gid !== false ? posix_getgrgid($gid) : false;
            if (is_array($user)) {
                return [
                    'user' => (string) $user['name'],
                    'group' => is_array($group) ? (string) $group['name'] : (string) $user['name'],
                    'source' => $source . ' (' . $path . ')',
                ];
            }
        }

        return ['user' => 'www-data', 'group' => 'www-data', 'source' => 'valor predeterminado'];
    }

    /** Runs the interactive preparation. Returns 0 when everything is ready. */
    public function run(): int
    {
        $web = $this->webUser();
        $this->line('');
        $this->line('Preparación de la carpeta de respaldos');
        $this->line('======================================');
        $this->line('Configuración:      ' . $this->config->sourcePath);
        $this->line('Carpeta base:       ' . $this->config->backupRoot . (is_dir($this->config->backupRoot) ? '' : '  (no existe)'));
        $this->line('Usuario de Moodle:  ' . $web['user'] . ':' . $web['group'] . '  (detectado en ' . $web['source'] . ')');
        $this->line('Cada ejecución:     ' . $this->config->backupRoot . '/' .
            ($this->config->runSubdirectory ? $this->config->runDirectoryPrefix . '_AAAAMMDD_HHMMSS/' : ''));
        $this->line('');

        if (!self::isRoot()) {
            if ($this->isReady()) {
                $this->line('La carpeta ya existe y este usuario puede escribir en ella. No hay nada que hacer.');
                return 0;
            }
            $this->line('Para crear la carpeta y asignar el dueño y los permisos hace falta ejecutar como root:');
            $this->line('  sudo ' . PHP_BINARY . ' ' . $this->projectRoot . '/bin/setup.php' .
                ($this->config->sourcePath !== $this->projectRoot . '/.env_respaldos'
                    ? ' --env=' . $this->config->sourcePath : ''));
            return 1;
        }

        $user = $this->ask('Usuario dueño de los respaldos', $web['user']);
        $group = $this->ask('Grupo', $web['group']);
        if (posix_getpwnam($user) === false) {
            throw new RuntimeException("El usuario {$user} no existe en este servidor.");
        }
        if (posix_getgrnam($group) === false) {
            throw new RuntimeException("El grupo {$group} no existe en este servidor.");
        }

        $mode = $this->config->directoryMode;
        $plan = [];
        foreach ($this->directories() as $directory) {
            $plan[] = (is_dir($directory) ? 'Ajustar ' : 'Crear   ') . $directory .
                "  ({$user}:{$group}, " . sprintf('%04o', $mode) . ')';
        }
        $env = $this->config->sourcePath;
        $plan[] = "Proteger {$env}  (root:{$group}, 0640)";
        $plan[] = "Proyecto {$this->projectRoot}  (root:{$group}, lectura para el grupo)";

        $this->line('');
        $this->line('Se hará lo siguiente:');
        foreach ($plan as $step) {
            $this->line('  - ' . $step);
        }
        if (!$this->confirm('¿Continuar?', true)) {
            $this->line('Cancelado. No se modificó nada.');
            return 1;
        }

        foreach ($this->directories() as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new RuntimeException("No se pudo crear {$directory}");
            }
            $this->chownChmod($directory, $user, $group, $mode);
        }
        $this->chownChmod($env, 'root', $group, 0640);
        $this->secureProject($group);
        $this->checkParents($user);
        $this->checkExtensions();

        $this->line('');
        $this->line('Listo. Prueba ahora con una simulación:');
        $this->line('  sudo -u ' . $user . ' ' . PHP_BINARY . ' ' . $this->projectRoot .
            '/bin/backup_courses.php --dry-run --categoryid=ID');

        return 0;
    }

    /**
     * Asks before running a backup as root: the backup writes into moodledata, and files owned
     * by root there can break Moodle for the web server user.
     */
    public function confirmRunAsRoot(): bool
    {
        $web = $this->webUser();
        $this->line('');
        $this->line('Atención: estás ejecutando el respaldo como root.');
        $this->line('Moodle escribe archivos temporales en moodledata y deben quedar del usuario ' . $web['user'] . '.');
        $this->line('Recomendado: sudo -u ' . $web['user'] . ' ' . PHP_BINARY . ' ' . $this->projectRoot .
            '/bin/backup_courses.php ...');

        return $this->confirm('¿Continuar de todas formas como root?', false);
    }

    /** @return list<string> */
    private function directories(): array
    {
        $root = $this->config->backupRoot;

        return [
            $root,
            $root . '/' . $this->config->logSubdirectory,
            $root . '/' . $this->config->listingSubdirectory,
            $root . '/' . $this->config->stateSubdirectory,
        ];
    }

    private function moodleDataroot(): ?string
    {
        $configFile = $this->config->moodleRoot . '/config.php';
        $source = is_readable($configFile) ? (string) file_get_contents($configFile) : '';
        if (preg_match('/\$CFG->dataroot\s*=\s*([\'"])(.+?)\1\s*;/', $source, $matches)) {
            return $matches[2];
        }

        return null;
    }

    private function chownChmod(string $path, string $user, string $group, int $mode): void
    {
        if (!chown($path, $user) || !chgrp($path, $group) || !chmod($path, $mode)) {
            throw new RuntimeException("No se pudo asignar {$user}:{$group} " . sprintf('%04o', $mode) . " a {$path}");
        }
    }

    /** The web user reads the code and runs bin/*.php through PHP; nobody else needs access. */
    private function secureProject(string $group): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->projectRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        $this->chownChmod($this->projectRoot, 'root', $group, 0750);
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if (str_contains($path, '/.git/') || str_ends_with($path, '/.git') || $path === $this->config->sourcePath) {
                continue;
            }
            if (str_starts_with(basename($path), '.env_respaldos') && !str_ends_with($path, '.example')) {
                $this->chownChmod($path, 'root', $group, 0640);
                continue;
            }
            $this->chownChmod($path, 'root', $group, $item->isDir() ? 0750 : 0640);
        }
    }

    /** Every parent folder must let the backup user pass through. */
    private function checkParents(string $user): void
    {
        $info = posix_getpwnam($user);

        $path = dirname($this->config->backupRoot);
        while ($path !== '/' && $path !== '.') {
            $perms = fileperms($path) & 0777;
            $owner = fileowner($path);
            $groupId = filegroup($path);
            $group = $groupId !== false ? posix_getgrgid($groupId) : false;
            $inGroup = $groupId === (int) $info['gid']
                || (is_array($group) && in_array($user, $group['members'] ?? [], true));
            $canPass = ($owner === (int) $info['uid'] && ($perms & 0100))
                || ($inGroup && ($perms & 0010))
                || ($perms & 0001);
            if (!$canPass) {
                $this->line("Aviso: {$user} no puede atravesar {$path} (permisos " . sprintf('%04o', $perms) .
                    "). Ejecuta: sudo chmod o+x {$path}");
            }
            $path = dirname($path);
        }
    }

    private function checkExtensions(): void
    {
        foreach (['pcntl' => 'detener limpiamente cursos que superan el tiempo límite',
                     'posix' => 'detectar usuarios y permisos'] as $extension => $purpose) {
            if (!extension_loaded($extension)) {
                $this->line("Aviso: falta la extensión PHP {$extension} (sirve para {$purpose}).");
            }
        }
    }

    private function ask(string $question, string $default): string
    {
        if ($this->assumeYes) {
            return $default;
        }
        fwrite($this->output, "{$question} [{$default}]: ");
        $answer = fgets($this->input);
        $answer = $answer === false ? '' : trim($answer);

        return $answer === '' ? $default : $answer;
    }

    private function confirm(string $question, bool $default): bool
    {
        if ($this->assumeYes) {
            return true;
        }
        fwrite($this->output, $question . ($default ? ' [S/n]: ' : ' [s/N]: '));
        $answer = fgets($this->input);
        $answer = strtolower(trim($answer === false ? '' : $answer));
        if ($answer === '') {
            return $default;
        }

        return in_array($answer, ['s', 'si', 'sí', 'y', 'yes'], true);
    }

    private function line(string $text): void
    {
        fwrite($this->output, $text . PHP_EOL);
    }
}
