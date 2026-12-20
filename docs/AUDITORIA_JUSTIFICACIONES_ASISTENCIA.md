# HORALIA — Auditoría técnica del módulo de Justificaciones de Asistencia

**Referencia de Laravel** `49c95d0` · **Etapa** Análisis previo al desarrollo

## 1. Dictamen y alcance

El módulo es técnicamente viable. Horalia ya calcula retardos y salidas anticipadas, interpreta calendarios, registra pausas, conserva información histórica en otros módulos y almacena documentos privados. El trabajo principal consiste en determinar cuándo ha concluido cada jornada, conservar las condiciones que produjeron una irregularidad y registrar las decisiones administrativas sin alterar la evidencia.

> Una entrada sin salida nunca es una falta. Justificar, marcar como no justificada o revocar una irregularidad nunca debe crear, modificar ni eliminar asistencias o pausas.

Se revisaron modelos, migraciones, servicios, controladores, rutas, vistas y pruebas de Laravel, además de los puntos de marcación de Titanium. La revisión fue estática. No se ejecutaron pruebas ni consultas a bases de datos. Tampoco se verificaron trabajadores de cola, almacenamiento remoto, dispositivos o producción. Los esquemas descritos corresponden al código revisado. Las recomendaciones y nombres propuestos no implican desarrollo autorizado.

| Irregularidad | Viabilidad automática | Evidencia y límite |
|---|---|---|
| Falta | Alta con calendario verificable | Jornada obligatoria concluida, sin marcas ni cobertura. |
| Retardo | Alta | `minutos_tarde > 0` al registrar la entrada. |
| Salida anticipada | Alta | `minutos_salida_temprano > 0` al registrar la salida. |
| Omisión de entrada | Limitada | Una salida aislada sería evidencia, pero el flujo ordinario la impide. |
| Omisión de salida | Alta después del cierre | Llegada existente, salida ausente y jornada vencida. |
| Omisión de inicio de pausa | Insuficiente | No hay pausas obligatorias configuradas ni término independiente. |
| Omisión de término de pausa | Condicionada | Pausa abierta al cierre. También bloquea la salida. |

**Exclusión expresa.** No se evaluará exceso de pausa. No se identificó un máximo autorizado de duración.

## 2. Arquitectura de asistencia y fuentes de datos

### 2.1. Canales de captura

| Canal | Implementación |
|---|---|
| Web | [AsistenciaController](../app/Http/Controllers/AsistenciaController.php#L152) delega las acciones `markEntry()` y `markExit()` en `mark()`. [AsistenciaPausaController](../app/Http/Controllers/AsistenciaPausaController.php) gestiona pausas. |
| Checador PIN | [ChecadorController](../app/Http/Controllers/ChecadorController.php) obtiene el movimiento esperado y registra asistencia o pausa. |
| API | [Rutas de la app](../routes/api.php) y [AppAttendanceController](../app/Http/Controllers/Api/AppAttendanceController.php) exponen `verifyPin()`, `mark()`, `verifyPausePin()`, `startPause()` y `finishPause()`. |
| Titanium | En el repositorio móvil, `app/controllers/index.js` contiene el flujo de pausas alrededor de las líneas 1310–1415 y las llamadas a `attendance/verify-pin` y `attendance/mark` en las líneas 1487 y 1536. |

Los canales convergen en [RegistroAsistenciaService](../app/Services/RegistroAsistenciaService.php) y [AsistenciaPausaService](../app/Services/AsistenciaPausaService.php). El análisis puede centralizarse en Laravel.

### 2.2. Modelos y tablas

| Modelos | Tablas | Responsabilidad |
|---|---|---|
| [Asistencia](../app/Models/Asistencia.php), [AsistenciaPausa](../app/Models/AsistenciaPausa.php) | `asistencias`, `asistencia_pausas` | Movimientos de jornada y pausas. |
| [Personal](../app/Models/Personal.php), [Centro](../app/Models/Centro.php), [Empresa](../app/Models/Empresa.php) | `personal`, `centros`, `empresas` | Adscripción, días laborados, zona horaria y parámetros empresariales. |
| [Horario](../app/Models/Horario.php), [HorarioEmpresa](../app/Models/HorarioEmpresa.php) | `horarios`, `horarios_empresas` | Asignación individual y catálogo empresarial. |
| [FestivoOficial](../app/Models/FestivoOficial.php), [FestivoEmpresa](../app/Models/FestivoEmpresa.php) | `festivos_oficiales`, `festivos_empresas` | Calendarios general y empresarial. |
| [Vacacion](../app/Models/Vacacion.php), [VacacionFecha](../app/Models/VacacionFecha.php), [VacacionDetalle](../app/Models/VacacionDetalle.php) | `vacaciones`, `vacaciones_fechas`, `vacaciones_detalles` | Periodos, días contabilizados y desglose histórico. |
| [Incapacidad](../app/Models/Incapacidad.php), [IncapacidadComprobante](../app/Models/IncapacidadComprobante.php) | `incapacidades`, `incapacidad_comprobantes` | Periodos, condiciones históricas y evidencias. |
| [PersonalDocumento](../app/Models/PersonalDocumento.php) | `personal_documentos` | Expediente del empleado. |
| [User](../app/Models/User.php), [UserEmpresa](../app/Models/UserEmpresa.php) | `users`, `users_empresas` | Perfil y control por empresa. |

### 2.3. Unidad de registro

La [migración de asistencias](../database/migrations/2026_09_29_080000_create_asistencias_table.php) establece unicidad en `personal_id + fecha`. Tanto `llegada` como `salida` admiten nulos. La estructura admite una sola asistencia por empleado y fecha de inicio. Varias irregularidades pueden corresponder a esa asistencia. Una falta puede carecer por completo de fila de asistencia.

El registro guarda empresa, persona, fecha, llegada y salida locales, equivalentes UTC, centros y zonas de entrada y salida, modalidad, minutos de retardo y anticipación, fotos, coordenadas, IP, distancias y resultado de ubicación. Véanse la [migración de zonas horarias](../database/migrations/2026_10_18_120100_add_center_timezone_fields_to_asistencias_table.php) y la [incorporación de empresa](../database/migrations/2026_11_21_120000_add_empresa_id_to_asistencias_table.php).

[RegistroAsistenciaService::preview()](../app/Services/RegistroAsistenciaService.php#L26) determina el movimiento esperado. [register()](../app/Services/RegistroAsistenciaService.php#L60) opera en una transacción con bloqueos, valida el ámbito del empleado y consulta la fecha local del centro. Si no hay asistencia de hoy, busca una jornada previa compatible. Una salida solicitada expresamente sin entrada se rechaza. Una jornada completa impide una nueva entrada para esa misma fecha.

## 3. Horarios, vigencias y descansos

[HorarioEmpresaController](../app/Http/Controllers/HorarioEmpresaController.php#L109) administra horarios con nombre, empresa, hora de entrada y hora de salida. [AltaPersonal::crear()](../app/Services/AltaPersonal.php#L22) y [PersonalController::syncWorkSchedules()](../app/Http/Controllers/PersonalController.php#L553) copian las horas del catálogo al horario individual, junto con día, modalidad y trabajo en festivos. La [migración de horarios](../database/migrations/2026_09_29_070000_add_personal_profile_fields_and_work_schedules.php) limita la asignación a un horario por empleado y día de la semana.

`personal.laborados` utiliza días ISO separados por `@`. Por ejemplo, `1@2@3@4@5` representa lunes a viernes. [scheduleForDate(), diasLaborados() y horariosLaborales()](../app/Services/RegistroAsistenciaService.php#L331) comprueban el día y la existencia de un horario individual.

- Día fuera de `laborados` — descanso según el calendario semanal.
- Día incluido con horario — jornada programada, sujeta a festivos y coberturas.
- Día incluido sin horario — configuración incompleta. Se recomienda excluir la falta automática y señalar el problema de datos.

### 3.1. Flexibilidad

Se pueden asignar horas diferentes por día. Aunque la [portada](../resources/views/welcome.blade.php#L111) menciona horarios flexibles, no se identificaron ventanas de entrada, salida móvil calculada desde la llegada, duración contractual mínima diaria, bolsa semanal de horas ni un indicador de flexibilidad individual.

Una política de entrada entre 08:00 y 10:00 con ocho horas de trabajo a partir de la llegada requiere reglas adicionales. La primera versión debería limitarse a horarios concretos verificables.

### 3.2. Riesgo histórico

[PersonalController::update()](../app/Http/Controllers/PersonalController.php#L297) elimina y reconstruye los horarios individuales al actualizar al empleado. No se identificó un historial de vigencias que permita reconstruir el calendario de cualquier fecha pasada.

Por ejemplo, si el 3 de diciembre correspondía trabajar de 09:00 a 18:00 y el día 10 se cambia a 10:00–19:00, una detección realizada el día 15 puede utilizar el horario equivocado para el día 3. También pueden cambiar los descansos, la modalidad y el trabajo en festivos.

**Recomendación.** Conservar las condiciones de cada detección y, hacia adelante, las vigencias de asignación o las jornadas programadas por fecha. Un snapshot tardío no recupera valores ya sustituidos. Debe distinguirse lo comprobado de lo reconstruido con la configuración actual.

### 3.3. Inicio y fin de la relación laboral

[PersonalController::destroy()](../app/Http/Controllers/PersonalController.php#L415) desactiva al empleado y guarda `fecha_baja`. Incidencias admite la fecha local de baja inclusive para faltas. No se identificó una fecha explícita de ingreso utilizada por el detector ni un límite inferior por `created_at`.

Un empleado ingresado el día 15 podría recibir posibles faltas del 1 al 14. La fecha de alta en el sistema tampoco garantiza por sí sola la fecha de contratación. Antes de procesar periodos anteriores, definir la fuente de vigencia laboral y de adscripción a la empresa.

## 4. Tolerancias y minutos registrados

### Entrada

La [migración empresarial](../database/migrations/2026_09_29_030000_add_company_details_to_empresas_table.php) define 10 minutos por defecto en `empresas.minutos_tolerancia_entrada`. [EmpresaController](../app/Http/Controllers/EmpresaController.php#L275) exige un entero mínimo de 1. El valor efectivo depende de la empresa.

[RegistroAsistenciaService::register()](../app/Services/RegistroAsistenciaService.php#L128) agrega la tolerancia a la entrada programada y guarda los minutos enteros excedidos. Para una jornada que comienza a las 09:00 con 10 minutos de tolerancia se obtiene lo siguiente.

| Llegada | 08:55 | 09:00 | 09:08 | 09:10 | 09:10:30 | 09:11 | 09:20 | 09:35 |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Minutos tarde | 0 | 0 | 0 | 0 | 0 | 1 | 10 | 25 |

### Salida

No se identificó tolerancia empresarial de salida. El servicio compara el instante de salida con el fin programado y registra minutos enteros de anticipación en `minutos_salida_temprano`.

| Salida programada a las 18:00 | 18:05 | 18:00 | 17:59 | 17:50 | 17:30 |
|---|---:|---:|---:|---:|---:|
| Minutos anticipados | 0 | 0 | 1 | 10 | 30 |

Se recomienda conservar los resultados originales mayores que cero al detectar retardos y salidas anticipadas. Una nueva tolerancia de salida afectaría también al registro y los reportes. El margen de cierre de omisiones sería un parámetro distinto.

## 5. Jornadas nocturnas y zonas horarias

[scheduleEndsNextDay() y scheduledExit()](../app/Services/RegistroAsistenciaService.php#L360) añaden un día cuando la hora de salida es menor o igual a la de entrada.

| Entrada | Salida | Interpretación |
|---|---|---|
| 09:00 | 18:00 | Mismo día |
| 16:00 | 23:00 | Mismo día |
| 22:00 | 06:00 | Día siguiente |
| 20:00 | 00:00 | Día siguiente |
| 08:00 | 08:00 | Día siguiente, 24 horas nominales |

La fecha de jornada sigue siendo la del inicio. [pendingOvernightShift()](../app/Services/RegistroAsistenciaService.php#L281) busca la asistencia anterior abierta más reciente y verifica su horario nocturno. No presenta un límite explícito de antigüedad. Una jornada olvidada podría seguir considerándose pendiente en días posteriores. [pendingCrossTimezoneShift()](../app/Services/RegistroAsistenciaService.php#L303) busca una única candidata abierta de otro centro dentro del día local actual expresado en UTC.

### Caso crítico de cierre

Para un turno de lunes 22:00 a martes 06:00, el martes a las 00:30 el lunes ya es un día anterior, pero la jornada continúa. [ReporteIncidenciasService::generateForEmployees()](../app/Services/ReporteIncidenciasService.php#L51) corta en ayer según la zona actual del centro. Ese corte puede mostrar una salida pendiente o una posible falta antes del fin efectivo.

| Momento | Interpretación recomendada |
|---|---|
| Lunes 21:00 | Jornada futura |
| Lunes 23:00 | Jornada en curso |
| Martes 00:30 o 05:59 | Jornada en curso |
| Martes 06:00 | Fin programado |
| Después del margen de cierre acordado | Evaluar falta u omisión |

[HorasExtrasService::detectar() e instante()](../app/Services/HorasExtrasService.php#L44) priorizan instantes UTC y toman la zona de entrada para construir el horario programado. El registro de anticipación usa la zona disponible al marcar la salida. Un cambio de centro puede producir diferencias. [HoraliaTimezones](../app/Support/HoraliaTimezones.php) ofrece resolución común de zonas.

**Criterio propuesto.** Fijar la fecha laboral y la zona aplicable al inicio, construir inicio y fin completos, convertirlos a UTC y comparar con un instante de evaluación único. Conservar zonas y valores originales. Ante horario ausente o conflicto de zonas sin evidencia suficiente, derivar a revisión. Diferenciar una jornada vencida de una marcación posterior que resuelve una omisión.

## 6. Festivos, vacaciones e incapacidades

### 6.1. Festivos

[FestivoOficialController](../app/Http/Controllers/FestivoOficialController.php) administra el calendario general y [FestivoEmpresaController](../app/Http/Controllers/FestivoEmpresaController.php) el particular de cada empresa. [holidayCommemorations() y assertHolidayWorkEnabled()](../app/Services/RegistroAsistenciaService.php#L235) combinan los calendarios y restringen la entrada según `horarios.trabaja_festivos`.

| Jornada programada | Festivo | Trabaja festivos | Obligación antes de coberturas |
|---|---|---|---|
| Sí | No | Indistinto | Sí |
| Sí | Sí | Sí | Sí |
| Sí | Sí | No | No |
| No | Indistinto | Indistinto | No |

Conservar tipo, identificador y conmemoración de cada festivo, el valor de `trabaja_festivos` y la obligación resultante. Para turnos que atraviesan un festivo se propone usar la fecha de inicio, sujeto a confirmación.

### 6.2. Vacaciones

[VacacionesService::calculate() y register()](../app/Services/VacacionesService.php#L18) evalúan horario, días laborados y festivos. Se guarda el periodo, el detalle de cada fecha y una fila en `vacaciones_fechas` solo para días contabilizados. [VacacionesController::cancel()](../app/Http/Controllers/VacacionesController.php#L87) conserva el registro, responsable y fecha de cancelación.

Excluir la falta únicamente cuando exista fecha contabilizada de una vacación en estado `registrado`. Consultar solo los extremos del periodo incluiría días que no fueron contabilizados.

### 6.3. Incapacidades

[IncapacidadesService::snapshot()](../app/Services/IncapacidadesService.php#L19) conserva versión, fecha, día ISO, días configurados, horario, modalidad, horas, trabajo en festivos, festivos, motivo y condición laborable. El reporte considera las fechas marcadas `laborable` de incapacidades en estado `vigente`.

[IncapacidadesController::store() y cancel()](../app/Http/Controllers/IncapacidadesController.php#L47) advierten de coincidencias con vacaciones y conservan historial y comprobantes al cancelar. Una coincidencia no elimina automáticamente ninguno de los periodos.

| Situación | Tratamiento propuesto |
|---|---|
| Vacaciones o incapacidad aplicables sin asistencia | Excluir falta. |
| Coincidencia de ambas coberturas | Excluir falta y conservar ambas referencias. |
| Asistencia durante vacaciones o incapacidad | Mantener incidencia informativa y decidir si se evalúan desviaciones horarias. |
| Cancelación de una cobertura | Reevaluar las obligaciones y cualquier otra cobertura. |
| Cobertura registrada después de detectar una falta | Retirar la aplicabilidad de la falta y conservar el historial. |

Se recomienda excluir las desviaciones respecto de un horario cuya obligación esté cubierta, sujeto a autorización funcional. El código actual de Incidencias puede producir retardo junto con una cobertura trabajada.

## 7. Home Office

Las modalidades `PRESENCIAL` y `HOME_OFFICE` se registran en horario y asistencia. [RegistroAsistenciaService::locationForMark()](../app/Services/RegistroAsistenciaService.php#L177) exime a Home Office de la restricción de distancia y devuelve el resultado «En rango». No se identificó exención general de horario o marcaciones.

Se recomienda aplicar las mismas reglas temporales en ambas modalidades y conservar la modalidad de la jornada. La ubicación no determina por sí misma una ausencia.

## 8. Pausas y tiempo productivo

La [migración de pausas](../database/migrations/2026_10_20_120000_create_asistencia_pausas_table.php) exige `asistencia_id`, tipo, inicio local e inicio UTC. El fin local y UTC admite nulos. [AsistenciaPausaService::currentAttendance(), start() y finish()](../app/Services/AsistenciaPausaService.php#L17) exigen una jornada con llegada y sin salida, impiden dos pausas abiertas mediante el flujo normal y requieren una pausa en curso para terminarla. Se rechaza un fin anterior al inicio.

[RegistroAsistenciaService::assertNoOpenPause()](../app/Services/RegistroAsistenciaService.php#L228) bloquea la salida mientras haya una pausa abierta.

### Inicio omitido

La ausencia de pausas no permite distinguir entre quien no tomó una pausa y quien olvidó registrarla. No existe un término independiente ni un calendario de pausas obligatorias. Posibles ampliaciones sujetas a autorización son configurar pausas exigibles o permitir una anotación administrativa sin crear movimientos. No inferir la omisión automáticamente.

### Término omitido

Una entrada a las 09:00 y una comida iniciada a las 14:00 sin fin pueden dejar también sin salida una jornada que terminaba a las 18:00. Pasado el cierre, mostrar ambas omisiones relacionadas y evitar que la consecuencia del bloqueo se penalice dos veces automáticamente.

[Asistencia::tiempoPausasMinutos() y tiempoProductivoMinutos()](../app/Models/Asistencia.php#L48) priorizan horas UTC para duración cuando existen. Una pausa abierta deja indeterminado el total de pausas. Si falta la salida, el tiempo productivo es indeterminado. Con ambas marcas, `incluir_pausas_tiempo_trabajado` determina si se computa todo el intervalo o se descuentan las pausas. Justificar jamás debe inventar minutos faltantes.

## 9. Incidencias actuales y matriz de detección

[ReporteIncidenciasService](../app/Services/ReporteIncidenciasService.php) ofrece `generate()` para consulta directa, `porBloques()` para grupos de 150 empleados y `generateForEmployees()` para resolver calendarios y movimientos. Se calculan incidencias durante la generación de reportes. No se identificó una entidad operativa de irregularidad con decisiones administrativas independientes.

| Identificador actual | Etiqueta |
|---|---|
| `retardos` | Retardo |
| `posibles_faltas` | Falta |
| `salidas_pendientes` | Salida pendiente |
| `vacaciones` | Vacaciones |
| `vacaciones_trabajadas` | Vacaciones trabajadas |
| `festivos_trabajados` | Festivo trabajado |
| `incapacidades` | Incapacidad |
| `incapacidades_trabajadas` | Incapacidad trabajada |

La posible falta actual exige obligación laboral, fecha no posterior a la baja, ausencia de registro con llegada y ausencia de coberturas. El retardo exige registro, obligación y minutos positivos. La salida pendiente exige llegada sin salida. [ReporteIncidenciasTest](../tests/Feature/ReporteIncidenciasTest.php#L30) incluye un caso en el que coexisten retardo y salida pendiente sin generar falta.

La consulta filtra con `whereNotNull('llegada')`. Una fila con salida aislada desaparece de ese conjunto y podría originar una falsa falta. El nuevo detector debe obtener las filas completas antes de clasificar. Tampoco se deben reutilizar sin cambios el corte en ayer, la falta de límite por ingreso ni el uso de horarios actuales para periodos pasados.

### Matriz propuesta

El cierre incluye el margen que se acuerde. Los retardos pueden coexistir con otras irregularidades cuando existe entrada. La salida anticipada se evalúa en cuanto existe una salida válida.

| Entrada | Salida | Pausa abierta | Jornada vencida | Resultado |
|---|---|---|---|---|
| No | No | No | No | Sin falta definitiva. |
| No | No | No | Sí | Falta solo con obligación verificable, sin cobertura ni fila inconsistente. |
| Sí | No | No | No | Jornada en curso. |
| Sí | No | No | Sí | Omisión de salida. |
| Sí | No | Sí | No | Pausa en curso. |
| Sí | No | Sí | Sí | Omisión de término de pausa y salida relacionada. |
| Sí | Sí | No | Indistinto | Evaluar retardo y salida anticipada. |
| No | Sí | No | Indistinto | Revisar omisión de entrada o inconsistencia. Nunca falta automática. |
| Sí | Sí | Sí | Indistinto | Inconsistencia, dado que el flujo ordinario bloquea la salida. |
| No | No | No | Sí, con cobertura o descanso | Sin falta. |

Una marcación única a las 18:01 en un horario de 09:00 a 18:00 podría ser una llegada muy tardía o un intento de registrar salida tras olvidar la entrada. El checador puede interpretarla como primera entrada. La hora por sí sola no permite reclasificar el movimiento.

## 10. Generación, almacenamiento y actualización de reportes

### 10.1. Flujo y archivos

Las vistas de [General](../resources/views/reportes/asistencia.blade.php#L16), [Por Departamento](../resources/views/reportes/departamento.blade.php#L15) e [Incidencias](../resources/views/reportes/incidencias.blade.php#L21) solicitan reportes mediante `reportes.generados.store`. Las [rutas web](../routes/web.php#L214) también conservan métodos de consulta y exportación directa.

1. [ReportesGeneradosController::store()](../app/Http/Controllers/ReportesGeneradosController.php#L25) valida filtros y empresa, guarda un encabezado pendiente y despacha el trabajo. [ReportDateRange](../app/Rules/ReportDateRange.php) limita el periodo a 90 días inclusive y a ayer según la zona de la aplicación. Incidencias además aplica el corte de ayer por centro.
2. [GenerarReporte::handle()](../app/Jobs/GenerarReporte.php) usa la conexión y cola `reportes`, con [controlador de base de datos](../config/queue.php#L47). Marca el estado `procesando`, limpia resultados parciales y genera filas.
3. [ReporteAsistenciasSnapshot::generar()](../app/Services/ReporteAsistenciasSnapshot.php#L27) produce General y Departamento. `GenerarReporte::generarIncidencias()` guarda las incidencias en lotes de 250 filas con datos JSON, etiqueta y texto de búsqueda.
4. El reporte queda `listo` con resumen o `fallido` con limpieza de resultados parciales. [show() y download()](../app/Http/Controllers/ReportesGeneradosController.php#L57) consultan el resultado y preparan la descarga.
5. [ReporteHorasTrabajadasController](../app/Http/Controllers/ReporteHorasTrabajadasController.php) utiliza [GenerarReporteHorasTrabajadas](../app/Jobs/GenerarReporteHorasTrabajadas.php) y [ReporteHorasTrabajadasService::filas()](../app/Services/ReporteHorasTrabajadasService.php#L12) para agrupar semanas y contar jornadas indeterminadas.

| Modelo | Tabla | Contenido |
|---|---|---|
| [ReporteGenerado](../app/Models/ReporteGenerado.php) y [ReporteHorasTrabajadas](../app/Models/ReporteHorasTrabajadas.php) | `reportes_horas_trabajadas` | Encabezado compartido, UUID, tipo, usuario, empresa, fechas, filtros, estado y resumen. |
| [ReporteGeneradoFila](../app/Models/ReporteGeneradoFila.php) | `reportes_generados_filas` | General, Departamento e Incidencias. |
| [ReporteHorasTrabajadasFila](../app/Models/ReporteHorasTrabajadasFila.php) | `reportes_horas_trabajadas_filas` | Acumulados semanales. |

La [migración de tipos de reporte](../database/migrations/2026_11_26_130000_add_types_to_generated_reports.php) explica el encabezado compartido. [ManagesGeneratedReports](../app/Http/Controllers/Concerns/ManagesGeneratedReports.php) restringe el historial por usuario y empresas permitidas y comprueba propietario y empresa al consultar.

### 10.2. Conservación de reportes terminados

Los trabajos omiten reportes que ya están listos. No se identificó recálculo automático de resultados terminados al cambiar los datos de origen. Se recomienda conservar ese comportamiento y congelar el estado administrativo en cada nueva generación, indicando su instante de corte.

Ejemplo con un retardo de 20 minutos del 5 de diciembre, reporte emitido el 10 y justificación el 12.

| Elemento | Resultado recomendado |
|---|---|
| Asistencia original | Conserva los 20 minutos. |
| Reporte del día 10 y su descarga posterior | Conservan los datos del día 10. |
| Módulo de Justificaciones a partir del día 12 | Muestra el retardo justificado. |
| Reporte nuevo después del día 12 | Incluye el estado vigente en su corte. |

Las filas antiguas sin datos de Justificaciones deben seguir siendo legibles. No atribuirles retrospectivamente un estado pendiente.

### 10.3. Impacto por reporte

| Reporte | Funcionamiento y cambios recomendados |
|---|---|
| General | [ReporteAsistenciaController::index()](../app/Http/Controllers/ReporteAsistenciaController.php#L22) parte de asistencias. Incorporar estados por movimiento y omisiones. Incluir faltas sin asistencia requiere otra fuente de filas. Nunca insertar marcaciones artificiales. |
| Por Departamento | [byDepartment() y departmentDetail()](../app/Http/Controllers/ReporteAsistenciaController.php#L137) y [snapshot de indicadores](../app/Services/ReporteAsistenciasSnapshot.php#L96) manejan totales, retardos, anticipación, fuera de rango y sin salida. Agregar desglose por estado sin multiplicar una asistencia por cada irregularidad. |
| Incidencias | [ReporteIncidenciasController::index() y export()](../app/Http/Controllers/ReporteIncidenciasController.php) calculan también consultas directas. Integrar tipo, minutos, estado, fecha de resolución, revocación y filtros. Conservar incidencias informativas. Evitar duplicar eventos calculados y persistidos. |
| Horas trabajadas | Conservar días indeterminados y minutos calculables. Una omisión justificada no equivale a ocho horas ni completa automáticamente el horario. |
| Horas Extras | [HorasExtrasService::detectar()](../app/Services/HorasExtrasService.php#L44) exige entrada y salida válidas. Una justificación no vuelve elegible una jornada incompleta. |

Revisar también [AsistenciaReporteExport](../app/Exports/AsistenciaReporteExport.php), [ReporteDepartamentoExport](../app/Exports/ReporteDepartamentoExport.php), [ReporteIncidenciasExport](../app/Exports/ReporteIncidenciasExport.php) y [ReporteHorasTrabajadasExport](../app/Exports/ReporteHorasTrabajadasExport.php). Alinear consulta directa, resultado guardado, búsqueda, resumen y Excel. El permiso de lectura de un reporte no debe otorgar acceso al motivo o a los comprobantes.

## 11. Permisos del administrador de empresa

[AltaPersonal::crear()](../app/Services/AltaPersonal.php#L42) y [PersonalController::update()](../app/Http/Controllers/PersonalController.php#L295) relacionan el perfil administrador con `users_empresas.control_total`. [IncapacidadesController::companyIds()](../app/Http/Controllers/IncapacidadesController.php#L15) admite consulta general para el perfil 1 y restringe la gestión. [ManagesCompanyCatalogs::companiesFor()](../app/Http/Controllers/Concerns/ManagesCompanyCatalogs.php#L12) devuelve todas las empresas al perfil 1, incluso antes de aplicar el filtro de control total.

**Propuesta de exclusividad estricta.** Exigir perfil 2 y `control_total = true` para la empresa concreta en listado, detalle, historial, justificación, resolución negativa, revocación, visualización y descarga. Excluir perfil 1, empleados y administradores de otras empresas, salvo excepción posterior expresamente autorizada.

Adaptar el menú de [DashboardController::navigation()](../app/Http/Controllers/DashboardController.php#L50) y validar en servidor cada acción. Comprobar que empleado, irregularidad, decisión y documento pertenecen al mismo ámbito, incluso al acceder por URL directa. Sin solicitudes de empleados, aprobadores ni flujos de aprobación.

## 12. Documentos comprobatorios

[IncapacidadesController::store()](../app/Http/Controllers/IncapacidadesController.php#L47) admite de cero a tres archivos PDF, JPG, JPEG, PNG o WEBP. El tamaño usa `filesystems.personal_document_max_kb` con respaldo de 10,240 KB por archivo. El límite efectivo del servidor no se verificó.

[DocumentosPrivadosService::reglasArchivo(), guardar() y responder()](../app/Services/DocumentosPrivadosService.php#L19) validan nombre y MIME, cargan a Wasabi, comprueban existencia y entregan contenido desde el servidor con caché privada deshabilitada. [PersonalDocumentosService::guardar()](../app/Services/PersonalDocumentosService.php#L23) registra ruta, nombre, MIME, tamaño y responsable. [IncapacidadesService::register()](../app/Services/IncapacidadesService.php#L43) vincula comprobantes al expediente y contempla limpieza compensatoria si falla el registro múltiple.

[PerfilPersonalService::expediente()](../app/Services/PerfilPersonalService.php) filtra por `visible_para_empleado`. [PersonalDocumentoController::visibilidad() y destroy()](../app/Http/Controllers/PersonalDocumentoController.php#L67) permiten cambiar visibilidad y eliminar documentos con efectos en vínculos existentes.

Se recomienda reutilizar el almacenamiento privado con una relación propia de Justificaciones. Conservar de cero a tres comprobantes por resolución, sin publicación automática en el expediente del empleado ni eliminación independiente desde este. Mantener evidencias al revocar y prever limpieza de cargas parciales. Definir por separado cualquier integración futura con el expediente.

## 13. Arquitectura preliminar de Justificaciones

Separar la evidencia original, el resultado de la detección y la decisión administrativa permite múltiples irregularidades por jornada, faltas sin asistencia y nuevas resoluciones después de una revocación.

```text
Calendario + vigencia laboral + festivos + vacaciones + incapacidades
                            │
Asistencias y pausas ──────► Evaluación de jornada
(solo lectura)              │
                            ▼
                 Irregularidad + snapshot
                            │
                            ▼
                     Justificaciones
                     /      │       \
                Motivo  Evidencias  Historial
                            │
                            ▼
                Nuevos reportes con corte
```

Todos los componentes y tablas de esta sección son propuestas.

| Componente sugerido | Función |
|---|---|
| `JornadaLaboralService` | Resolver horario, vigencia, zona, calendarios, obligación, cobertura y cierre. |
| `DeteccionIrregularidadesService` | Evaluar evidencia, prevenir duplicados y revisar vigencia. |
| `DetectarIrregularidades` | Ejecutar la revisión periódica por empresa y bloques de empleados. |
| `JustificacionesController` | Listado, detalle y operaciones administrativas autorizadas. |
| `JustificacionesService` | Resolver, revocar, validar transiciones y registrar historial. |
| `JustificacionComprobantesService` | Controlar documentos privados y su relación con cada resolución. |

### 13.1. Almacenamiento propuesto

| Modelo y tabla | Datos principales |
|---|---|
| `IrregularidadAsistencia` · `asistencia_irregularidades` | `id`, `empresa_id`, `personal_id`, `asistencia_id` y `asistencia_pausa_id` opcionales, `fecha_jornada`, `tipo`, `minutos`, `estado`, `snapshot`, `version_regla`, `detectada_en`, `vigente`, `invalidada_en`, `motivo_invalidacion`. |
| `Justificacion` · `justificaciones` | `id`, `irregularidad_id`, `empresa_id`, `resultado`, `motivo`, `resuelta_por_user_id`, `resuelta_en`, `revocada_por_user_id`, `revocada_en`, `motivo_revocacion`. |
| `JustificacionComprobante` · `justificacion_comprobantes` | `justificacion_id`, `ruta_privada`, `nombre_original`, `mime`, `tamano`, `cargado_por_user_id`, `created_at`. |
| `JustificacionHistorial` · `justificacion_historial` | `irregularidad_id`, `justificacion_id` opcional, `accion`, `estado_anterior`, `estado_nuevo`, `user_id` opcional para procesos automáticos, `motivo`, `datos`, `created_at`. |

**Integridad.** Definir identidad única por empresa, empleado, jornada, tipo y evento de origen. Distinguir pausas individuales. Resolver explícitamente los nulos en la clave para que una falta sin asistencia no se duplique. Garantizar una sola resolución vigente por irregularidad y actualizar estado, decisión e historial en una transacción con control de concurrencia.

La vigencia de una irregularidad es independiente de su estado. Una incapacidad registrada con posterioridad puede retirar la aplicabilidad de una falta sin constituir una decisión del administrador. Conservar el evento original y el motivo de retiro, sin añadir un cuarto estado administrativo.

### 13.2. Snapshot histórico

Tomar como referencia Incapacidades y Horas Extras. Congelar la evidencia al detectar y preservar la versión original en reevaluaciones.

- **Identidad.** Empresa, empleado, código, departamento, centro, fecha laboral y zona.
- **Calendario.** Día ISO, días configurados, horario, inicio y fin con fecha completa, jornada nocturna, modalidad, festivos, obligación y vigencia laboral conocida.
- **Movimientos.** Identificadores, llegada y salida locales y UTC, zonas de ambas marcas, minutos originales, pausa relacionada y situación de las marcaciones.
- **Parámetros.** Tolerancia conocida, margen aplicado, coberturas de vacaciones e incapacidad y referencias de origen. Si se incorpora una tolerancia de salida, conservarla también.
- **Resultado.** Tipo, criterio, instante de evaluación, versión de regla y procedencia de los datos. Identificar los valores históricos desconocidos.

Ejemplo ilustrativo del 15/12/2026: jornada presencial a las 09:00, tolerancia conocida de 10 minutos, entrada a las 09:25, sin festivo ni cobertura. Se conservan 15 minutos de retardo, inicialmente pendiente. Cambiar después la tolerancia a 30 minutos no reemplaza esa evidencia.

### 13.3. Estados y revocación

| Estado | Significado |
|---|---|
| Pendiente | Detectada sin decisión vigente. |
| Justificada | El administrador documentó la justificación con motivo obligatorio y hasta tres comprobantes opcionales. |
| No justificada | El administrador determinó que no se justifica. |

Se propone que revocar una justificación devuelva el evento a pendiente. Conservar la resolución, motivo, usuario, fecha y evidencias anteriores. Exigir motivo de revocación y de resolución negativa es una recomendación pendiente de aprobación. Definir si se permite reabrir una resolución negativa.

| Ejemplo de fecha y hora | Acción | Responsable |
|---|---|---|
| 15/12/2026 09:25 | Detecta retardo de 15 minutos. | Sistema |
| 15/12/2026 13:10 | Justifica por cita médica y adjunta comprobante. | Administrador A |
| 17/12/2026 10:40 | Revoca por documento incorrecto. El estado vuelve a pendiente. | Administrador B |
| 18/12/2026 12:15 | Resuelve como no justificada. | Administrador A |

La llegada de las 09:25 y sus 15 minutos originales permanecen intactos.

## 14. Detección automática y reevaluación

| Estrategia | Ventaja | Riesgo |
|---|---|---|
| Al abrir el módulo | Menor complejidad inicial. | Depende de consultas humanas y puede reconstruir condiciones ya modificadas. |
| Solo proceso periódico | Detecta jornadas sin movimientos. | Retrasa eventos observables al marcar. |
| Combinada, recomendada | Conserva evidencia inmediata y revisa ausencias. | Exige coordinación, control de concurrencia y prevención de duplicados. |

1. **Después de confirmar la marcación.** Evaluar retardo al entrar y anticipación al salir. Al recibir una salida o término de pausa reales, revisar las omisiones anteriores. Una falla del detector no debe impedir una checada.
2. **Proceso periódico.** Recorrer jornadas programadas por empresa, zona y bloques de empleados. Evaluar únicamente faltas, omisiones e inconsistencias que ya puedan determinarse. No limitarse a filas de asistencia, pues se perderían las faltas.
3. **Cambios posteriores.** Revisar periodos afectados por registro o cancelación de vacaciones e incapacidades, marcaciones tardías y cambios de calendario con vigencia comprobable. Conservar la evidencia histórica y documentar el motivo de cada cambio de aplicabilidad.
4. **Reintentos.** Repetir el proceso con los mismos datos no debe duplicar eventos, regresar una decisión a pendiente, sustituir el snapshot ni borrar motivos o documentos.

La frecuencia y el margen de cierre permanecen por definir. Se puede reutilizar el procesamiento por bloques de Incidencias sin heredar su corte por día calendario.

## 15. Casos especiales y falsos positivos

| Caso | Control recomendado |
|---|---|
| Turno nocturno en curso | Comparar contra la fecha y hora reales de terminación más el margen acordado. |
| Entrada sin salida | Excluir siempre la falta. Evaluar omisión al vencer la jornada. |
| Marcación única muy tardía | Conservar el tipo registrado. No deducir que fue salida. |
| Fila sin marcas o salida aislada | Identificar inconsistencia antes de clasificar una ausencia. |
| Fecha anterior al ingreso o baja a mitad de turno | Exigir vigencia laboral verificable y definir la obligación del último día. |
| Cambio de horario o descanso | Conservar condiciones históricas y vigencias. |
| Cambio de centro o zona | Comparar instantes UTC con las zonas originales. |
| Cambio de empresa | Respetar empresa histórica y evitar mezclar asignaciones. |
| Festivo, vacaciones o incapacidad retroactivos | Reevaluar la aplicabilidad y preservar motivos y decisiones. |
| Pausa abierta que bloquea salida | Relacionar las omisiones para evitar doble penalización automática. |
| Día laborado sin horario | Señalar configuración incompleta. |
| Horas iguales de inicio y fin | Confirmar que se pretende un turno de 24 horas nominales. |
| Empresa o centro inactivos | Definir periodos operativos antes de generar faltas históricas. |

## 16. Interfaz administrativa propuesta

Ubicar **Justificaciones** en Operación, junto a Vacaciones, Incapacidades y Horas Extras. Filtrar por empresa, centro, departamento, empleado, periodo, tipo y estado. Mostrar total de irregularidades vigentes y desglose de pendientes, justificadas y no justificadas.

| Fecha | Empleado de ejemplo | Irregularidad | Detalle | Estado | Acción |
|---|---|---|---|---|---|
| 15/12 | Juan Pérez | Retardo | 15 min | Pendiente | Resolver |
| 15/12 | Ana López | Falta | Sin asistencia | Justificada | Ver |
| 15/12 | Luis Martín | Salida anticipada | 30 min | No justificada | Ver |
| 14/12 | María Díaz | Omisión de salida | Entrada 09:03 | Pendiente | Resolver |
| 14/12 | Pedro Ruiz | Pausa sin terminar | Inicio 14:00 | Pendiente | Resolver |

El detalle mostraría jornada, modalidad, horario, marcaciones originales, tolerancias, festivos, coberturas, regla de detección, irregularidades relacionadas e historial. Permitir justificar, marcar como no justificada, consultar comprobantes y revocar según estado. El formulario de justificación exigiría motivo, admitiría hasta tres documentos opcionales y solicitaría confirmación. No incluir campos editables de horario, entrada, salida o duración.

## 17. Pruebas y criterios de aceptación

Pruebas existentes identificadas durante la auditoría, sin ejecución en esta etapa.

| Archivo | Área que permite revisar |
|---|---|
| [ReporteIncidenciasTest](../tests/Feature/ReporteIncidenciasTest.php) | Retardo, falta, salida pendiente y calendario. |
| [AsistenciaPausasTest](../tests/Feature/AsistenciaPausasTest.php) | Secuencias, pausas abiertas y validaciones. |
| [AttendanceCenterTimezoneTest](../tests/Feature/AttendanceCenterTimezoneTest.php) | Cruces de fecha, centro y zona. |
| [HolidayWorkScheduleTest](../tests/Feature/HolidayWorkScheduleTest.php) | Trabajo en festivos. |
| [VacacionesModuleTest](../tests/Feature/VacacionesModuleTest.php) | Vacaciones y calendario. |
| [IncapacidadesModuleTest](../tests/Feature/IncapacidadesModuleTest.php) | Coberturas, snapshots y archivos. |
| [HorasExtrasModuleTest](../tests/Feature/HorasExtrasModuleTest.php) | Jornadas y condiciones históricas. |
| [ReportesGeneradosTest](../tests/Feature/ReportesGeneradosTest.php) | Cola, permisos y resultados históricos. |
| [ReporteHorasTrabajadasTest](../tests/Feature/ReporteHorasTrabajadasTest.php) | Duraciones e indeterminaciones. |
| [EmployeeTerminationAndSubscriptionTest](../tests/Feature/EmployeeTerminationAndSubscriptionTest.php) | Baja de empleados. |
| [PerfilDocumentosTest](../tests/Feature/PerfilDocumentosTest.php) | Acceso a documentos del expediente. |

Para el desarrollo futuro se recomienda verificar lo siguiente.

- Comparar todos los campos y el número de filas de asistencia y pausas antes y después de detectar, justificar, revocar y reevaluar.
- Probar cada fila de la matriz, los límites de tolerancia, la medianoche, el margen de cierre y cambios de zona.
- Repetir detecciones y resoluciones concurrentes sin duplicar irregularidades ni decisiones vigentes.
- Verificar que una nueva cobertura retire la aplicabilidad sin destruir el historial.
- Denegar acceso directo y cruzado entre empresas, incluidos comprobantes.
- Probar cero, uno, tres y cuatro documentos, MIME inválido, fallo parcial y conservación tras revocación.
- Comparar reportes antes y después de una decisión, sus Excel, conteos por departamento y tiempos indeterminados.
- Medir tiempos y memoria en periodos largos y empresas con muchos empleados.

## 18. Decisiones funcionales pendientes

| N.º | Decisión | Recomendación preliminar |
|---:|---|---|
| 1 | Momento definitivo de falta | Tras la terminación programada más el margen de cierre. |
| 2 | Margen de omisiones y frecuencia del proceso | Definirlos por separado de la tolerancia de entrada. |
| 3 | Tolerancia de salida | Conservar inicialmente el cálculo actual. |
| 4 | Flexibilidad real de entrada y salida | Mantener los horarios asignados por día hasta definir ventanas y duración exigible. |
| 5 | Inicio del módulo y carga histórica | Fijar una fecha de arranque y evitar reconstrucciones sin evidencia. |
| 6 | Fuente de ingreso laboral y tratamiento de bajas | Usar vigencia laboral verificable. Confirmar obligación del día de baja. |
| 7 | Posible entrada omitida sin evidencia | No inferirla de la hora de una marcación aislada. |
| 8 | Anotaciones administrativas manuales | Requerir autorización de alcance, sin generar marcas ficticias. |
| 9 | Pausas obligatorias | Mantenerlas opcionales mientras no exista una regla empresarial. |
| 10 | Pausa abierta y salida omitida | Mostrar ambas relacionadas dentro de la jornada. |
| 11 | Motivo al marcar como no justificada | Exigirlo para conservar el criterio administrativo. |
| 12 | Motivo de revocación | Exigirlo. |
| 13 | Estado tras revocar | Regresar a pendiente. |
| 14 | Reapertura de resolución negativa | Permitirla solo si se autoriza, con motivo e historial. |
| 15 | Coberturas retroactivas y trabajo durante cobertura | Reevaluar vigencia y definir si se excluyen desviaciones horarias. |
| 16 | Comprobantes y expediente | Reservarlos a la gestión administrativa. |
| 17 | Consulta de perfil 1 | Excluirla salvo autorización explícita. |
| 18 | Reportes ya emitidos | Conservarlos sin cambios. |
| 19 | Horas trabajadas | Mantener el cálculo original y los tiempos indeterminados. |
| 20 | Unidad de justificación | Resolver cada irregularidad individualmente con contexto de jornada. |

Las decisiones de mayor impacto en la precisión son el cierre, el margen, la vigencia de los horarios y del empleo, la fecha de arranque, la evidencia insuficiente y las omisiones relacionadas.

## 19. Orden recomendado de implementación futura

1. **Calendario laboral.** Unificar obligación, vigencias, festivos, zonas, turnos nocturnos, cierre e información histórica.
2. **Detección.** Cubrir faltas, retardos, salidas anticipadas, omisiones de salida y pausas sin terminar. Separar inconsistencias y evitar duplicados.
3. **Gestión administrativa.** Implementar listado, filtros, detalle, estados, motivos, evidencias, revocaciones y trazabilidad.
4. **Reportes.** Integrar consultas, resultados almacenados, indicadores y Excel sin alterar documentos históricos.
5. **Validación integral.** Verificar casos límite, permisos, concurrencia, rendimiento e inmutabilidad de movimientos.

## 20. Conclusión

La base más aprovechable combina la interpretación de obligaciones de Incidencias, la captura y los minutos de Registro de Asistencia, los snapshots y comprobantes de Incapacidades y el uso de instantes UTC de Horas Extras.

La primera versión puede cubrir cinco categorías con evidencia verificable una vez definidas las reglas de cierre y vigencia. Las omisiones de entrada e inicio de pausa requieren evidencia adicional para automatizarse con confianza. La justificación documenta una decisión administrativa y mantiene intactas las marcaciones, duraciones, fotos, ubicaciones y pausas originales.

**El desarrollo queda pendiente de autorización expresa.**
