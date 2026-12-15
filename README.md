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
- Respalda varios cursos a la vez (`MAX_PARALLEL`), cada uno en su propio proceso PHP: un error fatal o un curso colgado solo afecta a ese curso.
- Verifica cada `.mbz` antes de publicarlo y crea un archivo `.mbz.sha256` por respaldo.
- Genera un listado general CSV con categoría, semestre y profesores (cédula, nombres y correo) de cada curso.
- Reintenta los cursos fallidos al final, permite continuar una ejecución interrumpida (`--resume`) y omitir cursos sin cambios (`--only-modified`).
- Produce un log por ejecución con el detalle de cada curso, conteos por directorio y resumen global.

Este proyecto respalda cursos para reutilizar su estructura. No reemplaza un plan de recuperación completa del sitio, que también debe cubrir la base de datos, `moodledata`, el código y `config.php`.

## Requisitos

- Moodle 4.2 o superior. Probado con Moodle 4.5 y 5.1, incluida la restauración de un respaldo de 5.1 con sus preguntas y sin participantes.
- PHP CLI compatible con la versión de Moodle instalada y con sus mismas extensiones.
- Acceso de lectura a Moodle y `moodledata`.
- Acceso de escritura al directorio de respaldos.
- Espacio suficiente tanto en `moodledata/temp/backup` como en el destino final.
- Ejecución recomendada con el usuario del servidor web, por ejemplo `www-data`.
- Extensión `pcntl` de PHP CLI (recomendada): permite detener limpiamente un curso que supera el tiempo límite y los procesos hijos si se interrumpe la ejecución. Sin ella el programa funciona, pero un curso detenido puede dejar archivos temporales en `moodledata`.

Para actualizar una plataforma a la última versión: `cd /opt/moodle-structure-backup && sudo git pull`. El archivo `.env_respaldos` no está en el repositorio y no se modifica.

## Instalación

Ubica el proyecto fuera del directorio público del servidor web. Ejemplo:

```bash
sudo git clone https://github.com/miguelangel180/moodle-structure-backup.git /opt/moodle-structure-backup
cd /opt/moodle-structure-backup
sudo cp .env_respaldos.example .env_respaldos
```

Edita `/opt/moodle-structure-backup/.env_respaldos` y configura como mínimo:

```ini
MOODLE_ROOT="/var/www/moodle"
BACKUP_ROOT="/srv/backups/moodle/arquitectura"
```

`MOODLE_ROOT` debe ser el directorio que contiene `config.php`. En instalaciones recientes con un directorio público separado, el script cargará después las rutas reales desde `$CFG`.

Prepara la carpeta de respaldos con el asistente interactivo:

```bash
sudo php bin/setup.php
```

El asistente lee `.env_respaldos`, detecta el usuario de Moodle (el dueño de `moodledata`, normalmente `www-data`), muestra lo que va a hacer y pide confirmación. Luego:

- crea `BACKUP_ROOT` y sus subcarpetas `_logs`, `_listados` y `_estado`, con ese usuario como dueño y `DIRECTORY_MODE`;
- deja `.env_respaldos` como `root:www-data 0640` y el proyecto legible solo para ese grupo;
- avisa si alguna carpeta superior impide el paso al usuario de Moodle o si falta la extensión `pcntl` o `posix`.

No carga Moodle, así que ejecutarlo como root no deja archivos de root en `moodledata`. Para otra plataforma: `sudo php bin/setup.php --env=/etc/moodle-respaldos/otra.env`. Con `--yes` acepta los valores detectados sin preguntar.

Si `bin/backup_courses.php` encuentra la carpeta sin preparar y se ejecuta en una terminal, ofrece el mismo asistente; en cron termina con un error que indica el comando. Si se ejecuta como root, pide confirmación en la terminal y en cron muestra un aviso, porque Moodle escribe temporales en `moodledata` que deben quedar del usuario de Moodle.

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
| `MINIMUM_FREE_SPACE_MB` | `0` | Espacio libre mínimo en `BACKUP_ROOT` y en el temporal de respaldos de Moodle; `0` lo desactiva. |
| `MAXIMUM_NAME_LENGTH` | `180` | Longitud máxima antes del sufijo de seguridad. |
| `LOG_SUBDIRECTORY` | `_logs` | Subdirectorio de logs. |
| `DIRECTORY_MODE` | `0750` | Permisos de directorios. |
| `FILE_MODE` | `0640` | Permisos de `.mbz` y logs. |
| `RUN_SUBDIRECTORY` | `true` | Cada ejecución crea su propio directorio `PREFIJO_AAAAMMDD_HHMMSS` dentro de `BACKUP_ROOT`. |
| `RUN_DIRECTORY_PREFIX` | vacío | Prefijo de ese directorio; vacío usa el nombre de la última carpeta de `BACKUP_ROOT` (`arquitectura_AAAAMMDD_HHMMSS`). |
| `MAX_PARALLEL` | `2` | Cursos respaldados al mismo tiempo, cada uno en su propio proceso. |
| `COURSE_TIMEOUT_SECONDS` | `7200` | Tiempo máximo por curso; `0` lo desactiva. |
| `RETRY_FAILED` | `1` | Reintentos de cada curso fallido al final del lote. |
| `VERIFY_LEVEL` | `full` | `basic` o `full`; ver *Verificación*. |
| `WRITE_SHA256` | `true` | Crea `archivo.mbz.sha256`. |
| `TEACHER_ROLES` | `editingteacher` | Roles que cuentan como profesor en el listado. |
| `ROLE_LISTING_ROLES` | `editingteacher,manager,teacher,profesor_anexo` | Roles del listado de roles; vacío no lo genera. |
| `TEACHER_ID_IN_FILENAME` | `true` | Agrega la cédula de un profesor al nombre del `.mbz`. |
| `TEACHER_ID_FIELD` | `idnumber` | Campo con la cédula: `idnumber`, `username`, `email` o `profile_field:NOMBRE`. |
| `TEACHER_EXCLUDE_SITE_ADMINS` | `true` | Omite a los administradores del sitio en el listado. |
| `PERIOD_SOURCE` | `category_level:1` | Origen del periodo académico; ver *Listado general*. |
| `CAREER_SOURCE` | `category_level:2` | Origen de la carrera. |
| `SEMESTER_SOURCE` | `category_level:3` | Origen del semestre. |
| `LISTING_DELIMITER` | `;` | Separador del CSV. |
| `LISTING_SUBDIRECTORY` | `_listados` | Subdirectorio de listados. |
| `STATE_SUBDIRECTORY` | `_estado` | Subdirectorio del estado para `--resume` y `--only-modified`. |
| `PHP_BINARY` | el que ejecuta el script | PHP usado para los procesos de cada curso. |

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

Respaldar con 4 cursos simultáneos (por ejemplo de noche):

```bash
sudo -u www-data /usr/bin/php bin/backup_courses.php --parallel=4
```

Respaldar solo los cursos que cambiaron desde su último respaldo correcto:

```bash
sudo -u www-data /usr/bin/php bin/backup_courses.php --only-modified
```

Continuar una ejecución interrumpida, o repetir solo los cursos que fallaron en la última ejecución:

```bash
sudo -u www-data /usr/bin/php bin/backup_courses.php --resume
```

Usar otra configuración:

```bash
sudo -u www-data /usr/bin/php bin/backup_courses.php \
  --env=/etc/moodle/.env_respaldos_nocturnos \
  --categoryid=123
```

## Rendimiento

El programa principal lee categorías y cursos, planifica rutas y reparte el trabajo. Cada curso se respalda en un proceso PHP independiente (`bin/backup_worker.php`), con hasta `MAX_PARALLEL` procesos a la vez. Así:

- el tiempo total se divide aproximadamente entre el número de procesos, mientras el disco y la base de datos no se saturen;
- la memoria de cada curso se libera al terminar su proceso;
- un error fatal de PHP o un curso colgado (`COURSE_TIMEOUT_SECONDS`) solo hacen fallar ese curso, que se reintenta al final (`RETRY_FAILED`);
- desde la segunda ejecución, los cursos más grandes (según su respaldo anterior) empiezan primero, para que uno grande no alargue el final.

Medición en un Moodle 4.5 de prueba con 8 cursos de unos 9 MB (4 núcleos):

| Versión | Procesos | Duración |
| --- | ---: | ---: |
| 1.0.0 (secuencial, sin verificación) | 1 | 13,9 s |
| Actual, verificación `full` | 1 | 20,9 s |
| Actual, verificación `full` | 2 | 9,9 s |
| Actual, verificación `full` | 4 | 4,5 s |

Con un solo proceso la versión actual es más lenta por la verificación y el arranque de un proceso por curso. Con 8 núcleos y la base de datos en el mismo servidor, se recomienda `MAX_PARALLEL=2` en horario laboral y `4` de noche. Mide en cada plataforma con una categoría pequeña antes de subir el valor.

Otras recomendaciones de Moodle:

- `$CFG->backuptempdir` en un disco local rápido, con espacio para el curso más grande multiplicado por `MAX_PARALLEL`, por tres.
- Usar el formato tgz, que no tiene el límite de 4 GB del zip y comprime más rápido: en Moodle 4.5 es el predeterminado salvo que `$CFG->usezipbackups` esté activo; en versiones anteriores revisa la opción experimental `enabletgzbackups`. La verificación acepta ambos formatos.
- Cada respaldo pasa por el almacén de archivos de Moodle y al borrarse queda en `moodledata/trashdir` hasta que la tarea programada de limpieza lo elimina. Durante un lote grande, prevé en `moodledata` espacio equivalente al tamaño total de los respaldos.

### Solo cursos modificados

`--only-modified` omite un curso cuando su último respaldo correcto existe y, desde entonces, no cambiaron `course.timemodified` ni `course.cacherev` (que Moodle actualiza al modificar secciones o actividades), y el registro de eventos no tiene creaciones, ediciones ni borrados en el curso salvo las acciones de estudiantes. La actividad de estudiantes se ignora porque estos respaldos no contienen usuarios. Si no hay un registro de eventos activo, el curso se respalda.

Es opcional: sin la opción, cada ejecución respalda todos los cursos seleccionados.

### Reanudación

El estado se guarda en `BACKUP_ROOT/_estado/estado.json` después de cada curso. Si una ejecución se interrumpe (corte, `Ctrl+C`, `kill`), `--resume` con el mismo `--categoryid` omite los cursos ya terminados. Después de una ejecución completa con fallos, `--resume` repite solo los fallidos.

## Verificación e integridad

Cada respaldo se escribe primero como `archivo.mbz.part` y solo se renombra a `.mbz` después de verificarlo. Si la verificación falla, el archivo se elimina y el curso se marca como fallido.

| Comprobación | `basic` | `full` |
| --- | :---: | :---: |
| La copia es idéntica al archivo generado por Moodle (SHA-1 del almacén de archivos) | sí | sí |
| El `.mbz` se puede abrir con el empaquetador de Moodle y contiene `moodle_backup.xml` | sí | sí |
| `moodle_backup.xml` corresponde al curso, es de tipo `course` y declara `users=0` | sí | sí |
| Todas las preguntas de los bancos del curso (contexto del curso y de sus actividades) están en `questions.xml` | sí | sí |
| Se extraen todos los archivos del `.mbz`, como en una restauración | no | sí |

El banco de preguntas se incluye siempre. En Moodle 4.x se activa el ajuste `questionbank=1`. En Moodle 5.0 o superior ese ajuste ya no existe: los bancos son actividades *Banco de preguntas* (`mod_qbank`) y bancos privados de cada cuestionario, y se incluyen con las actividades; el log lo indica una vez como ajuste que no existe en esa versión. Las preguntas de bancos compartidos (sistema o categoría) que usan los cuestionarios del curso también entran, por eso el respaldo puede tener más preguntas que el curso, nunca menos. Si faltan, con `REQUIRE_QUESTION_BANK=true` el curso falla; con `false` solo se advierte. La cantidad aparece en la columna `preguntas` del listado.

Además, si el respaldo contiene menos actividades que el curso (por ejemplo, un plugin sin soporte de respaldo), se registra una advertencia en el log.

Con `WRITE_SHA256=true`, cada respaldo tiene a su lado `archivo.mbz.sha256` en el formato de `sha256sum`. Para comprobar después todos los archivos, por ejemplo tras copiarlos a otro servidor:

```bash
cd /srv/backups/moodle/arquitectura
find . -name '*.mbz.sha256' -execdir sha256sum -c {} +
```

## Listado general de cursos

Cada ejecución, incluida `--dry-run`, genera `BACKUP_ROOT/_listados/listado_cursos_AAAAMMDD_HHMMSS.csv` en UTF-8 con BOM y separado por `;`, para abrirlo directamente en Excel. Tiene una fila por curso seleccionado:

| Columna | Contenido |
| --- | --- |
| `estado` | `RESPALDADO`, `SIN_CAMBIOS`, `YA_RESPALDADO`, `FALLIDO`, `SIMULADO` o `NO_PROCESADO` |
| `id_curso`, `nombre_corto`, `nombre_completo`, `visible` | Datos del curso |
| `categoria` | Ruta completa de categorías, por ejemplo `Facultad / Carrera / Semestre` |
| `periodo_academico`, `carrera`, `semestre` | Según `PERIOD_SOURCE`, `CAREER_SOURCE` y `SEMESTER_SOURCE` |
| `profesor_cedula`, `profesor_nombres`, `profesor_correo` | Usuarios con un rol de `TEACHER_ROLES` en el curso. Si hay varios, se separan con ` \| ` en el mismo orden en las tres columnas |
| `archivo`, `tamano_bytes`, `sha256` | Respaldo de la ejecución, o el anterior si el curso se omitió |
| `verificacion`, `actividades`, `preguntas`, `duracion_segundos`, `detalle` | Resultado de la verificación, actividades en el respaldo y causa de un fallo |

Los valores predeterminados corresponden a la estructura `Periodo académico / Carrera / Semestre`, por ejemplo `Julio a Diciembre 2026 / Ingeniería en Sistemas / Primer Semestre`. El listado conserva los nombres originales, con tildes; solo los directorios y archivos se normalizan.

`PERIOD_SOURCE`, `CAREER_SOURCE` y `SEMESTER_SOURCE` admiten:

- `customfield:NOMBRE_CORTO`: campo personalizado de curso con ese nombre corto (texto o menú).
- `category_level:N`: nombre de la categoría del nivel N, contando desde 1 en la raíz.
- `category`: nombre de la categoría directa del curso.
- `shortname_regex:/EXPRESION/`: primer grupo capturado del nombre corto, por ejemplo `shortname_regex:/-(20\d\d-[12])$/`.
- `none`.

`TEACHER_ID_FIELD` indica dónde está la cédula: `idnumber` (número de ID del perfil), `username`, `email` o `profile_field:NOMBRE_CORTO` para un campo de perfil personalizado. Si el campo no existe, el log lo advierte y la columna queda vacía.

### Listado de roles

Junto al listado de cursos se genera `listado_roles_AAAAMMDD_HHMMSS.csv`, con una fila por persona y rol en cada curso para los roles de `ROLE_LISTING_ROLES`: curso, periodo, carrera, semestre, rol (nombre corto y nombre visible), cédula, nombres, correo, estado del curso y archivo. Una persona con dos roles en el mismo curso aparece dos veces. Solo cuentan los roles asignados dentro del curso; un rol asignado en el sitio o en una categoría no aparece.

Así el listado de cursos conserva exactamente una fila por curso, y sus columnas de profesor solo muestran `TEACHER_ROLES` (por defecto `editingteacher`).

El listado contiene datos personales de los profesores: se crea con `FILE_MODE` y no debe compartirse fuera del equipo responsable.

## Organización y nombres

Si se procesa la categoría padre `Julio a Diciembre 2026`, un resultado posible es:

```text
BACKUP_ROOT/
├── arquitectura_20260828_231500/
│   ├── listado_cursos_20260828_231500.csv
│   └── Julio_a_Diciembre_2026/
│       └── Ingenieria_en_Sistemas/
│           └── Primer_Semestre/
│               ├── Matematica_Basica-Paralelo_A_20260828_231530.mbz
│               └── Matematica_Basica-Paralelo_A_20260828_231530.mbz.sha256
├── arquitectura_20260904_013000/        (siguiente ejecución)
├── _listados/                       (listados de --dry-run)
├── _estado/
│   └── estado.json
└── _logs/
    └── respaldo_moodle_20260828_231500.log
```

Normalización aplicada:

- Los espacios se convierten en `_`.
- Las tildes, diéresis y la `ñ` se transliteran: `á → a`, `ü → u`, `ñ → n`.
- Se eliminan comillas.
- Los demás caracteres especiales se sustituyen por `_`.
- Los paréntesis y demás signos se sustituyen por `_`; un guion rodeado de espacios queda como `-`.
- Solo quedan letras ASCII sin tildes, números, `_` y `-`. Ejemplo: `Matemática Básica – Paralelo “A”` → `Matematica_Basica-Paralelo_A`.
- Una categoría hermana cuyo nombre normalizado colisione recibe `_YYYYMMDD_HHMMSS`.
- Si el curso tiene profesor (`TEACHER_ROLES`) con cédula, se agrega `_CEDULA` antes de la fecha; con varios profesores, la del primero por apellido que la tenga. Ejemplo: `Matematica_Basica-Paralelo_A_1712345678_20261215_013000.mbz`. Sin cédula, el nombre no la incluye.
- Cada archivo recibe `_YYYYMMDD_HHMMSS.mbz`.
- Una colisión excepcional del archivo en el mismo segundo recibe además `_2`, `_3`, etc.; nunca se sobrescribe silenciosamente.

Cada ejecución escribe en un directorio nuevo con el nombre de la última carpeta de `BACKUP_ROOT` y la fecha y hora de inicio (por ejemplo `arquitectura_20261215_013000`), así que ejecutar dos veces nunca mezcla archivos. `--resume` continúa en el directorio de la ejecución que reanuda. Con `RUN_SUBDIRECTORY=false` se vuelve al comportamiento anterior: el árbol de categorías directamente en `BACKUP_ROOT`.

Al seleccionar una categoría padre, la primera carpeta dentro del directorio de la ejecución es esa categoría. No se anteponen ancestros externos al alcance solicitado.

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

Un archivo de bloqueo dentro de `BACKUP_ROOT` impide dos ejecuciones simultáneas sobre el mismo destino.

El log y la pantalla terminan con la sección `DURACIÓN`: hora de inicio, hora de fin y duración total, por ejemplo `duracion_total=1 h 17 min 12 s`.

Un curso que falla y se va a reintentar se registra como `WARN`. Solo los cursos que quedan fallidos se registran como `ERROR`, y al final del log aparece la sección `CURSOS FALLIDOS` con la causa de cada uno. Para verlos:

```bash
grep -A200 "CURSOS FALLIDOS" /srv/backups/moodle/arquitectura/_logs/respaldo_moodle_AAAAMMDD_HHMMSS.log
```

Las salidas de PHP de cada proceso de curso no se mezclan en el log: el proceso principal copia los mensajes de cada curso al terminarlo. Si un proceso muere sin resultado, el log incluye las últimas líneas que escribió.

## Cron

Ejemplo: todos los domingos a la 01:30 para la categoría `123`, con 4 procesos:

```cron
30 1 * * 0 www-data cd /opt/moodle-structure-backup && /usr/bin/php bin/backup_courses.php --categoryid=123 --parallel=4 >/dev/null 2>&1
```

Varias plataformas en el mismo servidor: un archivo de configuración por plataforma, cada uno con su `MOODLE_ROOT` y su `BACKUP_ROOT`, ejecutados uno detrás de otro para no sumar procesos:

```cron
30 1 * * 0 www-data cd /opt/moodle-structure-backup && for e in /etc/moodle-respaldos/*.env; do /usr/bin/php bin/backup_courses.php --env="$e" --parallel=4; done >/dev/null 2>&1
```

El proyecto no elimina respaldos anteriores. La retención debe definirse por separado después de validar cuántas versiones se necesitan.

## Validación recomendada

1. Ejecutar `--dry-run` y revisar rutas, selección de ocultos y nombres.
2. Respaldar primero una categoría pequeña.
3. Revisar en el log que `effective_settings` contenga `"users":0` y en el listado que todos los cursos estén `RESPALDADO` con verificación `OK`.
4. Restaurar un `.mbz` en un sitio de pruebas compatible.
5. Verificar que no existan participantes matriculados ni entregas, intentos, mensajes, publicaciones, calificaciones o finalizaciones.
6. Verificar secciones, recursos, actividades, banco de preguntas, insignias y competencias.
7. Confirmar el comportamiento de grupos en la versión instalada.
8. Solo después, programar el lote completo.

## Pruebas del proyecto

Las pruebas puras (saneamiento, rutas, listado y estado) no necesitan Moodle:

```bash
php tests/smoke.php
```

La generación real del `.mbz` solo puede validarse dentro de una instalación Moodle con cursos de prueba.
