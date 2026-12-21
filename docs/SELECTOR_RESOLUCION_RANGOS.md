# Selector de resolución de rangos

El detalle muestra **Irregularidades a resolver** para eventos de ubicación pendientes. El evento abierto aparece marcado y deshabilitado. El segundo evento se puede incluir cuando pertenece a la misma asistencia y sigue pendiente. Al incluirlo se informa que se compartirán el motivo y los comprobantes. El servidor mantiene las validaciones y la transacción conjunta.

## Escenarios locales

Empresa **SOLVENTIA SOFTWARE**, centro **OFICINA CENTRAL**, departamento **SISTEMAS**. Periodo **20/12/2026 a 20/12/2026**, vigencia **Vigentes**.

| Empleado | Código | Estado |
|---|---|---|
| Prueba selector rango A | JUSR2601-A | Entrada y salida pendientes |
| Prueba selector rango B | JUSR2601-B | Entrada justificada, salida pendiente |

Seleccionar el empleado en el listado. Para B elegir **Todos** en Estado para ver también la entrada justificada. Abrir la salida para resolverla individualmente. Los dos empleados sintéticos se dejaron inactivos después de generar sus eventos para evitar jornadas futuras. Sus eventos permanecen vigentes.

Los registros se generaron con el servicio de asistencia y el detector sobre esos empleados. La resolución de entrada de B utilizó el servicio de resoluciones. Se utilizó un reloj controlado en el proceso y coordenadas sintéticas. Se verificó la huella de las asistencias y pausas originales y el corte de activación.

## Capturas

- [Selector con ambas seleccionadas](../output/playwright/selector-detalle.png)
- [Escenario A](../output/playwright/selector-a.png)
- [Entrada resuelta de B](../output/playwright/selector-b.png)
- [Salida pendiente de B en móvil](../output/playwright/selector-bs.png)

## Pruebas

En MariaDB independiente, 15 pruebas de Justificaciones aprobaron con 244 aserciones. Se verificaron las resoluciones individuales y conjuntas, revocaciones, permisos, motivos, comprobantes, repetición y el contenido del Excel de Incidencias.
