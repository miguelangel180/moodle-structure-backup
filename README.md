# Respaldos estructurales de cursos Moodle

Proyecto PHP CLI para generar respaldos `.mbz` de cursos Moodle 4.2 o superior, organizados según la jerarquía de categorías y sin participantes ni actividad generada por usuarios.

El proyecto usa directamente la API oficial `backup_controller` de Moodle. No necesita Moosh, Composer ni consultas SQL específicas de MySQL/MariaDB, y no modifica la base de datos.

## Alcance

- Con `--categoryid=ID`, procesa la categoría indicada, sus subcategorías y sus cursos.
- Sin `--categoryid`, procesa todos los cursos del sitio excepto `SITEID`.
- Incluye cursos y categorías ocultos de manera predeterminada.
- Puede omitir ocultos mediante `.env_respaldos`.
- Conserva actividades, recursos, bloques, archivos, filtros, banco de preguntas, insignias, competencias, campos personalizados y banco de contenido cuando Moodle los tenga habilitados.
- Fuerza `users=0` y comprueba que los ajustes relacionados con participantes queden desactivados antes de ejecutar cada respaldo.
- Continúa con el siguiente curso cuando ocurre un error, salvo que `STOP_ON_ERROR=true`.
- Produce un log por ejecución con el detalle de cada curso, conteos por directorio y resumen global.

Este proyecto respalda cursos para reutilizar su estructura. No reemplaza un plan de recuperación completa del sitio, que también debe cubrir la base de datos, `moodledata`, el código y `config.php`.

## Requisitos

- Moodle 4.2 o superior.
- PHP CLI compatible con la versión de Moodle instalada y con sus mismas extensiones.
- Acceso de lectura a Moodle y `moodledata`.
- Acceso de escritura al directorio de respaldos.
- Espacio suficiente tanto en `moodledata/temp/backup` como en el destino final.
- Ejecución recomendada con el usuario del servidor web, por ejemplo `www-data`.

## Instalación

Ubica el proyecto fuera del directorio público del servidor web. Ejemplo:

```bash
sudo mkdir -p /opt/moodle-structure-backup
sudo cp -a moodle_structure_backup/. /opt/moodle-structure-backup/
cd /opt/moodle-structure-backup
sudo cp .env_respaldos.example .env_respaldos
sudo chown -R root:www-data /opt/moodle-structure-backup
sudo chmod 0750 /opt/moodle-structure-backup /opt/moodle-structure-backup/bin
sudo chmod 0750 /opt/moodle-structure-backup/bin/backup_courses.php
sudo chmod 0640 /opt/moodle-structure-backup/.env_respaldos
```

Edita `/opt/moodle-structure-backup/.env_respaldos` y configura como mínimo:

```ini
MOODLE_ROOT="/var/www/moodle"
BACKUP_ROOT="/srv/respaldos/moodle-cursos"
```

`MOODLE_ROOT` debe ser el directorio que contiene `config.php`. En instalaciones recientes con un directorio público separado, el script cargará después las rutas reales desde `$CFG`.

Prepara el destino:

```bash
sudo mkdir -p /srv/respaldos/moodle-cursos
sudo chown www-data:www-data /srv/respaldos/moodle-cursos
sudo chmod 0750 /srv/respaldos/moodle-cursos
```

## Configuración

| Variable | Predeterminado | Función |
| --- | ---: | --- |
| `MOODLE_ROOT` | obligatoria | Directorio absoluto que contiene `config.php`. |
| `BACKUP_ROOT` | obligatoria | Raíz absoluta de los respaldos. |
| `INCLUDE_HIDDEN_COURSES` | `true` | Incluye cursos ocultos. |
| `INCLUDE_HIDDEN_CATEGORIES` | `true` | Incluye categorías ocultas y sus cursos. |
| `BACKUP_TIMEZONE` | `UTC` | Zona horaria para nombres y logs. |
| `STOP_ON_ERROR` | `false` | Detiene el lote en el primer error. |
| `VERBOSE_ERRORS` | `false` | Añade trazas PHP al log. |
| `REQUIRE_EMPTY_GROUPS` | `true` | Falla el curso si tiene grupos y Moodle no permite incluirlos con `users=0`. |
| `REQUIRE_QUESTION_BANK` | `true` | Exige que el ajuste del banco de preguntas exista y quede activo. |
| `MINIMUM_FREE_SPACE_MB` | `0` | Umbral de espacio libre; `0` lo desactiva. |
| `MAXIMUM_NAME_LENGTH` | `180` | Longitud máxima antes del sufijo de seguridad. |
| `LOG_SUBDIRECTORY` | `_logs` | Subdirectorio de logs. |
| `DIRECTORY_MODE` | `0750` | Permisos de directorios. |
| `FILE_MODE` | `0640` | Permisos de `.mbz` y logs. |

Se recomienda el archivo `.env_respaldos` porque las rutas y políticas permanecen estables para cron y no necesitan repetirse en cada ejecución. La opción `--env` permite mantener configuraciones independientes para distintos destinos.

## Uso

Primero ejecuta una simulación:

```bash
cd /opt/moodle-structure-backup
sudo -u www-data /usr/bin/php bin/backup_courses.php --dry-run --categoryid=123
```

Respaldar una categoría y todos sus descendientes:

```bash
sudo -u www-data /usr/bin/php bin/backup_courses.php --categoryid=123
```

Respaldar todos los cursos del sitio:

```bash
sudo -u www-data /usr/bin/php bin/backup_courses.php
```

Usar otra configuración:

```bash
sudo -u www-data /usr/bin/php bin/backup_courses.php \
  --env=/etc/moodle/.env_respaldos_nocturnos \
  --categoryid=123
```

## Organización y nombres

Si se procesa la categoría padre `Facultad de Educación`, un resultado posible es:

```text
BACKUP_ROOT/
├── Facultad_de_Educacion/
│   └── Carrera_de_Comunicacion/
│       └── Teorias_de_la_Comunicacion_20260828_231530.mbz
└── _logs/
    └── respaldo_moodle_20260828_231500.log
```

Normalización aplicada:

- Los espacios se convierten en `_`.
- Las tildes, diéresis y la `ñ` se transliteran: `á → a`, `ü → u`, `ñ → n`.
- Se eliminan comillas.
- Los demás caracteres especiales se sustituyen por `_`.
- Solo quedan letras ASCII, números, `_`, `-` y paréntesis.
- Una categoría hermana cuyo nombre normalizado colisione recibe `_YYYYMMDD_HHMMSS`.
- Cada archivo recibe `_YYYYMMDD_HHMMSS.mbz`.
- Una colisión excepcional del archivo en el mismo segundo recibe además `_(2)`, `_(3)`, etc.; nunca se sobrescribe silenciosamente.

Al seleccionar una categoría padre, la primera carpeta es esa categoría. No se anteponen ancestros externos al alcance solicitado.

## Privacidad y contenido estructural

Antes de ejecutar el plan, el programa exige `users=0` y verifica el valor efectivo después de aplicar las dependencias de Moodle. También desactiva, cuando existen en la versión instalada:

- asignaciones de roles de usuarios;
- comentarios;
- eventos de calendario relacionados con usuarios;
- datos de finalización;
- logs;
- historial de calificaciones;
- estado xAPI/H5P de usuarios;
- anonimización, porque no se incluyen usuarios.

Las actividades y el libro de calificaciones conservan su configuración, pero no entregas, intentos, mensajes, publicaciones ni calificaciones de participantes.

### Grupos sin integrantes

Moodle define `groups` como un ajuste relacionado con `users`. El programa solicita `groups=1` después de fijar `users=0` y verifica el valor efectivo. Si el curso tiene grupos y la versión o configuración instalada fuerza `groups=0`, con `REQUIRE_EMPTY_GROUPS=true` el curso falla de forma segura y el log explica la causa. No se altera el `.mbz` ni se fuerza una combinación interna no soportada.

Si se establece `REQUIRE_EMPTY_GROUPS=false`, el lote puede continuar sin esos grupos y deja una advertencia explícita. Esta opción solo debe usarse si se acepta esa pérdida estructural.

## Logs y códigos de salida

Cada ejecución crea un log en `BACKUP_ROOT/LOG_SUBDIRECTORY`. El resumen contiene:

- cursos seleccionados, correctos, fallidos y simulados;
- archivos y bytes por directorio;
- total global de archivos y bytes;
- duración total;
- configuración efectiva de respaldo por curso;
- ubicación de cada `.mbz`;
- errores sin detener el resto del lote.

| Código | Significado |
| ---: | --- |
| `0` | Ejecución completa o simulación sin errores. |
| `1` | Error global de configuración, versión, permisos o bloqueo. |
| `2` | Lote completado con uno o más cursos fallidos. |

Un archivo de bloqueo dentro de `BACKUP_ROOT` impide dos ejecuciones simultáneas del proyecto.

## Cron

Ejemplo: todos los domingos a la 01:30 UTC para la categoría `123`:

```cron
30 1 * * 0 www-data cd /opt/moodle-structure-backup && /usr/bin/php bin/backup_courses.php --categoryid=123 >/dev/null 2>&1
```

El proyecto no elimina respaldos anteriores. La retención debe definirse por separado después de validar cuántas versiones se necesitan.

## Validación recomendada

1. Ejecutar `--dry-run` y revisar rutas, selección de ocultos y nombres.
2. Respaldar primero una categoría pequeña.
3. Revisar en el log que `effective_settings` contenga `"users":0`.
4. Restaurar un `.mbz` en un sitio de pruebas compatible.
5. Verificar que no existan participantes matriculados ni entregas, intentos, mensajes, publicaciones, calificaciones o finalizaciones.
6. Verificar secciones, recursos, actividades, banco de preguntas, insignias y competencias.
7. Confirmar el comportamiento de grupos en la versión instalada.
8. Solo después, programar el lote completo.

## Pruebas del proyecto

Las pruebas puras no necesitan Moodle:

```bash
php tests/smoke.php
```

La generación real del `.mbz` solo puede validarse dentro de una instalación Moodle con cursos de prueba.
