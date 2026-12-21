# Horalia · Justificaciones de Asistencia

Implementación Laravel sobre `189cab4`. Respecto a la [auditoría](AUDITORIA_JUSTIFICACIONES_ASISTENCIA.md) de `49c95d0`, ese commit solo incorporó el informe. Prevalece el requerimiento funcional de 20 de diciembre de 2026. Este documento describe el código y las pruebas locales. El despliegue, la migración de la base operativa y la activación en servidor quedan pendientes de autorización.

## Alcance y decisiones

- Operación → Justificaciones requiere perfil 2 y `users_empresas.control_total` para la empresa concreta. Se comprueba el ámbito en el servidor, también en archivos e historial. El perfil 1 no recibe acceso al módulo.
- Faltas, retardos, salidas anticipadas y omisiones de salida son eventos separados. No hay irregularidades por pausas ni por entrada omitida. Una salida aislada se registra como diagnóstico. Una entrada sin salida nunca genera falta.
- Los minutos se leen de la asistencia original. El detector no guarda cambios en asistencias ni pausas. Los originales, las horas trabajadas y las reglas de horas extras se preservan. Las faltas se reportan en Incidencias y no se agregan como checadas.
- La fecha laboral es la del inicio, también para festivos y nocturnos. El fin se obtiene de `RegistroAsistenciaService::scheduledExit()`. Si la salida es menor o igual a la entrada, corresponde al día siguiente. El cierre se evalúa en UTC exactamente 60 minutos después del fin. El cron puede reflejarlo hasta el siguiente barrido.
- Se exige día laborado con horario completo y vigencia comprobable al comienzo programado. Una jornada iniciada antes de la primera captura verificable queda fuera, incluso el día del lanzamiento o alta. Un cambio posterior al inicio conserva la versión de esa jornada. No se reconstruyen periodos anteriores. Los cambios de vigencia retroactivos requieren decisión funcional.
- El catálogo aporta una copia de las horas al horario individual. Modificar el catálogo no modifica esa copia. Se registra la referencia de catálogo observada en cada versión. Un alta por importación pasa por `AltaPersonal::crear()`. El registro inicial de una empresa sin horario no genera jornadas hasta una asignación válida.
- El trabajo durante vacaciones o incapacidad se mantiene como incidencia informativa. Se excluyen las cuatro desviaciones si no hay obligación temporal por cobertura. Se utilizan solo fechas contabilizadas de vacaciones registradas y días laborables del snapshot de incapacidad vigente. Los festivos se consideran según el día inicial y `trabaja_festivos`. Home Office conserva las mismas reglas temporales.
- Justificar, declarar no justificada y revocar requieren motivo de hasta 5,000 caracteres. Solo una resolución positiva acepta de cero a tres PDF, JPG, JPEG, PNG o WEBP. Se usa `filesystems.personal_document_max_kb` por archivo. El respaldo es 10,240 KB. Se reutilizan carpetas UUID privadas en Wasabi y se compensan cargas parciales. No se crean documentos de Mi Perfil.
- Una revocación de cualquier resultado vuelve a pendiente. La invalidación por cambio de evidencia o cobertura conserva el expediente. Al reactivar, se mantiene la resolución si coincide la evidencia material. Si cambia, se registra la reevaluación automática, se retira la decisión efectiva y se vuelve a pendiente. La llegada y el retardo no pierden su resolución por completarse la salida.
- No se añadieron solicitudes, aprobadores, nómina, permisos con goce ni cambios en Titanium.

## Instalación y corte

1. Comprobar respaldo, conexión de Laravel, hora del servidor, zona de la aplicación, centros con zonas IANA y horarios válidos. Validar el límite efectivo de carga de PHP y servidor HTTP, el acceso privado a Wasabi y la cola de limpieza existente. Comprobar que cada administrador tenga el control correcto.
2. Usar una caché con bloqueos atómicos compartida por las instancias, por ejemplo la conexión de base de datos con `cache_locks`. No usar caché de arreglo en operación. Verificar aislamiento de lectura repetible para los reportes generados en lotes. Probar primero en un ambiente separado.
3. Revisar la [migración](../database/migrations/2026_12_20_000001_create_justificaciones.php). Crea ocho tablas y un índice en `asistencias(updated_at,id)`. Planificar la creación del índice según el volumen y motor real. Aplicar el esquema antes de servir el código nuevo o iniciar sus trabajadores. Las rutas, reportes y observadores consultan las tablas nuevas.
4. Desde la raíz de la versión a instalar, con el usuario de la aplicación, ejecutar en el ambiente autorizado los comandos siguientes.

```sh
php artisan migrate:status
php artisan migrate --path=database/migrations/2026_12_20_000001_create_justificaciones.php --force
php artisan route:list --name=justificaciones
php artisan help horalia:detectar-irregularidades
```

5. Publicar la versión y renovar los procesos persistentes mediante el procedimiento habitual del servidor, incluida la cola existente de reportes. Evitar cambios administrativos durante la primera captura. Activar antes del inicio de las primeras jornadas que deban analizarse. El instante real de activación se fija por el reloj del servidor y se guarda en UTC. No hay parámetro para retrocederlo.

```sh
php artisan horalia:detectar-irregularidades --activar
```

6. Verificar que `lista = 1`, el corte y las versiones iniciales. Repetir con `--activar` permite completar una inicialización interrumpida sin cambiar el corte ni reemplazar versiones ya existentes. Una ejecución ordinaria sin línea base terminada indica que falta activar.
7. Configurar **un solo cron directo cada 30 minutos**. Sustituir las rutas por las del servidor y rotar el archivo de log. No programar además la misma tarea en Scheduler. No se instaló el cron durante el desarrollo.

```cron
*/30 * * * * cd /ruta/horalia && /ruta/php artisan horalia:detectar-irregularidades >> storage/logs/justificaciones-cron.log 2>&1
```

## Datos y procesamiento

| Tabla | Finalidad |
|---|---|
| `justificacion_control` | Fila única con activación UTC, indicador de línea base completa y cursor de marcas en zona de la aplicación. |
| `horario_versiones` | Intervalos UTC con inicio inclusivo y fin exclusivo, persona, empresa, zona, condiciones JSON, origen, actor y próximo inicio. La unicidad de `personal_vigente` permite una sola versión abierta por empleado. |
| `justificacion_jornadas` | Una fila por empleado y fecha de inicio con versión, empresa, cierre UTC, próxima evaluación e intentos. Se conserva para cambios posteriores. |
| `asistencia_irregularidades` | Unicidad en empresa, empleado, fecha y tipo. Asistencia opcional, snapshot original, revisión material, huella, vigencia y estado administrativo separados. |
| `justificaciones` | Resoluciones y revocaciones. `efectiva_id` identifica la irregularidad con decisión efectiva y es único. Las decisiones anteriores quedan con ese campo nulo. |
| `justificacion_comprobantes` | Archivo privado y metadatos por resolución. |
| `justificacion_historial` | Eventos y transiciones con evidencia, actor, motivo y referencias. Actor nulo identifica al sistema. |
| `justificacion_ejecuciones` | Inicio, fin, estado y métricas de cada ejecución que obtuvo el bloqueo. |

El servicio de vigencias captura cambios en grupos de 100 y cierra la versión sustituida dentro de una transacción. La planificación utiliza un cursor por versión y recupera hasta una semana por paso. Materializa la jornada al alcanzar su inicio, incluso sin asistencia. El primer análisis programa la siguiente evaluación para el cierre si todavía no se cumple. Una evaluación terminada deja `evaluar_utc` nulo hasta que un cambio obligue a revisar.

La detección de una marca se difiere después de la confirmación de la transacción y de la respuesta HTTP mediante `defer`. No depende de la cola de reportes. El comando recupera cambios por `updated_at` en páginas de 200, con desempate por ID y solapamiento de 30 minutos. Primero deja trabajo durable y después avanza el cursor. Los cambios de coberturas o festivos marcan las fechas afectadas. Las escrituras externas con SQL que omitan los observadores o no mantengan las marcas de tiempo quedan fuera de las vías soportadas.

Cada barrido lee hasta 300 jornadas vencidas y trabaja en grupos de empresa y día de hasta 100. Las consultas de asistencia son de lectura. Se bloquean las filas de trabajo y eventos, y se utilizan restricciones únicas de base de datos. Los lotes fallidos conservan pendientes con fecha de reintento a partir de 10 minutos, atendidos por la siguiente corrida. El bloqueo de caché expira en 1,800 segundos. Los bucles tienen presupuestos acumulados de 480, 850 y 1,350 segundos para planificación, marcas y evaluación. No son límites duros de una consulta o de la activación inicial.

En Incidencias se conserva la lógica previa para fechas anteriores al corte local. Desde el corte se consumen eventos vigentes y se conservan los conceptos informativos anteriores. General y Departamento agregan clasificaciones por asistencia y mantienen los conteos originales. Los resultados guardados desde la activación se generan dentro de una transacción con corte UTC. Se vuelve a validar el permiso al mostrar motivos. Los reportes listos no se recalculan al revocar. Para ver decisiones nuevas se debe generar un nuevo reporte tras la reconciliación.

## Verificación y monitoreo

Consultas de lectura sin motivos, archivos ni datos personales.

```sql
SELECT activacion_utc, lista, cursor_marcas FROM justificacion_control;
SELECT COUNT(*) AS versiones_abiertas FROM horario_versiones WHERE hasta_utc IS NULL;
SELECT id, inicio_utc, fin_utc, estado, metricas
FROM justificacion_ejecuciones ORDER BY id DESC LIMIT 10;
SELECT MIN(evaluar_utc) AS pendiente_mas_antigua, COUNT(*) AS pendientes
FROM justificacion_jornadas WHERE evaluar_utc IS NOT NULL AND intentos > 0;
SELECT empresa_id, tipo, estado, vigente, COUNT(*) AS total
FROM asistencia_irregularidades GROUP BY empresa_id, tipo, estado, vigente;
```

- Confirmar avance de cursores, tiempos, memoria, conteos por tipo, reactivaciones, invalidaciones y reintentos. Vigilar procesos en estado `procesando` sin fin, atrasos, ejecuciones omitidas por bloqueo, configuraciones insuficientes y diagnósticos de salida aislada. El mensaje de solapamiento se escribe en la salida del comando.
- Si falla una ejecución, corregir el origen del error y volver a ejecutar el comando ordinario. No restablecer el cursor ni borrar jornadas. Si hay una ejecución interrumpida, comprobar que ya no se esté ejecutando y esperar la expiración del bloqueo.
- Verificar en un entorno de prueba el acceso de perfil 2 con control total, rechazo de perfil 1 y usuarios ajenos, listado, detalle, comprobantes, revocación, históricos, nuevas exportaciones y la conservación de reportes anteriores. No crear marcaciones artificiales en producción para probar.

## Reversión no destructiva

Desactivar la entrada de cron impide nuevos barridos. Las marcas diferidas y los observadores siguen funcionando mientras esté publicado el código. Para retirar completamente el módulo, detener el inicio de nuevos trabajos durante el cambio de versión, dejar terminar los activos, volver al código anterior y renovar los procesos persistentes del despliegue. Mantener tablas, índice, corte y objetos privados. La migración protege la reversión de esquema después de activar. No ejecutar un rollback destructivo.

Una pausa solo del cron con el código activo conserva las vigencias. Volver a código anterior interrumpe la captura de cambios. Antes de reactivar tras ese escenario, comparar asignaciones, calendarios y coberturas del intervalo con evidencia verificable. Si existen cambios sin vigencia comprobable, detener la reactivación y definir su tratamiento. No reconstruirlos con el horario actual.

## Evidencia de verificación local

Entorno de pruebas con PHP 8.2.25, PHPUnit 11.5.56 y SQLite en memoria. Los archivos usaron `Storage::fake('wasabi')`. El ensayo de dos procesos utilizó SQLite temporal en disco y bloqueo de caché compartido. No se ejecutaron migraciones contra la base operativa ni se instalaron tareas. No se verificaron producción, MySQL/MariaDB, proveedor remoto, dispositivos físicos ni navegación en navegador. La interfaz se verificó mediante solicitudes HTTP de Laravel, HTML renderizado y lectura del XML interno del Excel descargado.

| Prueba | Resultado observado |
|---|---|
| Nuevas pruebas de Justificaciones | 14 de 14 correctas, 198 aserciones. |
| Selección de regresión, incluidas las nuevas | 128 de 128 correctas, 1,851 aserciones. Incluye web, PIN, API, ubicación, zonas, pausas, coberturas, bajas, importación, permisos y reportes. |
| Suite completa | 202 pruebas, 2,770 aserciones, 193 correctas y 9 fallos. |
| Control sobre copia limpia de `189cab4` | Se ejecutaron 26 pruebas de las seis clases involucradas en el diagnóstico. Los nueve nombres de prueba fallidos coinciden con la corrida final. |
| Dos procesos del comando | Se retuvo el primero 1.2 segundos con el bloqueo tomado. El segundo indicó que ya había una ejecución activa. Tras completar y repetir quedaron una única falta y una única detección en historial. |
| Interrupción y recuperación | Fallo simulado de detección diferida y de lote. La entrada se conservó y la ejecución posterior recuperó el trabajo. |

Los nueve fallos previos se distribuyen en `CompanyFiscalDetailsTest` (1), `DeleteCompanyCascadeTest` (1), `NovedadesControllerTest` (2), `PaymentHistoryAccessTest` (3) y `PaymentInvoiceScreenTest` (2). La sexta clase del control fue `ReportesGeneradosTest`, que pasa en la versión final. No se cambiaron las pruebas anteriores.

### Flujos comprobados

- Límites antes y después de cierre, turno nocturno con cambios posteriores de zona y tolerancia, día de descanso, festivo obligatorio o exento, vacaciones, incapacidad y cancelación.
- Alta después de iniciar una jornada, baja, corte idempotente, consulta anterior al corte y marcaciones aisladas. Coexistencia de eventos sin multiplicar asistencias.
- Listado y detalle, motivos vacíos, resoluciones de ambos signos y revocaciones, rechazo de decisiones sobre eventos invalidados, acceso directo entre empresas y por perfiles 1 y 3.
- Cero, uno, tres y cuatro comprobantes, tipo y tamaño inválidos, carga parcial fallida, reintento y descarga histórica. El almacenamiento local simulado no verifica la política de privacidad del bucket real.
- Resultado anterior y posterior a la decisión, denominaciones, motivo autorizado, revocación, archivos XLSX de los tres reportes, falta justificada sin crear asistencia y comparación íntegra de las filas originales de asistencia y pausa.

### Rendimiento

Para repetir el conjunto nuevo en una copia aislada sin caché de configuración operativa, desde la raíz del proyecto:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' HORALIA_BENCH=1 vendor/bin/phpunit --filter Justificaciones
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' vendor/bin/phpunit
```

La prueba `test_medicion_por_lotes_y_coste_de_entrada` usa una empresa con 1,000 personas con horario, dos fechas, 200 entradas tardías sin salida y 1,800 ausencias. El resultado esperado es 2,000 jornadas y 2,200 eventos. Se alternaron 100 registros con eventos de Eloquent deshabilitados en Asistencia y 100 con el observador activo. Se midió únicamente `RegistroAsistenciaService::register()` con reloj simulado, sin red ni foto. Las funciones diferidas se midieron por separado. Se contó SQL con `DB::listen`, tiempo con `hrtime` y memoria máxima del proceso de pruebas con `memory_get_peak_usage(true)`.

| Fase | Tiempo | Consultas |
|---|---:|---:|
| Activación y línea base | 309.07 ms | 110 |
| 100 detecciones diferidas individuales | 189.70 ms | 1,700 |
| Recuperación de dos jornadas por persona | 591.63 ms | 401 |
| Corrida sin cambios | 1.15 ms | 9 |

La mediana de entrada fue 2.027 ms sin eventos y 2.088 ms con observador. El percentil 95 fue 2.382 ms y 2.329 ms respectivamente. La diferencia de mediana fue 0.061 ms en esta corrida. Pico del proceso de la selección nueva, 64.5 MiB. El ensayo cabe holgadamente en el intervalo local de 30 minutos. No permite extrapolar capacidad, latencia de red o contención del servidor real. Las 17 consultas por detección individual justifican observar el consumo de conexiones en horas pico. El procesamiento periódico agrupa lecturas por lote.

`EXPLAIN QUERY PLAN` sobre esos datos eligió los siguientes índices en SQLite.

| Acceso | Índice observado |
|---|---|
| Próximas versiones | `horario_versiones_proxima_utc_index` |
| Jornadas por evaluar | `justificacion_jornadas_evaluar_utc_id_index` |
| Ventana incremental de marcas | `marcas_actualizadas` |
| Listado por empresa, vigencia y estado | `irregularidad_estado` |
| Listado por empresa, vigencia y fecha | `irregularidad_periodo` |

Antes de dimensionar el servidor se recomienda repetir planes y tiempos con distribución representativa de empresas, zonas, concurrencia y latencia del motor real. No hay una medición de producción ni de dos administradores resolviendo simultáneamente sobre InnoDB.

## Archivos de la entrega

Los enlaces siguientes son relativos al repositorio Laravel. La auditoría previa y el proyecto Titanium no se modificaron.

- [`app/Console/Commands/DetectarIrregularidades.php`](../app/Console/Commands/DetectarIrregularidades.php)
- [`app/Exports/AsistenciaReporteExport.php`](../app/Exports/AsistenciaReporteExport.php)
- [`app/Exports/ReporteDepartamentoExport.php`](../app/Exports/ReporteDepartamentoExport.php)
- [`app/Exports/ReporteIncidenciasExport.php`](../app/Exports/ReporteIncidenciasExport.php)
- [`app/Http/Controllers/CentroController.php`](../app/Http/Controllers/CentroController.php)
- [`app/Http/Controllers/DashboardController.php`](../app/Http/Controllers/DashboardController.php)
- [`app/Http/Controllers/FestivoEmpresaController.php`](../app/Http/Controllers/FestivoEmpresaController.php)
- [`app/Http/Controllers/FestivoOficialController.php`](../app/Http/Controllers/FestivoOficialController.php)
- [`app/Http/Controllers/IncapacidadesController.php`](../app/Http/Controllers/IncapacidadesController.php)
- [`app/Http/Controllers/JustificacionesController.php`](../app/Http/Controllers/JustificacionesController.php)
- [`app/Http/Controllers/PersonalController.php`](../app/Http/Controllers/PersonalController.php)
- [`app/Http/Controllers/ReporteAsistenciaController.php`](../app/Http/Controllers/ReporteAsistenciaController.php)
- [`app/Http/Controllers/ReporteIncidenciasController.php`](../app/Http/Controllers/ReporteIncidenciasController.php)
- [`app/Http/Controllers/VacacionesController.php`](../app/Http/Controllers/VacacionesController.php)
- [`app/Jobs/GenerarReporte.php`](../app/Jobs/GenerarReporte.php)
- [`app/Providers/AppServiceProvider.php`](../app/Providers/AppServiceProvider.php)
- [`app/Services/AltaPersonal.php`](../app/Services/AltaPersonal.php)
- [`app/Services/Justificaciones/Cambios.php`](../app/Services/Justificaciones/Cambios.php)
- [`app/Services/Justificaciones/Clasificacion.php`](../app/Services/Justificaciones/Clasificacion.php)
- [`app/Services/Justificaciones/Detector.php`](../app/Services/Justificaciones/Detector.php)
- [`app/Services/Justificaciones/Resoluciones.php`](../app/Services/Justificaciones/Resoluciones.php)
- [`app/Services/Justificaciones/Vigencias.php`](../app/Services/Justificaciones/Vigencias.php)
- [`app/Services/ReporteAsistenciasSnapshot.php`](../app/Services/ReporteAsistenciasSnapshot.php)
- [`app/Services/ReporteIncidenciasService.php`](../app/Services/ReporteIncidenciasService.php)
- [`database/migrations/2026_12_20_000001_create_justificaciones.php`](../database/migrations/2026_12_20_000001_create_justificaciones.php)
- [`docs/JUSTIFICACIONES_OPERACION.md`](../docs/JUSTIFICACIONES_OPERACION.md)
- [`resources/views/justificaciones/index.blade.php`](../resources/views/justificaciones/index.blade.php)
- [`resources/views/justificaciones/show.blade.php`](../resources/views/justificaciones/show.blade.php)
- [`resources/views/reportes/departamento-detalle.blade.php`](../resources/views/reportes/departamento-detalle.blade.php)
- [`resources/views/reportes/incidencias.blade.php`](../resources/views/reportes/incidencias.blade.php)
- [`resources/views/reportes/partials/asistencia-resumen.blade.php`](../resources/views/reportes/partials/asistencia-resumen.blade.php)
- [`resources/views/reportes/partials/asistencia-table.blade.php`](../resources/views/reportes/partials/asistencia-table.blade.php)
- [`resources/views/reportes/partials/departamento-resumen.blade.php`](../resources/views/reportes/partials/departamento-resumen.blade.php)
- [`resources/views/reportes/partials/incidencias-table.blade.php`](../resources/views/reportes/partials/incidencias-table.blade.php)
- [`routes/web.php`](../routes/web.php)
- [`tests/Feature/JustificacionesTest.php`](../tests/Feature/JustificacionesTest.php)
- [`tests/Unit/JustificacionesClasificacionTest.php`](../tests/Unit/JustificacionesClasificacionTest.php)
