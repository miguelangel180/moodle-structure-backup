# Prompt profesional consolidado

Asume el rol de arquitecto y desarrollador experto en Moodle 4.2 o superior, PHP CLI, Linux, MySQL/MariaDB y las APIs oficiales de respaldo de Moodle.

Diseña un proyecto PHP de calidad de producción para realizar respaldos masivos de aulas virtuales. El proyecto debe utilizar directamente la API oficial de Moodle (`backup_controller`) y no debe depender obligatoriamente de Moosh, ejecutar `mysqldump`, modificar la base de datos ni manipular internamente los archivos `.mbz`.

## Objetivo

Generar un archivo `.mbz` por curso que conserve la estructura y el contenido académico reutilizable, pero que no incluya participantes ni información o actividad generada por usuarios.

## Selección de cursos

- Aceptar el parámetro CLI opcional `--categoryid=ID`.
- Cuando se proporciona, validar la categoría y procesar sus cursos y los de todas sus subcategorías, incluidas las ocultas según configuración.
- Cuando se omite, procesar todos los cursos del sitio y excluir `SITEID`.
- Permitir `--dry-run` para mostrar y registrar el plan sin crear respaldos ni directorios de categorías.
- Permitir `--env=/ruta/archivo` para seleccionar otra configuración.

## Configuración persistente

Usar `.env_respaldos` para configurar:

- ruta absoluta de Moodle;
- raíz absoluta de respaldos;
- inclusión u omisión de cursos ocultos;
- inclusión u omisión de categorías ocultas;
- zona horaria;
- permisos Linux;
- umbral de espacio libre;
- política de detener o continuar ante errores;
- exigencia estricta de banco de preguntas y grupos vacíos.

No almacenar credenciales. Cargar `config.php` de Moodle y usar `$CFG` y `$DB`.

## Estructura de directorios

- Reproducir la jerarquía de categorías de Moodle.
- Si se selecciona una categoría padre, comenzar la ruta en esa categoría y no incluir ancestros externos.
- El nombre de cada directorio debe derivarse exactamente del nombre de la categoría aplicando saneamiento.
- Si dos categorías hermanas producen el mismo nombre saneado, agregar al segundo nombre `_YYYYMMDD_HHMMSS`; resolver colisiones adicionales sin sobrescribir.
- Reutilizar en ejecuciones posteriores los directorios no ambiguos existentes.

## Normalización de nombres

- Reemplazar espacios por `_`.
- Convertir vocales con tilde o diéresis y la `ñ` a letras ASCII sin signo diacrítico.
- Eliminar comillas simples, dobles y tipográficas.
- Sustituir cualquier otro carácter especial por `_`.
- Permitir únicamente `A-Z`, `a-z`, `0-9`, `_`, `-`, `(` y `)`.
- Colapsar guiones bajos repetidos.
- Limitar de forma segura la longitud sin perder la unicidad.

## Nombres de archivos

- Usar el nombre completo saneado del curso.
- Añadir al final `_YYYYMMDD_HHMMSS.mbz` con la zona horaria configurada.
- No sobrescribir silenciosamente archivos existentes.
- Ante una colisión excepcional en el mismo segundo, agregar un contador permitido.

## Contenido del respaldo

Incluir cuando la versión y configuración de Moodle lo permitan:

- configuración general del curso;
- secciones;
- actividades y recursos;
- archivos propios del contenido académico;
- bloques y filtros;
- estructura del libro de calificaciones, sin notas de usuarios;
- banco de preguntas;
- insignias;
- competencias;
- campos personalizados;
- banco de contenido;
- grupos y agrupamientos sin integrantes.

Excluir de forma obligatoria:

- usuarios y participantes;
- matriculaciones individuales;
- asignaciones de roles de usuarios;
- entregas de tareas;
- intentos y respuestas;
- publicaciones, mensajes y comentarios;
- calificaciones e historial de calificaciones;
- logs;
- finalización de usuarios;
- estado xAPI/H5P de usuarios;
- archivos privados o generados por participantes;
- cualquier otra información personal o actividad de usuarios.

Establecer `users=0` como frontera obligatoria de privacidad. Después de aplicar las dependencias del plan y antes de ejecutar el respaldo, volver a leer los valores efectivos. Si `users` no queda en `0` o un ajuste de usuario permanece activo, abortar ese curso y no generar el `.mbz`.

No asumir que todos los nombres de ajustes existen en todas las versiones. Detectarlos en tiempo de ejecución. Los ajustes estructurales obligatorios deben producir un error claro si no están disponibles. Los opcionales deben registrarse con su valor efectivo.

Moodle relaciona el ajuste de grupos con la inclusión de usuarios. Solicitar `groups=1` junto con `users=0` y comprobar el resultado. Si un curso contiene grupos y Moodle fuerza `groups=0`, no inventar ni modificar el `.mbz`: con política estricta, marcar el curso como fallido; con política permisiva explícita, continuar y registrar que los grupos fueron omitidos.

## Operación segura

- Ejecutar únicamente desde CLI.
- Ser compatible con PHP soportado por Moodle 4.2 o superior.
- Validar que Moodle sea 4.2 o posterior.
- Usar consultas parametrizadas o métodos de `$DB`, sin SQL específico de un motor cuando no sea necesario.
- Procesar cada curso en un proceso aislado, con un número configurable de procesos simultáneos, para controlar memoria, CPU y E/S.
- Impedir ejecuciones simultáneas mediante un bloqueo.
- Verificar permisos y espacio libre.
- Liberar siempre `backup_controller` en `finally`.
- Eliminar la copia temporal creada en el área de respaldo de Moodle después de copiar el resultado.
- Eliminar archivos de destino parciales cuando una operación falle.
- Continuar con los demás cursos salvo configuración contraria.
- Devolver códigos de salida diferenciados para éxito, error global y éxito parcial.

## Log final

Crear un log por ejecución que contenga:

- fecha, hora, versión Moodle, alcance y configuración relevante;
- progreso de cada curso;
- ID, nombre, visibilidad, destino, tamaño y duración;
- valores efectivos de los ajustes de respaldo;
- errores y advertencias;
- número de archivos planeados, correctos y fallidos por directorio;
- bytes por directorio;
- totales globales y duración total;
- ubicación del propio log.

## Entregables

1. Proyecto PHP completo sin dependencias innecesarias.
2. `.env_respaldos.example` documentado.
3. Manual de instalación, permisos, ejecución y cron.
4. Ejemplos con y sin `--categoryid` y con `--dry-run`.
5. Pruebas de saneamiento y planificación de rutas que no requieran Moodle.
6. Procedimiento de restauración de prueba para verificar ausencia de participantes.
7. Advertencia expresa de que estos `.mbz` estructurales no sustituyen el respaldo de base de datos, `moodledata`, código y configuración para recuperación ante desastres.

No inventes métodos, ajustes ni compatibilidades. Si Moodle no permite una combinación solicitada, detecta el límite, falla de forma segura o aplica únicamente una política permisiva expresamente configurada, y deja evidencia clara en el log.
