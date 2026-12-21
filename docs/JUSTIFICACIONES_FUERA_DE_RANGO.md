# Justificaciones de fuera de rango

## Evidencia y detección

El detector utiliza el resultado guardado en rango_entrada o rango_salida, la marca correspondiente y una distancia registrada no negativa. Excluye HOME_OFFICE y registros inconsistentes. No calcula distancias ni consulta la configuración actual para clasificar marcas anteriores.

La tabla justificacion_ubicaciones conserva el radio de la empresa al guardar una marca nueva o modificada mediante Eloquent. Las marcas anteriores y las escrituras directas por SQL pueden carecer de ese dato. En ese caso el detalle indica que no existe evidencia histórica. Se conserva el resultado original y no se inventa un radio. Las checadas rechazadas por la restricción de ubicación carecen de asistencia persistida y no generan eventos.

La captura del radio utiliza la configuración disponible al guardar el modelo. Una modificación manual posterior de la marca mediante Eloquent captura el radio de esa nueva operación. Los cambios por SQL requieren revisar la evidencia de forma independiente.

## Corte independiente

La migración crea la tabla de corte vacía. Tras inicializar la línea base de horarios, ejecutar explícitamente `php artisan horalia:activar-corte-rangos`. El instante UTC es inclusivo para cada lado de la checada. Sin corte no se crean eventos de ubicación. Las marcas sin instante UTC verificable quedan excluidas. El comando retirado `horalia:revisar-rangos-justificaciones` devuelve error y no programa revisiones. Los eventos anteriores existentes se conservan.

Consultar la [auditoría final](AUDITORIA_FINAL_JUSTIFICACIONES.md) para el despliegue y la reversión.

## Resolución

En el detalle de un evento pendiente aparece la opción de resolver ambos cuando entrada y salida pertenecen a la misma asistencia, empresa, persona y fecha. El servidor bloquea ambos registros y verifica permisos, vigencia, estado y evidencia. Cada resolución conserva su historial. Los comprobantes conjuntos comparten el archivo privado y mantienen referencias por expediente. La revocación se realiza individualmente.

Los reportes nuevos de incidencias incluyen los tipos y el motivo para usuarios autorizados. Los resultados guardados de reportes anteriores se conservan.

## Validación

Se ejecutaron 15 pruebas de Justificaciones con 233 aserciones en MariaDB local independiente. Se cubrieron entrada, salida, ambas, resolución conjunta y revocación individual, motivo, comprobante, acceso entre empresas, Home Office, ubicación dentro de rango, repetición y exportación. Se revisó la vista en Chromium a 1440 y 390 píxeles con datos sintéticos.

Las capturas están en output/playwright/rangos-escritorio.png y rangos-movil.png. La migración y la revisión histórica quedan pendientes de aplicación en cualquier otro entorno autorizado.
