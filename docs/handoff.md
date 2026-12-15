# Handoff: respaldo estructural de aulas virtuales Moodle

Este documento resume lo construido en `moodle-structure-backup` (versión 2.4.0, 15 de diciembre de 2026). Sirve como punto de partida para otro script de respaldos de aulas virtuales: explica qué hace el script, cómo está armado, qué decisiones se tomaron y qué problemas reales aparecieron.

- Repositorio privado: https://github.com/miguelangel180/moodle-structure-backup (rama `main`)
- Responsable: Miguel Angel (GitHub `miguelangel180`)
- Idioma del proyecto: español (código comentado en inglés, mensajes, logs, documentación y nombres de columnas en español)

---

## 1. Objetivo y contexto

- Generar un `.mbz` por aula virtual (curso) que conserve la **estructura y el contenido académico reutilizable**, sin participantes ni datos de usuarios. El banco de preguntas es obligatorio.
- Organizar los respaldos según la **jerarquía de categorías** de Moodle.
- Se usa en unas **10 plataformas Moodle** con unas **200 aulas cada una** (el número varía por plataforma).
- No reemplaza el respaldo completo del sitio (base de datos, `moodledata`, código y `config.php`).

### Estructura de categorías de las plataformas

```
Julio a Diciembre 2026          (nivel 1: periodo académico)
  └─ Nombre de la carrera       (nivel 2: carrera)
       ├─ Primer Semestre       (nivel 3: semestre)
       ├─ Segundo Semestre
       └─ ...
```

### Servidor de referencia (plataforma "arquitectura")

| Dato | Valor |
| --- | --- |
| Moodle | **5.1.3+** (versión de base de datos 2025100603) |
| CPU | 8 núcleos Intel Xeon Sapphire Rapids (KVM), 1 hilo por núcleo |
| RAM | 32 GB |
| Base de datos | MySQL/MariaDB en el mismo servidor (`/var/lib/mysql`) |
| `moodledata` | en `/var` (846 GB, 450 GB libres) |
| Destino de respaldos | `/srv/backups` (LV propio de 89 GB) |
| Usuario web | `www-data` |
| Ruta del proyecto | `/opt/moodle-structure-backup` |
| `BACKUP_ROOT` en uso | `/srv/backups/moodle/arquitectura` |
| Cédula del docente | campo `idnumber` del usuario ("Número de ID") |

---

## 2. Requisitos del usuario (acumulados)

1. Respaldos rápidos y efectivos para unas 200 aulas por plataforma.
2. Sin usuarios ni datos de participantes (`users=0`), **con banco de preguntas**.
3. Directorios y nombres de archivo **sin tildes, sin ñ y sin caracteres especiales**: solo `A-Z a-z 0-9 _ -`.
4. **Verificar** cada respaldo y generar un **archivo hash por respaldo**.
5. **Listado general CSV** de cursos con categoría, periodo, carrera, semestre y profesor (cédula, nombres completos y correo).
6. Cada ejecución en una **carpeta nueva** con el nombre de la última carpeta de `BACKUP_ROOT` más fecha y hora: `arquitectura/arquitectura_AAAAMMDD_HHMMSS/`.
7. **Asistente interactivo** que crea `BACKUP_ROOT` con dueño y permisos correctos.
8. **Cédula del profesor en el nombre del `.mbz`**, antes de la fecha. Si hay varios docentes, solo una cédula.
9. Profesor = rol `editingteacher`. Además, un **listado de roles** aparte con `editingteacher`, `manager`, `teacher` y `profesor_anexo`, para que el listado de cursos tenga una sola fila por curso.
10. Mostrar al final **cuánto duró** la ejecución.
11. El usuario quiere **revisar la interpretación antes de aprobar** cambios que alteran nombres o estructura de archivos.

---

## 3. Uso

```bash
# Instalar o actualizar (repositorio privado: token de solo lectura o deploy key)
sudo git clone https://github.com/miguelangel180/moodle-structure-backup.git /opt/moodle-structure-backup
cd /opt/moodle-structure-backup && sudo git pull

# Configurar
sudo cp .env_respaldos.example .env_respaldos
sudo nano .env_respaldos            # MOODLE_ROOT y BACKUP_ROOT

# Preparar la carpeta (una vez por plataforma, como root)
sudo php bin/setup.php

# Simular (no crea .mbz; genera log y listados en _listados/)
sudo -u www-data php bin/backup_courses.php --dry-run --categoryid=ID

# Respaldar
sudo -u www-data php bin/backup_courses.php --categoryid=ID --parallel=4

# Continuar una ejecución cortada, o repetir solo los fallidos
sudo -u www-data php bin/backup_courses.php --categoryid=ID --resume

# Solo cursos con cambios docentes desde su último respaldo
sudo -u www-data php bin/backup_courses.php --only-modified

# Ver los fallidos del último log
grep -A100 "CURSOS FALLIDOS" $(ls -t /srv/backups/moodle/arquitectura/_logs/*.log | head -1)

# Comprobar hashes después de copiar
find /srv/backups/moodle/arquitectura -name '*.mbz.sha256' -execdir sha256sum -c {} +
```

Opciones CLI: `--categoryid=ID`, `--dry-run`, `--resume`, `--only-modified`, `--parallel=N`, `--env=RUTA`, `-h`.

Códigos de salida: `0` todo correcto, `1` error global (configuración, versión, bloqueo, permisos), `2` lote terminado con cursos fallidos.

### Resultado en disco

```
/srv/backups/moodle/arquitectura/                 (BACKUP_ROOT, dueño www-data, 0750)
├── arquitectura_20261215_013000/                 (una carpeta por ejecución)
│   ├── listado_cursos_20261215_013000.csv
│   ├── listado_roles_20261215_013000.csv
│   └── Julio_a_Diciembre_2026/
│       └── Diseno_Textil_e_Indumentaria/
│           └── Primer_Semestre/
│               ├── Patronaje_Basico_1712345678_20261215_013002.mbz
│               └── Patronaje_Basico_1712345678_20261215_013002.mbz.sha256
├── _logs/        respaldo_moodle_AAAAMMDD_HHMMSS[_dry-run].log
├── _listados/    listados de --dry-run
├── _estado/      estado.json (para --resume y --only-modified) y tmp/
└── .moodle_structure_backup.lock
```

---

## 4. Arquitectura

PHP CLI puro, sin Composer ni Moosh. Usa la API oficial `backup_controller` de Moodle y `$DB`, sin SQL propio de un motor. Es compatible con PHP 8.0+ y Moodle 4.2+, y se probó en Moodle 4.5.17 y 5.1.10. Tiene 3.700 líneas.

```
bin/backup_courses.php   Orquestador: valida carpeta, carga Moodle, planifica, reparte, escribe log y listados.
bin/backup_worker.php    Un proceso por curso: carga Moodle, respalda, verifica, devuelve JSON.
bin/setup.php            Asistente interactivo de carpeta y permisos (sin cargar Moodle).

src/Application.php        Flujo principal: selección, metadatos, salto por --resume/--only-modified,
                           orden por tamaño, cola con reintentos, directorio por ejecución, listados, duración.
src/WorkerPool.php         proc_open con hasta MAX_PARALLEL hijos, timeout (SIGTERM y luego SIGKILL),
                           salida de cada hijo a archivo temporal, terminateAll() ante Ctrl+C.
src/BackupService.php      backup_controller: users=0, ajustes estructurales y de privacidad, verificación
                           de ajustes efectivos, .part, verificación, rename, .sha256, limpieza en finally.
src/BackupVerifier.php     SHA-1 contra el almacén de Moodle, apertura con mbz packer, moodle_backup.xml
                           (curso, tipo, users=0), conteo de preguntas (XMLReader), extracción completa (full).
src/CourseCatalog.php      Categorías y cursos del alcance (incluye ocultos según configuración).
src/CategoryPathPlanner.php Rutas de directorio saneadas; resuelve colisiones de hermanas con fecha.
src/CourseMetadata.php     Consultas en bloque: grupos, roles/profesores, periodo, carrera, semestre.
src/ChangeDetector.php     Detección de cambios para --only-modified.
src/StateStore.php         estado.json atómico (tmp + rename): último éxito por curso y ejecución actual.
src/CourseListing.php      listado_cursos (una fila por curso).
src/RoleListing.php        listado_roles (una fila por persona y rol).
src/CsvWriter.php          CSV UTF-8 con BOM, ";" y protección contra fórmulas.
src/Setup.php              Detección del usuario web, creación de carpetas, chown/chmod, avisos.
src/PathSanitizer.php      Normalización de nombres.
src/Config.php             Lectura y validación de .env_respaldos.
src/LogWriter.php / BufferLogger.php / Logger.php   Log por ejecución y buffer del worker.
src/RunSummary.php, RunLock.php, Filesystem.php, BackupResult.php, CourseSelection.php
tests/smoke.php            Pruebas sin Moodle: saneamiento, rutas, listado CSV, estado.
```

### Flujo de una ejecución

1. `Config::fromFile()` valida `.env_respaldos`.
2. `Setup::isReady()`: si `BACKUP_ROOT` no está lista, ofrece el asistente en una terminal. En cron intenta crearla y, si no puede, falla con el comando a ejecutar. Si se ejecuta como root, pide confirmación.
3. Carga `config.php` de Moodle y comprueba la versión (4.2 o superior).
4. Toma el bloqueo (`flock` en `BACKUP_ROOT`).
5. Selecciona cursos y planifica rutas. Carga los metadatos en bloque.
6. Decide qué saltar (`--resume`, `--only-modified`) y ordena por tamaño del respaldo anterior, de mayor a menor (los cursos sin historial van primero).
7. Crea `arquitectura_AAAAMMDD_HHMMSS/` o reutiliza la carpeta de la ejecución que reanuda.
8. Lanza los workers. Cada uno crea `.part`, lo verifica, lo renombra a `.mbz` y escribe `.sha256`, y devuelve un JSON. El padre copia los mensajes del hijo al log en orden y guarda el estado después de cada curso.
9. Al final de la cola, reintenta los fallidos (`RETRY_FAILED`).
10. Escribe los listados, la sección `CURSOS FALLIDOS`, el resumen por directorio, el resumen global y la sección `DURACIÓN`.

### Ajustes del backup_controller

- Obligatorio: `users=0`, que se verifica después de aplicar las dependencias del plan y otra vez en `moodle_backup.xml`.
- Estructurales en 1: `activities`, `blocks`, `files`, `filters`, `permissions`, `badges`, `groups`, `competencies`, `customfield`, `contentbankcontent`, `legacyfiles`, y `questionbank` **solo si existe** (ver 6.1).
- Forzados a 0 y verificados: `anonymize`, `role_assignments`, `comments`, `calendarevents`, `userscompletion`, `logs`, `grade_histories`, `xapistate`.
- Un ajuste opcional que no existe en la versión instalada se informa **una sola vez por ejecución** en el log.

---

## 5. Configuración (`.env_respaldos`)

| Variable | Predeterminado | Uso |
| --- | --- | --- |
| `MOODLE_ROOT` | obligatoria | Carpeta con `config.php` |
| `BACKUP_ROOT` | obligatoria | Carpeta base de la plataforma |
| `RUN_SUBDIRECTORY` | `true` | Carpeta por ejecución |
| `RUN_DIRECTORY_PREFIX` | vacío | Vacío = nombre de la última carpeta de `BACKUP_ROOT` |
| `MAX_PARALLEL` | `2` | Procesos simultáneos (se recomiendan 2 de día y 4 de noche con 8 núcleos) |
| `COURSE_TIMEOUT_SECONDS` | `7200` | Límite por curso |
| `RETRY_FAILED` | `1` | Reintentos al final |
| `VERIFY_LEVEL` | `full` | `basic` o `full` |
| `WRITE_SHA256` | `true` | `.mbz.sha256` |
| `TEACHER_ROLES` | `editingteacher` | Profesores: listado de cursos y cédula en el nombre |
| `ROLE_LISTING_ROLES` | `editingteacher,manager,teacher,profesor_anexo` | Listado de roles |
| `TEACHER_ID_FIELD` | `idnumber` | `idnumber`, `username`, `email`, `profile_field:X` |
| `TEACHER_ID_IN_FILENAME` | `true` | Cédula en el nombre del `.mbz` |
| `TEACHER_EXCLUDE_SITE_ADMINS` | `true` | Omite a los administradores del sitio en los listados |
| `PERIOD_SOURCE` / `CAREER_SOURCE` / `SEMESTER_SOURCE` | `category_level:1/2/3` | También `category`, `customfield:X`, `shortname_regex:/.../`, `none` |
| `LISTING_DELIMITER` | `;` | Excel en español |
| `INCLUDE_HIDDEN_COURSES` / `INCLUDE_HIDDEN_CATEGORIES` | `true` | |
| `REQUIRE_EMPTY_GROUPS` | `true` | Falla si hay grupos y Moodle fuerza `groups=0` |
| `REQUIRE_QUESTION_BANK` | `true` | Falla si faltan preguntas |
| `MINIMUM_FREE_SPACE_MB` | `0` (ejemplo: 10240) | En `BACKUP_ROOT` y en el temporal de Moodle |
| `STOP_ON_ERROR`, `VERBOSE_ERRORS`, `BACKUP_TIMEZONE` (`America/Guayaquil`), `MAXIMUM_NAME_LENGTH`, `LOG_/LISTING_/STATE_SUBDIRECTORY`, `DIRECTORY_MODE` (`0750`), `FILE_MODE` (`0640`), `PHP_BINARY` | | |

---

## 6. Decisiones y lecciones aprendidas

### 6.1 Moodle 5.x eliminó el ajuste `questionbank` (error real en producción)

En la primera ejecución en "arquitectura" (Moodle 5.1) fallaron **los 178 cursos** con `La versión instalada de Moodle no expone el ajuste requerido: questionbank`. Desde Moodle 5.0, los bancos de preguntas son actividades `mod_qbank` (más los bancos privados de cada cuestionario) y se respaldan con `activities=1`. La raíz del plan ya no tiene `questionbank` ni `competencies`.

Solución: exigir `questionbank` solo si existe, y validar el banco **contando preguntas**. Se cuentan las `question_bank_entry` de `questions.xml` y se comparan con las entradas de las categorías de preguntas del contexto del curso y de sus contextos hijos. El respaldo puede tener **más** preguntas (las compartidas que usa un cuestionario), nunca menos. Se comprobó restaurando en 5.1: volvieron las 5 preguntas, 1 `qbank` y 0 participantes.

**Para otro script:** no dar por hecho que existe un ajuste de respaldo; detectarlo en tiempo de ejecución y probar en la versión real del cliente.

### 6.2 Rendimiento

- El costo está dentro de `execute_plan()` (copiar archivos, comprimir, guardar en el almacén de archivos), no en las consultas.
- Un **proceso por curso** con `proc_open` en paralelo da el mayor ahorro, libera la memoria de cada curso y aísla los fallos fatales de PHP. Con 8 cursos de unos 9 MB en 4 núcleos: la versión 1.0.0 secuencial tardó 13,9 s; la actual tardó 20,9 s con 1 proceso, 9,9 s con 2 y 4,5 s con 4.
- Arrancar un proceso por curso y verificar cuesta unos 0,7 s por curso. Por eso la versión actual con 1 proceso es más lenta que la original.
- Los cursos se ordenan por el tamaño de su respaldo anterior, de mayor a menor, para que un curso grande no quede solo al final.
- Las consultas de grupos, profesores y semestres se hacen **en bloque**, no una por curso.
- Moodle 4.5+ usa tgz por defecto (salvo `$CFG->usezipbackups`). El verificador acepta zip y tgz con `get_file_packer('application/vnd.moodle.backup')`.
- Cada respaldo pasa por el almacén de archivos de Moodle (`filedir`) y, al borrarse, queda en `moodledata/trashdir` hasta que corre el cron de limpieza. En `moodledata` hay que prever espacio igual al tamaño total del lote.

### 6.3 Robustez

- El archivo se escribe como `.part`, se verifica y solo después se renombra a `.mbz`. Nunca queda un `.mbz` a medias.
- En el worker, `SIGTERM` se convierte en una excepción con `pcntl_async_signals`, para que los `finally` destruyan el controlador y borren los parciales. El padre también limpia `.part` si el hijo muere.
- Un fallo que se va a reintentar se registra como `WARN`; un fallo final, como `ERROR`, y además aparece en la sección `CURSOS FALLIDOS`. Antes, los ERROR de primeros intentos confundían al revisar el log.
- `estado.json` se guarda con escritura atómica después de cada curso.
- `--only-modified` considera `course.timemodified`, `course.cacherev` (que cambia al editar secciones o actividades) y los eventos del logstore con `crud <> 'r'`, excluyendo `edulevel = participating` y `course_backup_created`. Compara con `>=` para no perder cambios del mismo segundo. Si hay duda, respalda.

### 6.4 Permisos y usuario

- El respaldo debe correr como `www-data`: Moodle escribe temporales en `moodledata`. Como root, el script pide confirmación en una terminal y muestra un aviso en cron.
- `setup.php` **no carga Moodle** (lee `dataroot` de `config.php` con una expresión regular), para no dejar archivos de root en `moodledata`. Detecta el usuario web por el dueño de `moodledata`.
- `posix_getgrall()` no existe en PHP. Para saber si un usuario pertenece al grupo de una carpeta se usa `posix_getgrgid(filegroup())['members']`.
- `config.php` debe poder leerlo `www-data`.

### 6.5 Nombres y listados

- `PathSanitizer`: translitera (intl `Any-Latin; Latin-ASCII`), cambia espacios por `_`, cualquier otro signo (incluidos los paréntesis) por `_`, deja `_-_` como `-` y limita la longitud con un hash. Ejemplo: `Matemática Básica – Paralelo “A”` → `Matematica_Basica-Paralelo_A`.
- Las colisiones agregan `_2`, `_3` (sin paréntesis). Las categorías hermanas con el mismo nombre reciben la fecha y hora.
- Nombre del `.mbz`: `NombreCurso[_CEDULA]_AAAAMMDD_HHMMSS.mbz`. La cédula es la del primer `editingteacher` por apellido que la tenga.
- Los CSV usan UTF-8 con BOM y `;`, y conservan los nombres originales con tildes. Las celdas que empiezan con `= + - @` llevan un apóstrofo delante. Varios profesores van separados por ` | `, en el mismo orden en las columnas de cédula, nombres y correo.
- Columnas de `listado_cursos`: estado, id_curso, nombre_corto, nombre_completo, categoria, periodo_academico, carrera, semestre, visible, profesor_cedula, profesor_nombres, profesor_correo, archivo, tamano_bytes, sha256, verificacion, actividades, preguntas, duracion_segundos, detalle.
- Estados: `RESPALDADO`, `SIN_CAMBIOS`, `YA_RESPALDADO`, `FALLIDO`, `SIMULADO`, `NO_PROCESADO`.
- Columnas de `listado_roles`: id_curso, nombre_corto, nombre_completo, periodo_academico, carrera, semestre, rol, rol_nombre, cedula, nombres, correo, estado_curso, archivo. Solo incluye asignaciones de rol en el contexto del curso.

---

## 7. Cómo se probó (reutilizable)

Se instaló Moodle real en el contenedor de trabajo, sin depender del servidor del cliente:

1. `git clone --depth 1 -b MOODLE_405_STABLE https://github.com/moodle/moodle` (y `MOODLE_501_STABLE`). La descarga por `codeload` estaba bloqueada; `git clone` funcionó.
2. PostgreSQL local, más `admin/cli/install.php --non-interactive`. Hace falta `max_input_vars=5000` en el php.ini de CLI, y `dataroot` fuera de la carpeta padre del código.
3. Cursos: `admin/tool/generator/cli/maketestcourse.php --size=XS|S --bypasscheck`, más categorías y usuarios con la API (`core_course_category::create`, `create_course`, `enrol_user`, `role_assign`, `create_role`).
4. Preguntas: el generador `core_question` requiere PHPUnit. Funcionó **importar Moodle XML** con `qformat_xml` en una categoría creada a mano. En 5.1 se creó el banco con `question_bank_helper::create_default_open_instance()`.
5. Fallos simulados con un `PHP_BINARY` envoltorio: `memory_limit=4M` para provocar un error fatal y `sleep` para provocar un timeout. También se probó la interrupción del padre con `kill -TERM` y luego `--resume`.
6. Verificador probado con curso equivocado, SHA-1 equivocado y archivo truncado: los tres casos se rechazan.
7. Restauración con `admin/cli/restore_backup.php` para confirmar las preguntas y la ausencia de participantes.
8. Interactividad probada con `script -qec "..." /dev/null` y respuestas por tubería.

---

## 8. Ideas pendientes o posibles para el siguiente script

- Retención automática (borrar carpetas de ejecución antiguas), que aún no está definida.
- Copia o sincronización a otro servidor y verificación posterior con los `.sha256`.
- Notificación por correo al terminar, con el resumen y los cursos fallidos.
- Un orquestador para las 10 plataformas (un `.env` por plataforma en secuencia; ya hay un ejemplo de cron en el README).
- Primer orden por tamaño sin historial (consulta del tamaño de archivos por curso), descartado por costo en tablas `files` grandes.
- Para otros tipos de respaldo (por ejemplo con usuarios o calificaciones) se puede reutilizar casi todo: `WorkerPool`, `StateStore`, `BackupVerifier` (ajustando la comprobación `users=0`), `CsvWriter`, `Setup`, `PathSanitizer`, `CourseMetadata` y el patrón `.part`, verificación, `rename` y `.sha256`. `BackupService` tiene en un solo lugar la lista de ajustes y las comprobaciones de privacidad.

## 9. Forma de trabajo acordada

- Explicar la interpretación y esperar el visto bueno cuando el cambio altera nombres, estructura de carpetas o listados.
- Probar cada versión en Moodle 4.5 y 5.1 antes de subirla.
- Subir cada versión a `main` con un mensaje de commit en español que describa el cambio, y actualizar `VERSION`, `README.md` y `.env_respaldos.example`.
- Historial: 1.0.0 secuencial → 2.0.0 paralelo, verificación, hash y listado → 2.1.0 periodo, carrera y semestre, nombres sin paréntesis → 2.2.0 carpeta por ejecución y verificación de preguntas → 2.2.1 compatibilidad con Moodle 5.x → 2.3.0 asistente interactivo y nombre de carpeta → 2.4.0 cédula en el nombre, listado de roles y duración.
