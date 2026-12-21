# Horalia · Validación de Justificaciones en MariaDB

20 de diciembre de 2026 · Laravel · PHP 8.2.25 · MariaDB 10.11.19 · InnoDB

**Resultado local satisfactorio tras dos correcciones.** La base representativa quedó migrada y activada con 809 versiones. Las 4,393 asistencias y 1,737 pausas conservaron íntegro su contenido. La base independiente permitió verificar los cuatro tipos, la repetición con datos y la recuperación por lotes. Pasaron 128 pruebas con 1,851 aserciones.

## 1. Alcance y aislamiento

- Se verificó el entorno local del `.env`, la escucha de `mariadbd` en el equipo, la conexión TCP a `127.0.0.1:3306`, el nombre del servidor frente a `gethostname()`, la versión y la base seleccionada. Se usó el controlador Laravel `mysql`.
- **`horalia`** recibió la migración específica, el índice sobre asistencias, la inicialización y las ejecuciones del detector. Se conservaron la línea base y la bitácora. No se ejecutó PHPUnit, restauración, borrado ni generación de marcas de prueba en esta base.
- **`horalia_testing_mensi9`** se creó vacía en el mismo servidor local. PHPUnit se ejecutó desde una copia temporal aislada del proyecto, sin el archivo de entorno del proyecto ni configuración cacheada, con conexión limitada al esquema de pruebas, clave temporal, HTTP externo bloqueado y almacenamiento local simulado. Se usaron correo en memoria, cola síncrona y caché en memoria para PHPUnit. Los ensayos del comando entre procesos usaron caché de base de datos. El esquema de pruebas se dejó disponible. Los casos manuales sintéticos se revirtieron por transacción.
- Sin despliegue, cambios de cron ni uso de servicios, credenciales o almacenamiento de producción. No se editó el archivo de entorno.

Los tiempos totales de los comandos se midieron con `hrtime` alrededor de `Artisan::call` después del arranque de Laravel. SQL corresponde a la suma de tiempos y el conteo de eventos de `DB::listen`. El pico es memoria reservada por PHP, incluye el framework y excluye el servidor MariaDB. Son observaciones locales, sin garantía de rendimiento bajo carga productiva.

## 2. Migración y recuperación

La migración `2026_12_20_000001_create_justificaciones` estaba pendiente en el registro de Laravel. Existían las ocho tablas vacías y faltaba el índice `marcas_actualizadas`. El registro local mostraba `SQLSTATE[42S01] 1050 Table 'justificacion_control' already exists`. MariaDB confirma sentencias DDL individualmente. No se pudo determinar qué interrumpió la ejecución anterior.

Se comparó el resultado de `SHOW CREATE TABLE` de las ocho tablas con el esquema limpio de testing antes de reutilizarlas. Coincidieron. Se corrigió [la migración](../database/migrations/2026_12_20_000001_create_justificaciones.php) en `up()` y `crearTabla()`. Ahora crea lo ausente, contrasta nombres y orden de columnas, índices declarados y referencias foráneas y comprueba las columnas del índice de asistencias. Las discrepancias detectadas interrumpen el proceso. El control automático no compara todos los tipos, valores predeterminados o acciones referenciales. Ante otro esquema parcial conviene repetir la comparación completa de DDL.

| Operación | Total ms | SQL ms | Consultas | Pico MiB |
|---|---:|---:|---:|---:|
| Todas las migraciones desde cero en testing | 13,610.419 | 13,294.26 | 380 | 30 |
| Reanudación de la migración específica en horalia | 1,588.985 | 1,491.99 | 40 | 28 |

### DDL del módulo en la instalación limpia

| Tabla | CREATE TABLE ms | Índices adicionales ms | Claves foráneas ms |
|---|---:|---:|---:|
| justificacion_control | 15.73 | — | — |
| justificacion_ejecuciones | 19.42 | — | — |
| horario_versiones | 18.23 | 106.04 | — |
| justificacion_jornadas | 14.79 | 110.66 | 41.51 |
| asistencia_irregularidades | 19.08 | 158.27 | — |
| justificaciones | 21.57 | 56.15 | 47.92 |
| justificacion_comprobantes | 17.68 | — | 43.03 |
| justificacion_historial | 18.13 | 32.16 | 79.67 |
| asistencias, tabla existente | — | 34.87 | — |
| **Total** | **144.63** | **498.15** | **212.13** |

Las 26 sentencias del módulo sumaron **854.91 ms de SQL** en testing, con 8 creaciones, 13 índices adicionales y 5 claves foráneas. En la base representativa solo hizo falta crear `marcas_actualizadas(updated_at,id)`, en **37.46 ms** sobre 4,393 filas. Laravel registró la migración una vez. Los tiempos de creación limpia no representan una reconstrucción de la base con datos.

## 3. Línea base y repetición en horalia

Se ejecutó `php artisan horalia:detectar-irregularidades --activar` mediante Artisan y se repitió el comando sin opciones. Se volvió a solicitar la activación al final. Véanse [DetectarIrregularidades::handle](../app/Console/Commands/DetectarIrregularidades.php) y [Vigencias::activar y planificar](../app/Services/Justificaciones/Vigencias.php).

| Ejecución | Total ms | SQL ms | Consultas | Pico MiB |
|---|---:|---:|---:|---:|
| Activación | 553.270 | 190.90 | 199 | 32 |
| Repetición 1 | 44.584 | 6.03 | 12 | 28 |
| Repetición 2 | 44.906 | 7.25 | 12 | 28 |
| Repetición 3 | 43.918 | 6.37 | 12 | 28 |
| Segunda activación | 56.166 | 14.18 | 14 | 28 |

- Corte conservado en **2026-12-20 11:59:24 UTC**. Cursor inicial de marcas a las 05:59:24 en la zona de la aplicación. Control listo.
- 809 personas, 809 versiones abiertas distintas, ninguna persona sin versión y cero versiones abiertas duplicadas. Hay nueve zonas horarias. De 792 personas con indicador activo, 618 versiones quedaron activas según las condiciones del módulo. Se programaron 617. La única versión activa sin próxima jornada tenía fecha de baja. Se contaron 117 personas sin centro y 114 sin días laborados, categorías que pueden coincidir.
- La primera jornada programada comenzaba a las 13:00 UTC del 20 de diciembre. Las marcas existentes abarcan del 11 de octubre al 19 de diciembre, con 842 entradas abiertas y ninguna salida aislada. El detector produjo **cero jornadas y cero irregularidades** durante esta ventana. No se retrocedió el corte para reinterpretar datos históricos. La repetición local mide el costo sin trabajo vencido.

## 4. Cuatro irregularidades y conservación de los resultados

En testing se usaron tres personas sintéticas, horario del lunes 21 de diciembre de 09:00 a 18:00, zona America/Mexico_City y reloj controlado desde las 07:00. Las marcas pasaron por [RegistroAsistenciaService::register](../app/Services/RegistroAsistenciaService.php) y sus tareas diferidas. Se ejecutó el [detector](../app/Services/Justificaciones/Detector.php) mediante el comando real.

| Persona | Marcas | A las 18:59 | A las 19:00 |
|---|---|---|---|
| A | Ninguna | Sin falta | Falta |
| B | 09:35 y 17:30 | Retardo de 25 min tras tolerancia y salida anticipada de 30 min | Conserva ambas |
| C | 09:05 sin salida | Sin omisión ni falta | Solo omisión de salida |

| Hora simulada | Total ms | SQL ms | Consultas | Irregularidades acumuladas |
|---|---:|---:|---:|---:|
| 07:00 activación | 91.489 | 21.68 | 25 | 0 |
| 18:59 | 21.370 | 16.29 | 31 | 2 |
| 19:00 | 9.488 | 6.48 | 25 | 4 |
| 19:01 | 5.358 | 4.28 | 12 | 4 |
| 19:02 | 3.789 | 2.74 | 12 | 4 |

Pico de 30 MiB. Los cuatro IDs, tipos, minutos, vigencia y estado pendiente permanecieron iguales tras el cierre. Las marcas sintéticas conservaron su huella. La consulta siguiente devolvió cero grupos en ambos esquemas.

```sql
SELECT empresa_id, personal_id, fecha, tipo, COUNT(*) AS cantidad
FROM asistencia_irregularidades
GROUP BY empresa_id, personal_id, fecha, tipo
HAVING COUNT(*) > 1;
```

## 5. Bloqueos y concurrencia

Se solaparon dos procesos PHP sobre la caché compartida de la base representativa. Se introdujo una espera de dos segundos en el instrumento de medición del primero después de insertar la ejecución. El primero tardó 2,056.556 ms, con 12 consultas y 11.02 ms SQL. El segundo terminó en 42.071 ms con una consulta de 0.52 ms y el mensaje «Ya hay una ejecución activa». Ambos registraron 28 MiB. El segundo devolvió código 0 sin procesar el lote. La siguiente activación pudo adquirir el bloqueo.

En testing se bloqueó una versión recién insertada dentro de una transacción con `FOR UPDATE`. Una segunda conexión al mismo esquema, con espera de un segundo para esa sesión, recibió el error esperado **1205** a los 1,076.51 ms. Tras revertir la primera transacción, la misma consulta terminó sin bloqueo y sin la fila revertida.

El ensayo comprueba exclusión entre comandos y bloqueo de fila de InnoDB. No simula múltiples servidores, expiración del candado, interbloqueos masivos ni alta concurrencia de checadores. El candado `horalia.justificaciones` dura 1,800 segundos. Vigilar la bitácora además del código de salida para distinguir una ejecución omitida.

## 6. EXPLAIN

Se analizaron consultas equivalentes a las principales lecturas. Las filas son estimaciones del optimizador.

| Esquema y consulta | Acceso | Índice elegido | Filas |
|---|---|---|---:|
| Local, últimos 30 min respecto de la última actualización, orden updated_at e id, límite 200 | range | marcas_actualizadas | 3 |
| Local, versiones vencidas | range | horario_versiones_proxima_utc_index | 1 |
| Local, jornadas por evaluar | range | justificacion_jornadas_evaluar_utc_id_index | 1 |
| Local, marcas para 25 personas en la última fecha | range | asistencias_personal_id_fecha_unique | 25 |
| Local, versiones vigentes de esas personas | range | horario_versiones_personal_vigente_unique | 25 |
| Local, incapacidades vigentes por intervalo | ALL | Ninguno | 7 |
| Local, vacaciones por fecha y cabecera | ref / eq_ref | vacaciones_fechas_fecha_index / PRIMARY | 1 / 1 |
| Testing, versiones y jornadas por vencimiento | range | respectivos índices de fecha | 1,001 / 200 |
| Testing, ventana que abarca las 200 marcas | ALL y filesort | Ninguno | 200 |
| Testing, listado vigente con y sin filtro pendiente | range | irregularidad_periodo | 2,200 |
| Testing, búsqueda por empresa, persona, fecha y tipo | const | irregularidad_unica | 1 |

La ventana amplia en testing abarcaba todas las marcas. El rango selectivo local sí utilizó el índice nuevo. El listado sintético concentraba los resultados en una empresa. Repetir con mayor volumen y distribución de estados antes de modificar índices. Tampoco se justifica otro índice solo por el recorrido de siete incapacidades. Las consultas sintéticas están en [JustificacionesTest::test_medicion_por_lotes_y_coste_de_entrada](../tests/Feature/JustificacionesTest.php), habilitadas con `HORALIA_BENCH=1`.

## 7. Rendimiento e impacto en el registro

En testing se añadieron 1,000 personas con turnos de dos días, además de la persona base. Se alternaron 100 registros sin eventos del modelo y 100 con eventos. Se cronometró la llamada a `register` por separado del procesamiento diferido.

| Registro en la segunda corrida | p50 ms | p95 ms |
|---|---:|---:|
| Eventos desactivados | 3.410 | 6.049 |
| Eventos activos | 3.504 | 5.953 |

La diferencia de medianas fue **+0.094 ms**. En la primera corrida fue +0.073 ms. La variación del p95 impide atribuir una mejora. Ambas variantes tenían el índice nuevo. La comparación incluye todos los eventos del modelo y excluye cámara, tráfico móvil, almacenamiento externo y el costo aislado de mantener el índice.

| Fase de la segunda corrida | Tiempo ms | Consultas | Pico PHP acumulado MiB |
|---|---:|---:|---:|
| Activación | 479.03 | 110 | 78.5 |
| Procesamiento diferido de 100 entradas | 390.03 | 1,700 | 78.5 |
| Recuperación de dos jornadas por persona con horario | 1,076.61 | 401 | 78.5 |
| Repetición sin cambios | 7.86 | 9 | 78.5 |

Se comprobaron 2,000 jornadas y 2,200 irregularidades. Las tareas diferidas representaron en promedio 17 consultas y 3.90 ms por entrada con eventos. Aunque se ejecuten después de la respuesta, consumen capacidad del proceso PHP. Priorizar su seguimiento en horarios de entrada masiva.

## 8. Pruebas automatizadas y correcciones

PHPUnit 11.5.56 en la base independiente. Se seleccionaron las pruebas relacionadas con Justificaciones, asistencia móvil, pausas, zonas, evidencias, festivos, horas extra, incapacidades, reportes, vacaciones, bajas, documentos, ubicación e importación de personal. El resultado corresponde a ese conjunto y no certifica todos los módulos de Horalia.

1. Primera corrida de 128 pruebas con 1,845 aserciones y un fallo. [AsistenciaPausasTest](../tests/Feature/AsistenciaPausasTest.php), método `test_checador_pause_flow_uses_pin_proof_and_does_not_require_a_new_photo`, esperaba el ID 1 y obtuvo 37. En MariaDB las reversiones de transacciones pueden dejar huecos de autoincremento. Se corrigieron ambas comprobaciones para usar el ID real creado por la prueba.
2. Se amplió [JustificacionesTest](../tests/Feature/JustificacionesTest.php) para emitir EXPLAIN nativo de MariaDB/MySQL y usar el ID real de empresa en las mediciones. Se conservó el plan de SQLite.
3. Repetición completa del conjunto tras los ajustes con **128 pruebas aprobadas, 1,851 aserciones, 68.230 s y 80.50 MB** según PHPUnit. Se verificaron también la sintaxis PHP de los tres archivos intervenidos y `git diff --check`.

## 9. Integridad y seguimiento

Se leyó cada tabla con `SELECT *` ordenado por ID y se calculó SHA-256 incremental sobre cada fila asociativa serializada con PHP. Coincidieron recuentos y huellas antes de migrar, después de las ejecuciones y al terminar las pruebas independientes.

| Tabla | Filas antes y después | SHA-256 idéntico |
|---|---:|---|
| asistencias | 4,393 | `5e304810e5906989224455cc153a6f817d93baeb6eddb3a76ea3152b0b82289c` |
| asistencia_pausas | 1,737 | `99a5a09e542ba903a0141534120cb25af4ff0771ef16d47aa86297dcb301f6d1` |

**Recomendaciones antes de considerar un despliegue**

1. Observar el primer cierre posterior al corte con actividad representativa y revisar personal sin centro, días o con baja. Preservar el corte para evitar generar faltas históricas.
2. Medir p95 de solicitudes completas y ocupación de procesos con registros simultáneos, tareas diferidas y detector activo. Repetir EXPLAIN con más datos y estados diversos.
3. Verificar la caché compartida entre procesos, monitorear antigüedad del cursor, omisiones por candado, errores y reintentos. Programar la creación del índice fuera del pico de uso por posibles esperas de metadatos.
4. Mantener PHPUnit en un esquema desechable independiente con verificación explícita del destino. Revisar el [procedimiento operativo](JUSTIFICACIONES_OPERACION.md) antes de cualquier cambio de entorno.
