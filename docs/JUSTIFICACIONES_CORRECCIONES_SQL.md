# Horalia · Correcciones manuales de asistencia mediante SQL

## Dictamen

El detector incremental reconoce altas y cambios SQL sin eventos de Eloquent cuando existe una jornada elegible y la asistencia entra en la ventana de `updated_at`. **El operador debe recalcular los minutos afectados.** El detector lee los valores almacenados. Una corrección de hora por sí sola puede dejar una irregularidad incorrecta y provocar una reevaluación administrativa.

## Prueba local

MariaDB 10.11.19, conexión a 127.0.0.1:3306 y esquema independiente `horalia_testing_mensi9`. Se comprobaron servidor, versión y base seleccionada. Se utilizó una copia aislada con el mismo comando y servicios que el proyecto, HTTP externo bloqueado y disco privado simulado en almacenamiento local. Sin acceso a producción ni a los registros representativos.

Se crearon cuatro personas sintéticas con turno 09:00–18:00 del lunes 21 de diciembre de 2026 en America/Mexico_City, tolerancia de entrada de 10 minutos y reloj controlado. Se activó el historial a las 07:00. Todas las escrituras de asistencias se hicieron con sentencias preparadas de PDO. El comando se ejecutó mediante Artisan dentro de la misma transacción de prueba, revertida al finalizar. Se comprobaron cero asistencias restantes. Este ensayo valida el procesamiento dentro de la misma conexión. En la operación normal se debe confirmar la transacción antes de lanzar el comando por separado.

A las 19:01 aparecieron una falta, una omisión de salida y dos retardos de 25 minutos. Se justificaron la falta y uno de los retardos mediante `Resoluciones::guardar`, con administrador de perfil 2, control total, motivo y un PDF de prueba por resolución. A las 19:45 el comando leyó cero marcas y procesó cero jornadas. Antes del siguiente barrido, las modificaciones SQL habían dejado todas las jornadas sin evaluación programada. Así se comprobó que la evaluación dependió de la lectura incremental.

| Caso | Corrección SQL | Resultado comprobado |
|---|---|---|
| A · Falta justificada | INSERT de 09:00 a 18:00 con ambos minutos en cero y ambas fechas de auditoría a las 19:46 | Falta invalidada. Conservó estado justificada, resolución y documento. Quedó fuera de las vigentes. |
| B · Omisión de salida | UPDATE de salida a las 17:40 con 20 minutos de anticipación y updated_at a las 19:46 | Omisión invalidada y nueva salida anticipada de 20 minutos. Al corregir posteriormente a las 18:00 y poner los minutos en cero se invalidó también la salida anticipada. |
| C · Retardo pendiente | Entrada de 09:35 a 09:05 y minutos de 25 a 0 | Con updated_at antiguo de las 18:00 siguió vigente a las 19:47. Al actualizar solo updated_at a las 19:48 se invalidó en el barrido de las 19:49. |
| D · Retardo justificado | Entrada de 09:35 a 09:20 y minutos de 25 a 10, con updated_at a las 19:46 | Mismo ID, nuevo valor de 10 minutos y estado pendiente. La resolución anterior dejó de ser efectiva por «Cambio material de evidencia». Se conservaron el resultado original, autor, fecha, motivo y PDF. |

**Control de minutos desactualizados.** En B, al cambiar la salida a las 18:00 y actualizar su UTC y updated_at, dejando 20 minutos por error, el barrido de las 19:51 mantuvo la salida anticipada y registró una reevaluación. Al corregir los minutos a cero con nueva fecha de actualización, el barrido de las 19:53 la invalidó.

**Integridad y repetición.** Se compararon todas las columnas de asistencias y pausas antes y después de cada comando mediante SHA-256. Coincidieron en las nueve ejecuciones. El escenario no incluía pausas cargadas. Los cuatro snapshots iniciales y las seis entradas previas de historial permanecieron idénticos. Se verificaron los metadatos y el contenido de los dos PDF mediante hash. Las repeticiones de las 19:54 y 20:30 volvieron a leer las cuatro marcas sin cambiar irregularidades, resoluciones ni historial.

- Cinco filas distintas por empresa, persona, fecha y tipo. Cuatro invalidadas, una vigente y cero duplicados.
- Trece movimientos de historial, con cinco detecciones, dos resoluciones, cuatro invalidaciones y dos reevaluaciones.
- Cero errores y cero jornadas vencidas pendientes al terminar.

## Procedimiento de corrección

### 1. Verificar el destino y la evidencia

Trabajar con autorización y evidencia de la marca real. Registrar responsable, motivo, datos anteriores y fuente de la corrección en la bitácora operativa autorizada. El detector documenta el cambio observado, pero no identifica al operador SQL. No inventar asistencias, fotografías, IP, ubicación ni otros comprobantes.

Los parámetros `:nombre` de las plantillas se enlazan mediante un cliente que admita sentencias preparadas. Verificar el esquema y el reloj antes de escribir.

```sql
SELECT DATABASE(), @@hostname, @@session.time_zone, NOW(), UTC_TIMESTAMP();
SELECT activacion_utc, lista, cursor_marcas FROM justificacion_control WHERE id = 1;
SELECT j.id, j.fecha, j.cierre_utc, j.evaluar_utc, v.zona, v.condiciones
FROM justificacion_jornadas j
JOIN horario_versiones v ON v.id = j.version_id
WHERE j.empresa_id = :empresa AND j.personal_id = :persona AND j.fecha = :fecha;
```

Comprobar que el control esté listo, que corresponda la empresa y que exista la jornada. Revisar turno, tolerancia, centro, modalidad, calendario y coberturas de esa fecha. Las correcciones de jornadas anteriores al corte o sin jornada planificada carecen de garantía de reevaluación. No retroceder el cursor ni alterar el historial para forzarlas.

### 2. Preparar los campos

| Campos | Tratamiento |
|---|---|
| personal_id, fecha | Obligatorios por esquema. Clave única conjunta. Usar la fecha local de inicio de jornada incluso si termina al día siguiente. |
| empresa_id, llegada | Necesarios para que el detector interprete la asistencia como consistente, aunque la tabla permita NULL. No registrar una salida aislada. |
| llegada_utc, timezone_entrada, centro_trabajo_entrada_id, modalidad | Mantener coherencia con la entrada local, su instante UTC, zona IANA, centro y modalidad reales. La modalidad tiene valor predeterminado PRESENCIAL. |
| salida, salida_utc, timezone_salida, centro_trabajo_salida_id | Completar conjuntamente al acreditar una salida. Si no existe, mantenerlos en NULL. Verificar antes que no haya una pausa abierta. |
| minutos_tarde, minutos_salida_temprano | Enteros sin signo, no nulos, valor predeterminado 0. Calcularlos explícitamente. Al actualizar solo una marca conservar el valor válido de la otra. |
| created_at, updated_at | La tabla admite NULL. En altas establecer ambos al momento del alta SQL. En cambios conservar created_at y actualizar siempre updated_at al momento real de la corrección. |

Las marcas locales y UTC son DATETIME. Las fechas de auditoría son TIMESTAMP. En la prueba la sesión de Laravel usó -06:00 y la aplicación America/Mexico_City. Verificar la configuración de cada entorno. Usar CURRENT_TIMESTAMP para las fechas de auditoría con relojes sincronizados. No copiar allí la fecha histórica de la marca. Convertir el instante de cada marca con la zona correspondiente a su fecha, sin suponer un desfase fijo para todos los centros.

### 3. Calcular minutos completos antes de escribir

Aplicar el criterio de [RegistroAsistenciaService::register, scheduleEndsNextDay y scheduledExit](../app/Services/RegistroAsistenciaService.php) usando las condiciones de la jornada que se corrige.

- **Retardo** = máximo entre cero y los minutos completos desde la entrada programada más la tolerancia hasta la llegada real. A las 09:35 con inicio 09:00 y tolerancia 10 corresponden 25. A las 09:05 corresponden 0.
- **Salida anticipada** = máximo entre cero y los minutos completos desde la salida real hasta la salida programada. A las 17:40 con fin 18:00 corresponden 20. Sin salida o con salida a tiempo corresponden 0. El margen de cierre del detector no se suma al horario.
- Si la hora programada de salida es menor o igual a la entrada programada, sumar un día al fin. Comparar instantes correctamente zonificados y truncar fracciones de minuto. Ante ambigüedad de zona o turno, aclarar la evidencia antes de escribir.

### 4. Aplicar una sola operación en una transacción breve

```sql
START TRANSACTION;
SELECT * FROM asistencias
WHERE personal_id = :persona AND fecha = :fecha
FOR UPDATE;
```

Comprobar la identidad y los valores anteriores. Elegir solo la plantilla que corresponda. Para insertar debe haber cero filas. Para actualizar debe existir exactamente una y pertenecer a la empresa prevista.

**Alta de asistencia acreditada**

```sql
INSERT INTO asistencias
  (empresa_id, personal_id, fecha, modalidad,
   llegada, llegada_utc, timezone_entrada, centro_trabajo_entrada_id,
   salida, salida_utc, timezone_salida, centro_trabajo_salida_id,
   minutos_tarde, minutos_salida_temprano, created_at, updated_at)
VALUES
  (:empresa, :persona, :fecha, :modalidad,
   :entrada_local, :entrada_utc, :zona_entrada, :centro_entrada,
   :salida_local, :salida_utc, :zona_salida, :centro_salida,
   :tarde, :anticipada, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
```

**Completar o corregir la salida**

```sql
UPDATE asistencias
SET salida = :salida_local, salida_utc = :salida_utc,
    timezone_salida = :zona_salida, centro_trabajo_salida_id = :centro_salida,
    minutos_salida_temprano = :anticipada, updated_at = CURRENT_TIMESTAMP
WHERE id = :id AND empresa_id = :empresa AND personal_id = :persona AND fecha = :fecha;
```

**Corregir la entrada**

```sql
UPDATE asistencias
SET llegada = :entrada_local, llegada_utc = :entrada_utc,
    timezone_entrada = :zona_entrada, centro_trabajo_entrada_id = :centro_entrada,
    minutos_tarde = :tarde, updated_at = CURRENT_TIMESTAMP
WHERE id = :id AND empresa_id = :empresa AND personal_id = :persona AND fecha = :fecha;
```

Si se corrigen ambas marcas, integrar ambos conjuntos de campos en una sola actualización. Ejecutar inmediatamente `SELECT ROW_COUNT();` y releer la fila. Ante diferencias, conflicto o recuento distinto de uno, ejecutar `ROLLBACK;` y revisar. Si todo coincide, ejecutar `COMMIT;`. No usar DELETE, REPLACE ni cambiar persona, empresa o fecha con este procedimiento. El proceso incremental solo ve la fila actual y puede dejar sin revisar la jornada original.

### 5. Ejecutar y comprobar el detector

Después del COMMIT, esperar al barrido programado o ejecutar en el entorno autorizado una vez.

```sh
php artisan horalia:detectar-irregularidades
```

El [comando incremental](../app/Console/Commands/DetectarIrregularidades.php) lee hasta 200 marcas por consulta entre el cursor menos 30 minutos y el inicio de la ejecución. El solapamiento puede releer cambios recientes. No depender de él para omitir updated_at. Confirmar que el comando obtuvo el bloqueo y que el cursor avanzó hasta la corrección. Si el proceso anunció otra ejecución activa, comprobar el siguiente barrido.

```sql
SELECT id, tipo, minutos, vigente, estado, causa, invalidada_utc
FROM asistencia_irregularidades
WHERE empresa_id = :empresa AND personal_id = :persona AND fecha = :fecha;
SELECT accion, anterior, nuevo, motivo, fecha_utc
FROM justificacion_historial
WHERE irregularidad_id = :evento ORDER BY id;
SELECT id, resultado, efectiva_id, revocada_utc, motivo_revocacion
FROM justificaciones WHERE irregularidad_id = :evento ORDER BY id;
```

Revisar también los comprobantes desde el expediente autorizado. [Detector::lote](../app/Services/Justificaciones/Detector.php) conserva el snapshot inicial. Una invalidación deja la fila histórica con vigente = 0 y puede conservar su estado administrativo. Si el mismo tipo sigue vigente con evidencia material distinta, el evento vuelve a pendiente y la decisión anterior pierde efecto sin borrar su motivo ni adjuntos. La historia conserva el detalle de la reevaluación. No editar manualmente estas tablas. Consultar [Resoluciones::guardar](../app/Services/Justificaciones/Resoluciones.php) para el tratamiento administrativo.

La prueba cubre Justificaciones. No acredita la regeneración automática de reportes ya almacenados ni otros efectos de Eloquent omitidos al escribir SQL.
