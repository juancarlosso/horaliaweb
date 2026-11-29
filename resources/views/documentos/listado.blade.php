@php($institucional = $institucional ?? false)
@forelse($categorias as $categoria => $tipos)
    <section class="mb-3">
        <h2 class="card-title-hr mb-2">{{ $categoria }}</h2>
        <div class="table-wrap">
            <table @class(['bs-table hover', 'documentos-institucionales' => $institucional])>
                <thead><tr><th scope="col">Documento</th><th scope="col">Archivo</th><th scope="col" @class(['text-end' => $institucional])>Acciones</th></tr></thead>
                <tbody>
                    @foreach($tipos as $tipo => $documentos)
                        @foreach($documentos as $documento)
                            <tr>
                                <td>{{ $documento->nombre_personalizado ?: ($etiquetas[$tipo] ?? $tipo) }}</td>
                                <td class="text-break">{{ $documento->nombre_original }}</td>
                                <td>
                                    <div @class(['d-flex flex-wrap align-items-center gap-2', 'justify-content-end' => $institucional])>
                                        @php($parametros = isset($empresaDocumentos) ? [$empresaDocumentos, $documento] : [$documento])
                                        @include('documentos.acciones', [
                                            'nombre' => $documento->nombre_original,
                                            'ver' => route($rutaArchivo, [...$parametros, 'ver']),
                                            'descargar' => route($rutaArchivo, [...$parametros, 'descargar']),
                                        ])
                                        @isset($empresaDocumentos)
                                            <form method="POST" action="{{ route('empresas.documentos.destroy', $parametros) }}" data-eliminar-institucional>
                                                @csrf @method('DELETE')
                                                <button class="btn-hr btn-outline-hr btn-sm-hr text-danger" type="submit" aria-label="Eliminar {{ $documento->nombre_original }}" title="Eliminar">
                                                    <i class="{{ config('constantes.tipo_iconos') }} fa-trash" aria-hidden="true"></i>
                                                </button>
                                            </form>
                                        @endisset
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@empty
    <p class="text-muted mb-0">{{ $mensajeVacio }}</p>
@endforelse
