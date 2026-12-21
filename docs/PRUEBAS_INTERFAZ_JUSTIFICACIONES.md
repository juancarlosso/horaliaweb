# Justificaciones · Pruebas de interfaz

## Acceso local

Ingresar con una cuenta de administrador con control total de SOLVENTIA SOFTWARE. Abrir **Justificaciones** en el menú. En la sesión local verificada se identificó la cuenta de usuario 4 con ese permiso.

- Empresa: SOLVENTIA SOFTWARE
- Centro de trabajo: OFICINA CENTRAL
- Departamento: SISTEMAS
- Periodo: 20/12/2026 a 20/12/2026
- Vigencia: Vigentes
- Estado: seleccionar Todos para ver los ocho registros. Pendiente muestra cuatro.
- Empleado: buscar Prueba JUS o seleccionar el nombre correspondiente.

Los empleados sintéticos tienen códigos JUS261220-01 a JUS261220-08. Se dejaron inactivos para evitar la programación de nuevas jornadas. Sus irregularidades permanecen vigentes para la revisión. En el expediente de Alba se puede consultar la resolución revocada.

| Empleado | Tipo | Estado |
|---|---|---|
| Alba | Falta | Pendiente, con resolución revocada |
| Bruno | Retardo | Pendiente |
| Clara | Salida anticipada | Pendiente |
| Diego | Omisión de salida | Pendiente |
| Elena | Falta | Justificada |
| Fabio | Retardo | No justificada |
| Gina | Salida anticipada | Justificada |
| Hugo | Omisión de salida | No justificada |

## Verificación

Se generaron las irregularidades mediante el detector real con un reloj de proceso controlado. El corte de activación permaneció en 20/12/2026 11:59:24 UTC. Las marcas y resoluciones pertenecen a los empleados sintéticos. Las huellas de las asistencias y pausas originales coincidieron antes y después.

Se verificaron los indicadores con todos los estados y con cada estado seleccionado. Los indicadores respetan los filtros de periodo, empresa, centro, departamento, empleado y tipo. El listado aplica además estado y vigencia.

Se revisó la pantalla en Chromium a 320, 390, 768, 1100, 1260, 1280 y 1440 píxeles. Se comprobaron los siete selectores Select2 y el formato visible de fechas. Las pruebas de Justificaciones en MariaDB independiente aprobaron 15 pruebas con 213 aserciones.

## Identificación para limpieza

Los códigos JUS261220-01 a JUS261220-08 identifican los ocho empleados creados en la empresa indicada. Las irregularidades y resoluciones se relacionan por personal_id e irregularidad_id. La limpieza queda pendiente para cuando se autorice. Revisar las referencias y conservar el historial si ya se utilizó para una revisión administrativa.
