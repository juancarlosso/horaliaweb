# Horalia | Documentos, Mi Perfil y restricción de asistencia por ubicación

## Funcionalidades

- **Documentos institucionales.** La ficha de empresa incorpora una pestaña para cargar, visualizar, descargar y eliminar PDFs. Para sustituir uno, elimina el anterior y carga el nuevo. Usa el catálogo fijo de seis categorías y admite varios archivos del mismo tipo, incluido OTRO. Cada archivo se identifica con su nombre original.
- **Descripción del puesto.** El CRUD permite adjuntar un PDF opcional, reemplazarlo o eliminarlo. Cada empleado consulta el PDF de su puesto actual. Para trasladar un puesto con PDF a otra empresa, el administrador debe retirar ese PDF o adjuntar uno nuevo para la empresa de destino.
- **Mi Perfil.** Es la primera opción de Cuenta. Para usuarios con ficha de personal vinculada a una empresa, Generales reúne los datos personales y laborales, el horario y el PDF del puesto. Las otras dos pestañas son Doctos. institucionales y Doctos. personales. El expediente exige autorización explícita por archivo, inicialmente desactivada. La edición de cuenta sigue disponible para los perfiles autorizados. La dirección anterior de Mis Datos abre Mi Perfil.
- **Restricción por ubicación.** La opción de empresa se muestra como un Select2 de SÍ/NO con la descripción a la derecha en escritorio. El valor inicial es NO. La checada individual en la web solicita cámara y ubicación con ambos valores de la opción. Cuando la empresa selecciona SÍ, la ubicación válida y dentro de rango es obligatoria en presencial. El servidor aplica la distancia y tolerancia vigentes del centro de trabajo, acepta el límite inclusive y rechaza antes de cargar la foto o escribir la asistencia. Home Office conserva su excepción, incluida la salida de una jornada abierta cuya modalidad histórica difiere del horario actual. La app es un quiosco y comparte la excepción del reloj web autorizado.

## Archivos principales

| Área | Archivos |
| --- | --- |
| Empresa y catálogo | `app/Http/Controllers/EmpresaController.php`, `EmpresaDocumentoController.php`, `app/Models/EmpresaDocumento.php`, `config/documentos_institucionales.php` y `resources/views/empresas/` |
| Puestos | `app/Http/Controllers/PuestoController.php`, `app/Models/Puesto.php` y `resources/views/puestos/form.blade.php` |
| Mi Perfil y expediente | `app/Http/Controllers/ProfileController.php`, `PerfilDocumentosController.php`, `app/Services/PerfilPersonalService.php`, `PersonalDocumentoController.php`, `app/Models/PersonalDocumento.php`, `resources/views/profile/`, `resources/views/documentos/` y `resources/views/personal/form.blade.php` |
| Almacenamiento | `app/Services/DocumentosPrivadosService.php`, `PersonalDocumentosService.php`, `app/Helper/Wasabi.php` y `app/Jobs/EliminarDocumentoPrivado.php` |
| Asistencia | `app/Services/RegistroAsistenciaService.php`, `AttendanceLocationService.php`, `app/Http/Controllers/AsistenciaController.php` y `resources/views/asistencia/index.blade.php` |
| Pruebas | `tests/Feature/PerfilDocumentosTest.php`, `RestriccionUbicacionAsistenciaTest.php`, `AppAttendanceTest.php` y `AttendanceOptionalEvidenceTest.php` |

## Migraciones y liberación

1. `2026_11_29_120000_add_documentos_institucionales_y_mis_datos.php` crea `empresa_documentos`, agrega la ruta y nombre opcionales del PDF a `puestos` y añade `visible_para_empleado` con valor inicial falso a `personal_documentos`.
2. `2026_11_29_120100_add_restringir_checadas_fuera_rango_to_empresas.php` agrega la opción con valor inicial falso para empresas existentes y nuevas.
3. En una liberación autorizada, ejecutar `php artisan migrate --force` con la versión que incluye ambas migraciones y el proceso habitual de publicación. El disco privado `wasabi`, el límite `PERSONAL_DOCUMENT_MAX_KB` y el procesamiento normal de trabajos siguen siendo los puntos de configuración. La retirada de archivos se intenta al confirmar la operación y, si Wasabi falla, se vuelve a intentar mediante el procesamiento existente.
4. Tras aplicar las migraciones en un entorno de validación con MySQL y Wasabi, probar carga, consulta, descarga y retiro con archivos de prueba, además del reemplazo del PDF de puesto. Comprobar también ambos valores de la opción con una cuenta de empleado en una jornada presencial.
5. Si hubiera que revertir después de publicar archivos, conservar primero una copia de sus referencias y una copia de seguridad de los datos. Las migraciones inversas eliminan la tabla y columnas nuevas, incluidas las referencias a PDFs y las preferencias capturadas.

Las migraciones se ejecutaron en SQLite de prueba. No hubo despliegue ni migraciones en producción.

## Decisiones técnicas

- Las cargas reutilizan Wasabi, un directorio UUID por carga y el límite del expediente personal. Los dos tipos de PDF validan el MIME deducido del contenido en el servidor. Al reemplazar un PDF de puesto se confirma el archivo nuevo antes de actualizar la referencia. Un fallo de base de datos retira la carga fallida y conserva los documentos existentes. El expediente personal mantiene su baja lógica y su política de conservación existentes.
- Los accesos desde Mi Perfil, junto con los PDFs institucionales y de puesto en administración, se sirven mediante Horalia con autorización por solicitud y `Cache-Control: private, no-store`. La ruta de un documento personal devuelve 404 después de revocar su visibilidad. Una copia ya descargada permanece fuera del control de Horalia.
- Los permisos de administración reutilizan el perfil global y el alcance de empresa con `control_total`. Las rutas personales obtienen la ficha desde la cuenta autenticada. El PDF de puesto exige la asignación vigente y pertenencia a la misma empresa. La pantalla muestra los campos personales apropiados que existen en el modelo.
- La asistencia reutiliza la distancia y el centro que selecciona el registro vigente. El rechazo deja abierta una salida pendiente y registra motivo, fecha, acción e identificadores internos. La precisión que informa el navegador se comprueba como valor numérico finito y no negativo cuando está disponible. El repositorio carece de un criterio de precisión máxima, así que se conserva la tolerancia geográfica vigente. El valor informado por un dispositivo tampoco garantiza autenticidad del GPS.
- La cámara y la ubicación se solicitan independientemente de la restricción. La opción de la empresa y la modalidad indican si se puede continuar sin ubicación. El registro aplica la regla definitiva en el servidor. Los flujos de quiosco conservan la obtención de evidencias que ya tenían.

## Rutas y compatibilidad

| Flujo | Rutas |
| --- | --- |
| Pestaña de empresa | `GET /home/empresas/{empresa}/edit?tab=documentos` |
| Documentos institucionales de administración | `POST /home/empresas/{empresa}/documentos`, `DELETE /home/empresas/{empresa}/documentos/{documento}`, y `GET /home/empresas/{empresa}/documentos/{documento}/{accion}` |
| Puestos | El alta y la edición existentes reciben PDF opcional o retiro. Gestión de consulta en `GET /home/puestos/{puesto}/descripcion/{accion}` |
| Visibilidad del expediente | El alta existente incluye el switch `visible_para_empleado`. En los archivos guardados, mover el switch actualiza la visibilidad de inmediato mediante `PATCH /home/personal/{personal}/documentos/{documento}/visibilidad` |
| Mi Perfil | `GET /mi-perfil` y las rutas de lectura bajo `/mi-perfil/documentos` para institucionales, personales y puesto. Las acciones válidas son `ver` y `descargar`. La edición conserva `PUT /mi-perfil` y la dirección anterior `/mis-datos` redirige a Mi Perfil. Los enlaces privados anteriores conservan las verificaciones de acceso |
| Checada individual web | `POST /home/asistencias/entrada` y `POST /home/asistencias/salida`. Aceptan opcionalmente la precisión del navegador junto con las coordenadas |
| Relojes autorizados | `POST /checador/marcar` y `POST /api/app/attendance/mark` conservan el contrato de respuesta. La excepción se aplica después de autenticar y validar el comprobante de PIN en el servidor |

Se revisó el cliente Titanium. Sus llamadas corresponden al quiosco y reutilizan el contrato de respuesta actual. No se necesitó modificar el código de la app.

## Verificación

| Comprobación | Resultado |
| --- | --- |
| Funcionalidad y regresión seleccionada | 93 pruebas correctas y 1,070 aserciones. Incluye acceso privado y cruzado, recuperación ante errores de carga, datos legados, puesto vigente, horarios, ubicación, jornada nocturna, pausas, incapacidad, horas extras, reportes y relojes autorizados |
| Suite completa con el cambio | 165 pruebas correctas y 9 fallidas |
| Suite completa en una copia de `HEAD` previa al cambio | 155 pruebas correctas y las mismas 9 fallidas en fiscalidad, eliminación de empresas, novedades, historial de pagos y facturación |
| Render y comportamiento del navegador | Playwright con Chromium en escritorio de 1370 × 900 y móvil de 390 × 844, con base temporal SQLite en localhost. Se revisaron la identidad de las páginas, los paneles, el PDF asociado en puesto y los controles de visibilidad. La web solicita ubicación con la restricción activada o desactivada y el servidor rechaza una checada presencial fuera del radio cuando la restricción está activa. Sin errores de ejecución JavaScript o de consola en el recorrido |
| Plantillas y repositorio | Compilación de Blade, sintaxis PHP y `git diff --check` |

La sesión de Chromium usó Playwright porque el plugin Browser no estaba disponible. Las solicitudes externas se aislaron en la prueba y la carga visual de los iconos del kit externo quedó fuera de esa comprobación. Tras quitar la opción de reemplazo institucional, pasaron las 5 pruebas de documentos (116 aserciones) y se comprobó en Chromium el selector de carga y el aviso de confirmación al eliminar. La integración en Mi Perfil se verificó en Chromium en escritorio y móvil y con 31 pruebas de documentos, vacaciones, autenticación y acceso de cuentas (314 aserciones).

## Límites del alcance verificado

- El repositorio guarda horas fijas por día, modalidad y trabajo en días festivos. Un horario de ejemplo denominado «Flexible» tiene horas fijas en el catálogo. La pantalla muestra los valores que realmente usa la asistencia. No se encontró un esquema autónomo de horas flexibles, pausas programadas u obligatorias, fecha de nacimiento o fecha de ingreso en la ficha existente.
- No se encontró un endpoint activo para correcciones administrativas de entrada o salida. La regla se integró en la checada individual y es ajena al trabajo de los reportes.
- Quedan pendientes las pruebas contra MySQL y Wasabi reales y en dispositivos físicos. La cobertura automatizada usa SQLite y almacenamiento simulado.
