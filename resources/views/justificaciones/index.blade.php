@extends('layouts.dashboard', ['pageTitle'=>'Justificaciones', 'activeSection'=>'justificaciones'])
@section('content')
@include('components.administrative-catalog-styles')
<style>
    .jus-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:.85rem; }
    .jus-options { grid-template-columns:minmax(165px,1.4fr) minmax(138px,1fr) minmax(118px,1fr) repeat(2,145px) auto; align-items:end; }
    .jus-grid > div { min-width:0; }
    .jus-grid label { display:block; margin-bottom:.35rem; font-size:.8rem; font-weight:600; }
    .jus-grid .hr-input { width:100%; height:39px; }
    .jus-date { position:relative; }
    .jus-date input { padding-inline:.55rem; }
    .jus-date span:not([hidden]) { position:absolute; inset:1px auto 1px 1px; padding-left:.55rem; display:flex; align-items:center; pointer-events:none; background:var(--card-bg); font-size:.845rem; border-radius:.55rem; width:calc(100% - 2.1rem); }
    .jus-date:focus-within span:not([hidden]) { display:none; }
    .jus-metric { display:flex; align-items:center; gap:.65rem; padding:.8rem 1rem; }
    .jus-metric svg { padding:.5rem; display:grid; place-items:center; width:2.25rem; height:2.25rem; flex:none; border-radius:.65rem; color:var(--accent); background:color-mix(in srgb,var(--accent) 11%,transparent); }
    .jus-metric strong { font-size:1.25rem; line-height:1.2; display:block; }
    .jus-metric small, .jus-secondary { color:var(--body-text-muted); font-size:.78rem; }
    .jus-results .bs-table { min-width:0; }
    .jus-results .bs-table th { white-space:normal; line-height:1.35; }
    .jus-results .bs-table :is(th,td) { padding-inline:.7rem; }
    .jus-results .bs-table td:nth-child(2) { min-width:145px; }
    .jus-results .badge-st { white-space:nowrap; }
    .jus-results .st-pending { background:#fff1df; color:#b54708; }
    .jus-results .st-pending::before { background:#f97316; }
    @media(min-width:1260px) and (max-width:1350px) {
        .jus-options { gap:.55rem; grid-template-columns:minmax(155px,1.35fr) minmax(138px,1fr) minmax(118px,1fr) repeat(2,134px) auto; }
        .jus-actions .btn-hr { padding-inline:.7rem; }
    }
    @media(max-width:1259px) {
        .jus-options { grid-template-columns:repeat(3,minmax(0,1fr)) repeat(2,145px); }
        .jus-actions { grid-column:1/-1; justify-content:end; }
    }
    @media(max-width:1080px) {
        .jus-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
        .jus-options > div:first-child { grid-column:1/-1; }
    }
    @media(max-width:800px) {
        .jus-results .bs-table, .jus-results tbody { display:block; width:100%; }
        .jus-results thead { position:absolute; clip-path:inset(50%); height:1px; overflow:hidden; }
        .jus-results tr { display:grid; grid-template-columns:1fr auto; padding:1rem; gap:.4rem .6rem; align-items:center; border-top:1px solid var(--body-border); }
        .jus-results .bs-table tr td { display:block; padding:0; border:0; white-space:normal; }
        .jus-results td:nth-child(2) { grid-area:1/1/2/3; font-weight:600; }
        .jus-results td:first-child { grid-area:2/1; }
        .jus-results td:nth-child(3) { grid-area:2/2; text-align:right; }
        .jus-results td:nth-child(4), .jus-results td:nth-child(5) { grid-column:1/-1; }
        .jus-results td:nth-child(4) { font-weight:600; }
    }
    @media(max-width:540px) {
        .jus-grid { gap:.65rem; }
        .jus-people { grid-template-columns:1fr; }
        .jus-metric { padding:.6rem; gap:.45rem; }
        .jus-metric svg { padding:.5rem; width:1.75rem; height:1.75rem; }
        .jus-actions > * { flex:1; justify-content:center; }
    }
</style>
<section class="catalog-page">
    <form method="get" action="{{ route('justificaciones.index') }}" class="card-hr p-3 mb-3" id="jus-filters">
        <div class="jus-grid jus-people">
            <div>
                <label for="empresa_id">Empresa</label>
                <select class="hr-input select2" name="empresa_id" id="empresa_id">
                    @if($empresas->count() > 1)<option value="">Todas las empresas</option>@endif
                    @foreach($empresas as $empresa)
                        <option value="{{ $empresa->id }}" @selected(($f['empresa_id'] ?? null) == $empresa->id)>{{ $empresa->nombre }}</option>
                    @endforeach
                </select>
            </div>
            @foreach(['centro_id'=>'Centro de trabajo', 'departamento_id'=>'Departamento', 'personal_id'=>'Empleado'] as $campo=>$label)
                <div>
                    <label for="{{ $campo }}">{{ $label }}</label>
                    <select class="hr-input select2" name="{{ $campo }}" id="{{ $campo }}" data-empresa-filter>
                        <option value="">Todos</option>
                        @foreach($catalogos[$campo] as $item)
                            <option value="{{ $item->id }}" data-empresa="{{ $item->empresa_id }}" @selected(($f[$campo] ?? null) == $item->id)>{{ $item->nombre }}{{ empty($item->codigo) ? '' : ' · '.$item->codigo }}</option>
                        @endforeach
                    </select>
                </div>
            @endforeach
        </div>
        <div class="jus-grid jus-options mt-3">
            @foreach(['tipo'=>['Tipo de irregularidad',$tipos], 'estado'=>['Estado',$estados], 'historico'=>['Vigencia',[0=>'Vigentes',1=>'Invalidadas']]] as $campo=>[$label,$opciones])
                <div>
                    <label for="{{ $campo }}">{{ $label }}</label>
                    <select class="hr-input select2" name="{{ $campo }}" id="{{ $campo }}">
                        @if($campo!=='historico')<option value="">Todos</option>@endif
                        @foreach($opciones as $valor=>$texto)
                            <option value="{{ $valor }}" @selected((string)($f[$campo] ?? '') === (string)$valor)>{{ $texto }}</option>
                        @endforeach
                    </select>
                </div>
            @endforeach
            @foreach(['desde'=>'Fecha inicial', 'hasta'=>'Fecha final'] as $campo=>$label)
                <div>
                    <label for="{{ $campo }}">{{ $label }}</label>
                    <div class="jus-date">
                        <input class="hr-input" type="date" lang="es-MX" name="{{ $campo }}" id="{{ $campo }}" value="{{ $f[$campo] }}" required>
                        <span aria-hidden="true" hidden></span>
                    </div>
                </div>
            @endforeach
            <div class="jus-actions d-flex gap-2">
                <button type="submit" class="btn-hr btn-primary-hr">Filtrar</button>
                <a class="btn-hr btn-outline-hr" href="{{ route('justificaciones.index') }}">Limpiar</a>
            </div>
        </div>
    </form>
    <div class="jus-grid mb-3">
        @foreach([
            ['Total vigentes',$totales->sum(),'M8 6h13M8 12h13M8 18h13M3 6h.5M3 12h.5M3 18h.5','#2563eb'],
            ['Pendientes',$totales['pendiente']??0,'M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18M12 7v5l3 2','#ea700a'],
            ['Justificadas',$totales['justificada']??0,'M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18M8 12l3 3 5-6','#059669'],
            ['No justificadas',$totales['no_justificada']??0,'M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18M9 9l6 6m0-6-6 6','#dc2626'],
        ] as [$label,$valor,$icono,$color])
            <div class="card-hr jus-metric" style="--accent:{{ $color }}">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $icono }}"/></svg>
                <div><small>{{ $label }}</small><strong>{{ $valor }}</strong></div>
            </div>
        @endforeach
    </div>
    <div class="card-hr jus-results">
        <div class="card-hd">
            <h1 class="card-title-hr">Justificaciones</h1>
            <span class="card-subtitle-hr">{{ $eventos->total() }} {{ $eventos->total() === 1 ? 'resultado' : 'resultados' }}</span>
        </div>
        @if($eventos->count())
            <div class="table-wrap">
                <table class="bs-table hover">
                    <thead><tr><th>Fecha</th><th>Empleado</th><th>Horario programado</th><th>Tipo de irregularidad</th><th>Detalle de la irregularidad</th><th>Estado</th><th class="text-end">Acciones</th></tr></thead>
                    <tbody>
                    @foreach($eventos as $row)
                        @php
                            $s = json_decode($row->revision ?? $row->snapshot, true);
                            $d = $s['condiciones'];
                            $marca = $s['asistencia'];
                            $detalle = match ($row->tipo) {
                                'fuera_entrada', 'fuera_salida' => 'Distancia registrada: '.($marca[$row->tipo === 'fuera_entrada' ? 'distancia_entrada_metros' : 'distancia_salida_metros'] ?? '—').' m',
                                'falta' => 'Sin registro de asistencia',
                                'omision_salida' => 'Entrada '.substr($marca['llegada'],11,5).' · Sin salida',
                                'retardo' => 'Entrada '.substr($marca['llegada'],11,5).' · '.$row->minutos.' min tarde',
                                'salida_anticipada' => 'Salida '.substr($marca['salida'],11,5).' · '.$row->minutos.' min antes',
                            };
                            $badge = ['pendiente'=>'st-pending','justificada'=>'st-active','no_justificada'=>'st-terminated'][$row->estado];
                        @endphp
                        <tr>
                            <td>{{ \Carbon\Carbon::parse($row->fecha)->format('d/m/Y') }}</td>
                            <td>{{ $d['empleado'] }}<small class="d-block jus-secondary">{{ $d['codigo'] }}</small></td>
                            <td class="text-nowrap">{{ substr($s['inicio'],11,5) }} – {{ substr($s['fin'],11,5) }}{{ substr($s['inicio'],0,10) !== substr($s['fin'],0,10) ? ' (+1 día)' : '' }}</td>
                            <td>{{ $tipos[$row->tipo] }}</td>
                            <td>{{ $detalle }}</td>
                            <td><span class="badge-st {{ $badge }}">{{ $estados[$row->estado] }}</span>
                                @unless($row->vigente)<small class="d-block">Invalidada · {{ $row->causa }}</small>@endunless
                            </td>
                            <td class="text-end"><a class="btn-hr btn-outline-hr btn-sm-hr" href="{{ route('justificaciones.show',$row->id) }}">{{ $row->vigente && $row->estado==='pendiente'?'Resolver':'Consultar' }}</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if($eventos->hasPages())<div class="catalog-footer p-3">{{ $eventos->links() }}</div>@endif
        @else
            <div class="catalog-empty">No hay irregularidades para los filtros seleccionados.</div>
        @endif
    </div>
</section>
@endsection
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('jus-filters');
    const empresa = form.elements.empresa_id;
    form.querySelectorAll('[data-empresa-filter]').forEach(select => {
        const options = Array.from(select.options);
        const update = () => {
            const value = select.value;
            select.replaceChildren(...options.filter(o => !o.value || !empresa.value || o.dataset.empresa === empresa.value));
            select.value = Array.from(select.options).some(o => o.value === value) ? value : '';
            window.jQuery(select).trigger('change.select2');
        };
        window.jQuery(empresa).on('change', update);
        update();
    });
    form.querySelectorAll('input[type=date]').forEach(input => {
        const text = input.nextElementSibling;
        const update = () => {
            text.hidden = !input.value;
            text.textContent = input.value.split('-').reverse().join('/');
        };
        input.addEventListener('input', update);
        update();
    });
});
</script>
@endpush
