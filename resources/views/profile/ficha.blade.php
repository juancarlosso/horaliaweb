@php
    $mostrarDocumentos = $personal->empresa !== null;
    $datosPersonales = [
        'Nombre completo' => $personal->nombre,
        'Número de empleado' => $personal->codigo,
        'Correo' => $personal->email,
        'Teléfono' => $personal->telefono,
        'Sexo' => ['masculino' => 'Masculino', 'femenino' => 'Femenino', 'otro' => 'Otro'][$personal->sexo] ?? null,
    ];
    $datosLaborales = [
        'Empresa' => $personal->empresa?->nombre,
        'Departamento' => $departamento?->nombre,
        'Puesto' => $puesto?->nombre,
        'Centro de trabajo' => $centro?->nombre,
    ];
    if ($mostrarEdicionCuenta && $user->name === $personal->nombre) {
        unset($datosPersonales['Nombre completo']);
    }
    $perfilAcceso = collect(config('constantes.perfilesPersonal'))->firstWhere('id', (int) $user->profile);
    $datosLaborales['Perfil de acceso'] = $perfilAcceso['nombre'] ?? null;
    $datosLaborales['Estado'] = $personal->activo ? 'Activo' : 'Inactivo';
    if ($personal->fecha_baja) {
        $datosLaborales['Fecha de baja'] = $personal->fecha_baja->format('d/m/Y');
    }
@endphp
<section aria-label="Mi Perfil">
    @if($mostrarDocumentos)
        <div class="tab-bar mb-1rem flex-wrap" role="tablist" aria-label="Mi Perfil">
            @foreach(['generales' => 'Generales', 'institucionales' => 'Doctos. institucionales', 'personales' => 'Doctos. personales'] as $clave => $titulo)
                <button class="tab-btn {{ $loop->first ? 'active' : '' }}" type="button" id="mi-perfil-tab-{{ $clave }}"
                    role="tab" aria-selected="{{ $loop->first ? 'true' : 'false' }}" aria-controls="mi-perfil-{{ $clave }}" data-perfil-tab="{{ $clave }}">{{ $titulo }}</button>
            @endforeach
        </div>
    @endif

    <div id="mi-perfil-generales" @if($mostrarDocumentos) role="tabpanel" aria-labelledby="mi-perfil-tab-generales" data-perfil-panel="generales" @endif>
        @if($mostrarEdicionCuenta)
            @include('profile.cuenta')
        @endif
        <div class="row g-3 mb-3">
            @foreach(['Datos personales' => $datosPersonales, 'Información laboral' => $datosLaborales] as $titulo => $campos)
                <div class="col-lg-6">
                    <section class="card-hr h-100">
                        <div class="card-hd"><h2 class="card-title-hr">{{ $titulo }}</h2></div>
                        <div class="card-bd">
                            @if(!$mostrarEdicionCuenta && $loop->first)
                                <img class="profile-document-avatar mb-3" src="{{ $avatarUrl }}" alt="" width="64" height="64" onerror="this.remove()">
                            @endif
                            <dl class="row g-2 mb-0">
                                @foreach($campos as $etiqueta => $valor)
                                    <div class="col-sm-6">
                                        <dt class="text-muted">{{ $etiqueta }}</dt>
                                        <dd class="text-break">{{ filled($valor) ? $valor : 'Sin registrar' }}</dd>
                                    </div>
                                @endforeach
                                @if($titulo === 'Información laboral')
                                    @include('profile.pin-checador', ['pinConfigurado' => filled($personal->pin)])
                                @endif
                            </dl>
                            @if($titulo === 'Información laboral')
                                @if($puesto?->descripcion_pdf_ruta)
                                    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                                        <span>Descripción del puesto</span>
                                        @include('documentos.acciones', [
                                            'nombre' => $puesto->descripcion_pdf_nombre,
                                            'ver' => route('profile.documentos.puesto', [$puesto, 'ver']),
                                            'descargar' => route('profile.documentos.puesto', [$puesto, 'descargar']),
                                        ])
                                    </div>
                                @else
                                    <p class="text-muted mb-0">Tu puesto aún no tiene una descripción en PDF.</p>
                                @endif
                            @endif
                        </div>
                    </section>
                </div>
            @endforeach
        </div>
        <section class="card-hr">
            <div class="card-hd">
                <div><h2 class="card-title-hr">Horario de trabajo</h2><p class="card-subtitle-hr">Zona horaria del centro de trabajo · {{ $zonaHoraria }}</p></div>
            </div>
            <div class="table-wrap">
                <table class="bs-table">
                    <thead><tr><th scope="col">Día</th><th scope="col">Horario</th><th scope="col">Modalidad</th><th scope="col">Trabaja en festivos</th></tr></thead>
                    <tbody>
                        @foreach([1 => 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'] as $dia => $nombreDia)
                            @php($horario = $horarios->get($dia))
                            <tr>
                                <th scope="row">{{ $nombreDia }}</th>
                                <td>
                                    @if($horario?->entrada && $horario?->salida)
                                        @if($personal->empresa_id && $horario->horarioEmpresa?->empresa_id === $personal->empresa_id)
                                            {{ $horario->horarioEmpresa->nombre_horario }} ·
                                        @endif
                                        {{ substr($horario->entrada, 0, 5) }}–{{ substr($horario->salida, 0, 5) }}
                                        @if($diasConSalidaSiguiente->has($dia)) (día siguiente) @endif
                                    @else
                                        {{ in_array((string) $dia, $diasLaborados, true) ? 'Sin horario configurado' : 'Descanso' }}
                                    @endif
                                </td>
                                <td>{{ $horario ? ($horario->modalidad === 'HOME_OFFICE' ? 'Home Office' : 'Presencial') : '—' }}</td>
                                <td>{{ $horario ? ($horario->trabaja_festivos ? 'Sí' : 'No') : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    @if($mostrarDocumentos)
        <div id="mi-perfil-institucionales" role="tabpanel" aria-labelledby="mi-perfil-tab-institucionales" data-perfil-panel="institucionales" hidden>
            <div class="card-hr"><div class="card-bd">
                @include('documentos.grupos', [
                    'institucional' => true,
                    'catalogo' => config('documentos_institucionales'),
                    'documentosPorTipo' => $institucionales,
                    'rutaArchivo' => 'profile.documentos.institucional',
                    'mensajeVacio' => 'Tu empresa aún no ha publicado documentos institucionales.',
                ])
            </div></div>
        </div>

        <div id="mi-perfil-personales" role="tabpanel" aria-labelledby="mi-perfil-tab-personales" data-perfil-panel="personales" hidden>
            <div class="card-hr"><div class="card-bd">
                @include('documentos.grupos', [
                    'catalogo' => config('constantes.tipos_documento_personal'),
                    'documentosPorTipo' => $expediente,
                    'rutaArchivo' => 'profile.documentos.personal',
                    'mensajeVacio' => 'Aún no tienes documentos personales disponibles para consulta.',
                ])
            </div></div>
        </div>
    @endif
</section>
<script>
    (() => {
        const tabs = [...document.querySelectorAll('[data-perfil-tab]')];
        const panels = [...document.querySelectorAll('[data-perfil-panel]')];

        tabs.forEach(tab => tab.addEventListener('click', () => {
            tabs.forEach(item => {
                item.classList.toggle('active', item === tab);
                item.setAttribute('aria-selected', String(item === tab));
            });
            panels.forEach(panel => panel.hidden = panel.dataset.perfilPanel !== tab.dataset.perfilTab);
        }));
    })();
</script>
