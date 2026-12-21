@extends('layouts.dashboard', ['pageTitle'=>'Justificaciones', 'activeSection'=>'justificaciones'])
@section('content')
@include('components.administrative-catalog-styles')
@php
    $d = $snapshot['condiciones'];
    $m = $snapshot['asistencia'];
    $zona = $d['zona'] ?? config('app.timezone');
    $formato = static fn ($fecha, $patron = 'd/m/Y H:i') => $fecha ? \Carbon\CarbonImmutable::parse($fecha)->format($patron) : 'Sin registro';
    $hora = static fn ($fecha) => $fecha ? \Carbon\CarbonImmutable::parse($fecha)->format('H:i') : 'Sin registro';
    $estadoClase = ['pendiente'=>'st-pending', 'justificada'=>'st-active', 'no_justificada'=>'st-terminated'];
    $limiteMb = rtrim(rtrim(number_format(config('filesystems.personal_document_max_kb') / 1024, 2, '.', ''), '0'), '.');
@endphp
<style>
    .jus-detail { display:grid; gap:1rem; }
    .jus-detail .card-hd { gap:.8rem; flex-wrap:wrap; }
    .jus-detail-body { padding:1.25rem; }
    .jus-detail-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:1rem 1.5rem; margin:0; }
    .jus-detail-grid dt { color:var(--body-text-muted); font-size:.8rem; font-weight:600; margin-bottom:.25rem; }
    .jus-detail-grid dd { margin:0; color:var(--body-text); font-weight:600; overflow-wrap:anywhere; }
    .jus-decision { border-top:1px solid var(--body-border); padding-top:1.25rem; margin-top:1.25rem; }
    .jus-upload { display:grid; gap:.4rem; }
    .jus-upload input { max-width:100%; }
    .jus-upload .jus-file-input { position:absolute; width:1px; height:1px; opacity:0; }
    .jus-upload .jus-file-input:focus-visible + label { outline:2px solid var(--color-primary); outline-offset:3px; }
    .jus-detail .st-pending { background:#fff1df; color:#b45309; }
    .jus-detail .st-pending::before { background:#f97316; }
    .jus-selection { border:1px solid var(--body-border); border-radius:.65rem; padding:.8rem 1rem; min-width:0; }
    .jus-selection legend { float:none; width:auto; margin:0; font-size:.9rem; }
    .jus-selection-item { display:flex; align-items:flex-start; gap:.6rem; padding:.55rem 0; cursor:pointer; }
    .jus-selection-item input { margin-top:.2rem; accent-color:var(--color-primary); }
    .jus-selection-item small { display:block; color:var(--body-text-muted); }
    .jus-selection-note { margin:.4rem 0 0; color:var(--body-text-muted); font-size:.85rem; }
    .jus-files { margin:0; padding-left:1.2rem; overflow-wrap:anywhere; }
    .jus-history td { vertical-align:top; }
    .jus-history .badge-st { white-space:nowrap; }
    .jus-history td:last-child { white-space:normal; overflow-wrap:anywhere; }
    @media(max-width:950px) { .jus-detail-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
    @media(max-width:540px) {
        .jus-detail-body { padding:1rem; }
        .jus-detail-grid { gap:.85rem; }
        .jus-decision-actions > button { flex:1 1 100%; justify-content:center; }
        .jus-history table, .jus-history tbody { display:block; width:100%; }
        .jus-history thead { position:absolute; clip-path:inset(50%); height:1px; overflow:hidden; }
        .jus-history tr { display:grid; gap:.4rem; padding:1rem; border-top:1px solid var(--body-border); }
        .jus-history td { display:block; border:0; padding:0; white-space:normal; }
    }
</style>
<section class="catalog-page jus-detail">
    <div class="card-hr">
        <div class="card-hd">
            <div>
                <h1 class="card-title-hr">{{ $tipos[$row->tipo] }} <span class="badge-st {{ $estadoClase[$row->estado] }}">{{ $estados[$row->estado] }}</span></h1>
                <p class="card-subtitle-hr">{{ $d['empleado'] }} · {{ $d['empresa'] }} · {{ $d['centro'] }} · {{ $d['departamento']??'Sin departamento' }}</p>
            </div>
            <a class="btn-hr btn-outline-hr" href="{{ route('justificaciones.index') }}">Volver al listado</a>
        </div>
        <div class="jus-detail-body">
            <h2 class="card-title-hr mb-3">Detalle de la jornada</h2>
            <dl class="jus-detail-grid">
                @foreach([
                    'Jornada'=>$formato($row->fecha,'d/m/Y').' · '.($snapshot['turno']['modalidad']??''),
                    'Horario programado'=>$hora($snapshot['inicio']).' – '.$hora($snapshot['fin']),
                    'Zona horaria'=>str_replace('_',' ',str_replace('/',' / ',$zona)),
                    'Identificador técnico'=>$zona,
                    'Entrada'=>$formato($m['llegada']??null),
                    'Salida'=>$formato($m['salida']??null),
                    'Tolerancia de entrada'=>($d['tolerancia']??0).' min',
                    'Diferencia'=>isset($snapshot['minutos'])?$snapshot['minutos'].' min':'No aplica',
                    'Vigencia'=>$row->vigente?'Vigente':'Invalidada · '.$row->causa,
                ] as $label=>$value)
                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
            </dl>
            @if(in_array($row->tipo, ['fuera_entrada','fuera_salida'], true))
                @php
                    $lado = $row->tipo === 'fuera_entrada' ? 'entrada' : 'salida';
                    $ubicacion = $snapshot['ubicacion'][$lado] ?? null;
                    $marcaFecha = $lado === 'entrada' ? 'llegada' : 'salida';
                @endphp
                <h2 class="card-title-hr mt-4 mb-3">Ubicación de la checada</h2>
                <dl class="jus-detail-grid">
                    @foreach([
                        'Tipo de checada'=>ucfirst($lado),
                        'Centro de trabajo'=>($m['centro_trabajo_'.$lado.'_id'] ?? null) === ($d['centro_id'] ?? null) ? $d['centro'] : ($m['centro_trabajo_'.$lado.'_id'] ?? 'Sin registro'),
                        'Fecha y hora'=>$formato($m[$marcaFecha] ?? null),
                        'Distancia registrada'=>isset($m['distancia_'.$lado.'_metros']) ? $m['distancia_'.$lado.'_metros'].' m' : 'Sin registro',
                        'Radio permitido al registrar'=>isset($ubicacion['radio_metros']) ? $ubicacion['radio_metros'].' m' : 'Sin evidencia histórica',
                        'Resultado original'=>$m['rango_'.$lado] ?? 'Sin registro',
                    ] as $label=>$value)
                        <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                </dl>
            @endif
            @if($marcas && ($marcas->llegada!==($m['llegada']??null) || $marcas->salida!==($m['salida']??null)))
                <p class="mt-3"><strong>Marcas actuales</strong> · Entrada {{ $formato($marcas->llegada) }} {{ $marcas->timezone_entrada }} · Salida {{ $formato($marcas->salida) }} {{ $marcas->timezone_salida }}</p>
            @endif
            @if($actual)<p class="mt-3 text-break"><strong>Motivo de la resolución</strong> · {{ $actual->motivo }}</p>@endif
            @if($row->vigente)
                <form method="post" action="{{ route('justificaciones.resolver',$row->id) }}" enctype="multipart/form-data" id="decision" class="jus-decision">
                    @csrf
                    @if($actual)<input type="hidden" name="resolucion_id" value="{{ $actual->id }}">@endif
                    <label class="form-label-hr" for="motivo">Motivo obligatorio de {{ $actual?'revocación':'resolución' }}</label>
                    <textarea class="hr-input w-100" id="motivo" name="motivo" required maxlength="5000" rows="4" placeholder="Describe el motivo de la resolución…" style="height:auto">{{ old('motivo') }}</textarea>
                    @if(!$actual && in_array($row->tipo, ['fuera_entrada','fuera_salida'], true))
                        @php
                            $fechaEvento = static function ($evento) {
                                $datos = json_decode($evento->revision ?? $evento->snapshot, true);
                                $marca = $evento->tipo === 'fuera_entrada' ? 'llegada' : 'salida';
                                return $datos['asistencia'][$marca] ?? null;
                            };
                        @endphp
                        <fieldset class="jus-selection mt-3">
                            <legend class="form-label-hr">Irregularidades a resolver</legend>
                            <label class="jus-selection-item">
                                <input type="checkbox" checked disabled>
                                <span>{{ $tipos[$row->tipo] }} · {{ $formato($fechaEvento($row)) }}
                                    <small>Seleccionada inicialmente</small>
                                </span>
                            </label>
                            @if($companero)
                                <label class="jus-selection-item">
                                    <input type="checkbox" name="companero" id="incluir-companero" value="{{ $companero->id }}" @checked((string)old('companero') === (string)$companero->id)>
                                    <span>Incluir {{ mb_strtolower($tipos[$companero->tipo]) }} · {{ $formato($fechaEvento($companero)) }}</span>
                                </label>
                                <p class="jus-selection-note" id="aviso-conjunto" aria-live="polite" hidden>Se aplicarán el mismo motivo y los mismos comprobantes a ambas irregularidades.</p>
                            @endif
                        </fieldset>
                    @endif
                    @unless($actual)
                        <div class="jus-upload mt-3">
                            <label class="form-label-hr" for="comprobantes">Comprobantes opcionales</label>
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <input class="jus-file-input" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" multiple name="comprobantes[]" id="comprobantes">
                                <label for="comprobantes" class="btn-hr btn-outline-hr">Seleccionar archivos</label>
                                <span id="sin-archivos" class="text-muted">Ningún archivo seleccionado</span>
                            </div>
                            <small class="text-muted">Hasta 3 archivos de {{ $limiteMb }} MB cada uno · PDF, JPG, PNG o WEBP</small>
                            <ul id="archivos-elegidos" class="jus-files" aria-live="polite"></ul>
                        </div>
                    @endunless
                    <div class="jus-decision-actions d-flex flex-wrap gap-2 mt-3">
                        @if($actual)
                            <button type="submit" name="accion" value="revocar" class="btn-hr btn-danger-hr">Revocar resolución</button>
                        @else
                            <button type="submit" name="accion" value="justificada" class="btn-hr btn-primary-hr">Justificar</button>
                            <button type="submit" name="accion" value="no_justificada" class="btn-hr btn-danger-hr">Marcar como no justificada</button>
                        @endif
                    </div>
                </form>
            @endif
        </div>
    </div>
    <div class="card-hr jus-history">
        <div class="card-hd"><h2 class="card-title-hr">Historial</h2></div>
        <div class="table-wrap">
            <table class="bs-table">
                <thead><tr><th>Fecha local</th><th>Responsable</th><th>Acción</th><th>Estado</th><th>Motivo y evidencia</th></tr></thead>
                <tbody>
                @foreach($historial as $log)
                    <tr>
                        <td class="text-nowrap">{{ \Carbon\CarbonImmutable::parse($log->fecha_utc,'UTC')->setTimezone($zona)->format('d/m/Y H:i') }}</td>
                        <td>{{ $log->user_id ? ($log->actor??'Usuario').' #'.$log->user_id : 'Sistema' }}</td>
                        <td>{{ ucfirst($log->accion) }}</td>
                        <td>
                            @if($log->anterior && isset($estadoClase[$log->anterior]))
                                <span class="badge-st {{ $estadoClase[$log->anterior] }}">{{ $estados[$log->anterior] }}</span> →
                            @endif
                            @if(isset($estadoClase[$log->nuevo]))
                                <span class="badge-st {{ $estadoClase[$log->nuevo] }}">{{ $estados[$log->nuevo] }}</span>
                            @else — @endif
                        </td>
                        <td>{{ $log->motivo }}
                            @if($log->accion==='resuelta')
                                @foreach($docs[$log->justificacion_id]??[] as $doc)
                                    <a class="d-block" href="{{ route('justificaciones.archivo',[$row->id,$doc->id]) }}">{{ $doc->nombre_original }}</a>
                                @endforeach
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>
@endsection
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const companion = document.getElementById('incluir-companero');
    const notice = document.getElementById('aviso-conjunto');
    const updateSelection = () => { if (notice) notice.hidden = !companion.checked; };
    companion?.addEventListener('change', updateSelection);
    updateSelection();
    const input = document.getElementById('comprobantes');
    input?.addEventListener('change', () => {
        document.getElementById('sin-archivos').hidden = input.files.length > 0;
        const list = document.getElementById('archivos-elegidos');
        list.replaceChildren(...Array.from(input.files, file => {
            const item = document.createElement('li');
            item.textContent = file.name;
            return item;
        }));
    });
    document.getElementById('decision')?.addEventListener('submit', async function(event) {
        if (this.dataset.confirmed) return;
        event.preventDefault();
        const button = event.submitter;
        if (!button) return;
        const result = await Swal.fire({
            title: '¿' + button.textContent.trim() + '?',
            text: 'La decisión quedará registrada en el historial.',
            showCancelButton: true,
            confirmButtonText: 'Confirmar',
            cancelButtonText: 'Cancelar',
            buttonsStyling: false,
            customClass: { confirmButton: 'btn-hr btn-primary-hr', cancelButton: 'btn-hr btn-outline-hr' }
        });
        if (result.isConfirmed) {
            this.dataset.confirmed = '1';
            this.requestSubmit(button);
        }
    });
});
</script>
@endpush
