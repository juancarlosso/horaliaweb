# Auditoría final de Justificaciones

## Dictamen

**Preparado para despliegue condicionado a la validación del entorno de destino.** Las pruebas locales de MariaDB aprobaron 16 pruebas y 262 aserciones. Se verificaron el límite UTC inclusivo, la ausencia de retroactividad, la corrección de marcas antiguas, la repetición, la inicialización idempotente, los cuatro tipos originales, las resoluciones conjuntas, la revocación individual y Home Office.

La infraestructura, permisos, respaldo restaurable y almacenamiento privado del destino requieren verificación durante el despliegue autorizado. No se accedió a producción ni se activó su cron.

## Hallazgos y cambios

La implementación anterior carecía de corte específico y permitía programar una revisión de ubicaciones anteriores. La migración aditiva `2026_12_21_000002_create_justificacion_corte_rangos` crea una tabla vacía. El comando `horalia:activar-corte-rangos` inserta una sola fila UTC cuando ya existe la línea base de horarios. Repetirlo conserva el instante original.

El detector compara por separado `llegada_utc` y `salida_utc` con el corte. Un instante igual al corte se admite. Una marca sin UTC verificable se excluye. La hora de actualización permite localizar cambios, pero el instante de la marca determina la elegibilidad. La misma función se usa en la detección inmediata, el cron y los reintentos. Los eventos de ubicación existentes anteriores al corte se conservan sin reevaluación. Los cuatro tipos originales mantienen su corte y lógica.

El comando `horalia:revisar-rangos-justificaciones` quedó retirado y devuelve error sin modificar datos. No ejecutar reconstrucciones históricas.

## Inventario local anterior

Se consultó MariaDB local en modo lectura. Se encontraron cuatro eventos de ubicación de los escenarios sintéticos previos en SOLVENTIA SOFTWARE.

| ID | Código | Tipo | Estado observado |
|---:|---|---|---|
| 17 | JUSR2601-A | Entrada | Pendiente |
| 18 | JUSR2601-A | Salida | Justificada |
| 19 | JUSR2601-B | Entrada | Justificada |
| 20 | JUSR2601-B | Salida | Pendiente |

Los instantes UTC de entrada y salida fueron 20/12/2026 15:00 y 21/12/2026 00:00. La nueva migración y activación no se ejecutaron sobre esta base. Los cuatro eventos permanecen como históricos. No se eliminaron ni se alteraron marcas.

## Pruebas

Se utilizó la base MariaDB local independiente de PHPUnit. Se comprobaron marcas anteriores, iguales y posteriores al corte, salida exactamente en el límite, corrección posterior de una marca antigua, detección inmediata, repetición del cron y reinicialización. La suite incluye los tipos originales, permisos entre empresas, comprobantes, historial, resolución conjunta, revocación y exportación Excel. La prueba de Home Office incluye un resultado de ubicación fuera de rango para comprobar su exclusión.

## Procedimiento de despliegue autorizado

Sustituir las rutas y nombres por los del entorno aprobado. Los comandos siguientes son instrucciones para el operador y permanecen sin ejecutar en producción.

### 1. Respaldo y verificación

Pausar el cron de Justificaciones durante la ventana de despliegue. Verificar la identidad de la base mediante una conexión administrativa autorizada. Usar un archivo de opciones protegido con credenciales de respaldo y permisos restrictivos. Mantener el archivo fuera del repositorio.

~~~sh
mariadb --defaults-extra-file=/ruta/segura/backup.cnf -e 'SELECT DATABASE(), @@hostname, VERSION();' NOMBRE_BD
umask 077
mariadb-dump --defaults-extra-file=/ruta/segura/backup.cnf --single-transaction --routines --triggers --events --hex-blob NOMBRE_BD > /ruta/segura/horalia-antes.sql
sha256sum /ruta/segura/horalia-antes.sql > /ruta/segura/horalia-antes.sql.sha256
sha256sum -c /ruta/segura/horalia-antes.sql.sha256
~~~

Revisar el código de salida y el tamaño del respaldo. Restaurar una copia en un servidor aislado sin ejecución de eventos ni conexiones externas y comparar tablas, recuentos y datos de muestra. Respaldar también el almacenamiento privado de comprobantes y los resultados de reportes. Coordinar la ventana para evitar cambios de esquema durante el respaldo.

### 2. Migraciones

Desde la versión preparada, con la configuración del destino revisada y el cron pausado.

~~~sh
php artisan migrate:status
php artisan migrate --force
php artisan migrate:status
~~~

Comprobar que `justificacion_corte_rangos` esté vacía. Una migración no activa el corte.

### 3. Línea base de horarios

Consultar `SELECT * FROM justificacion_control;`. Si no está lista, ejecutar `php artisan horalia:detectar-irregularidades --activar` y verificar `lista = 1`. Si ya está lista, conservar su corte y evitar reinicializaciones innecesarias. Revisar empleados sin versión y configuración incompleta.

### 4. Corte de ubicación

En el momento aprobado de activación, ejecutar `php artisan horalia:activar-corte-rangos`. Verificar la fila con `SELECT * FROM justificacion_corte_rangos;`. Guardar el instante UTC en la bitácora del cambio. Repetir el comando solo si se necesita confirmar idempotencia. No ejecutar el comando retirado de revisión histórica.

### 5. Cron

Verificar que exista una caché compartida con soporte de bloqueos y permisos de escritura para el usuario del servicio. Configurar una sola entrada del cron del sistema bajo ese usuario, sustituyendo rutas según el servidor.

~~~cron
*/30 * * * * cd /ruta/horalia && /ruta/php artisan horalia:detectar-irregularidades >> /ruta/logs/justificaciones-cron.log 2>&1
~~~

El detector usa un bloqueo de caché de 1,800 segundos. Confirmar que no exista otro cron o tarea equivalente. Comprobar la siguiente ejecución y la rotación del log.

### 6. Permisos, reportes y comprobantes

Con una cuenta de administrador de empresa con control total, verificar acceso a su empresa y denegación de otra empresa. Revisar resolución individual y conjunta en un entorno de validación autorizado. Confirmar que los comprobantes se sirven mediante rutas autenticadas y que el disco privado está configurado y accesible. Generar un reporte nuevo y su Excel con permisos adecuados. Comprobar que los reportes previos siguen disponibles sin regenerarlos.

### 7. Monitoreo

~~~sql
SELECT * FROM justificacion_corte_rangos;
SELECT id, inicio_utc, fin_utc, estado, metricas
FROM justificacion_ejecuciones ORDER BY id DESC LIMIT 20;
SELECT COUNT(*) AS pendientes, MIN(evaluar_utc) AS mas_antigua
FROM justificacion_jornadas WHERE evaluar_utc <= UTC_TIMESTAMP();
SELECT empresa_id, personal_id, fecha, tipo, COUNT(*) AS cantidad
FROM asistencia_irregularidades
GROUP BY empresa_id, personal_id, fecha, tipo HAVING COUNT(*) > 1;
~~~

Vigilar errores, antigüedad de pendientes, duración, cursor de marcas y bloqueos. Revisar excepciones de ubicación sin UTC. Investigar desviaciones antes de ampliar capacidad o cambiar cortes.

### 8. Reversión con históricos

Pausar la entrada del cron y esperar la salida de la ejecución activa. Registrar el corte, las últimas ejecuciones y los pendientes. Revertir la versión de aplicación mediante el procedimiento de releases del entorno, conservando las tablas y los comprobantes. Verificar que la versión anterior pueda leer los tipos nuevos. Si no puede, mantener deshabilitado el acceso al módulo y los reportes afectados hasta aplicar una versión compatible. No reactivar un detector antiguo que carezca del corte.

No ejecutar `migrate:rollback` sobre estas tablas ni restaurar encima de datos posteriores al respaldo. Para una recuperación completa, restaurar primero en un entorno aislado y reconciliar los cambios posteriores con el responsable de datos.

## Datos sintéticos y alcance

Los empleados locales con códigos JUSR2601-A y JUSR2601-B y los escenarios previos JUS261220 no forman parte de las migraciones ni de un seeder de producción. Sus registros permanecen únicamente en la base local donde se crearon. Desplegar el código y las migraciones sin copiar bases locales, archivos de prueba, capturas ni respaldos al destino. Verificar el artefacto de release antes de publicarlo.

Las pruebas acreditan el comportamiento en MariaDB local. El desempeño con carga productiva, la configuración del cron, los permisos del sistema operativo y el acceso al almacenamiento del destino quedan sujetos a verificación en el entorno autorizado.
