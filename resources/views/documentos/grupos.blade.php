@php
    $categorias = [];
    $etiquetas = [];
    foreach ($catalogo as $categoria => $tipos) {
        foreach ($tipos as $clave => $etiqueta) {
            $tipo = is_int($clave) ? $etiqueta : $clave;
            $etiquetas[$tipo] = $etiqueta;
            if ($documentosPorTipo->has($tipo)) {
                $categorias[$categoria][$tipo] = $documentosPorTipo->get($tipo);
            }
        }
    }
    // Conserva documentos de tipos históricos aunque ya no aparezcan en el catálogo.
    foreach ($documentosPorTipo->toBase()->except(array_keys($etiquetas)) as $tipo => $archivos) {
        $categorias['Otros'][$tipo] = $archivos;
    }
@endphp
@include('documentos.listado')
