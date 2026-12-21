<?php

namespace App\Http\Controllers;

use App\Services\DocumentosPrivadosService;
use App\Services\Justificaciones\Detector;
use App\Services\Justificaciones\Resoluciones;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class JustificacionesController extends Controller
{
    private function empresas(Request $r)
    {
        abort_unless((int) $r->user()->profile === 2, 403);
        $empresas = $r->user()->empresas()
            ->wherePivot('control_total', true)
            ->orderBy('nombre')
            ->get(['empresas.id', 'empresas.nombre', 'empresas.razon_social']);
        foreach ($empresas as $e) {
            $e->nombre ??= $e->razon_social;
        }
        abort_if($empresas->isEmpty(), 403);

        return $empresas;
    }

    private function evento(Request $r, int $id)
    {
        $row = DB::table('asistencia_irregularidades')
            ->whereIn('empresa_id', $this->empresas($r)->modelKeys())
            ->where('id', $id)
            ->firstOrFail();
        $d = json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR);
        abort_unless($d['condiciones']['empresa_id'] == $row->empresa_id && $d['condiciones']['personal_id'] == $row->personal_id, 404);

        return $row;
    }

    private function vista(): array
    {
        return ['navigation' => DashboardController::navigation(), 'tipos' => Detector::TIPOS, 'estados' => Detector::ESTADOS];
    }

    public function index(Request $r)
    {
        $empresas = $this->empresas($r);
        $f = $r->validate([
            'empresa_id' => ['nullable', 'integer', Rule::in($empresas->modelKeys())],
            'centro_id' => 'nullable|integer',
            'departamento_id' => 'nullable|integer',
            'personal_id' => 'nullable|integer',
            'empleado' => 'nullable|string|max:100',
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => ['nullable', 'date_format:Y-m-d', Rule::when($r->filled('desde'), 'after_or_equal:desde')],
            'tipo' => ['nullable', Rule::in(array_keys(Detector::TIPOS))],
            'estado' => ['nullable', Rule::in(array_keys(Detector::ESTADOS))],
            'historico' => 'nullable|boolean',
        ]);
        $hoy = CarbonImmutable::today();
        $f += [
            'desde' => $hoy->startOfMonth()->toDateString(),
            'hasta' => $hoy->toDateString(),
            'estado' => 'pendiente',
            'historico' => 0,
        ];
        $ids = empty($f['empresa_id']) ? $empresas->modelKeys() : [$f['empresa_id']];
        $query = DB::table('asistencia_irregularidades')->whereIn('empresa_id', $ids);
        foreach (['centro_id', 'departamento_id', 'personal_id', 'tipo'] as $key) {
            if (isset($f[$key])) {
                $query->where($key, $f[$key]);
            }
        }
        if (isset($f['desde'])) {
            $query->where('fecha', '>=', $f['desde']);
        }
        if (isset($f['hasta'])) {
            $query->where('fecha', '<=', $f['hasta']);
        }
        if (isset($f['empleado'])) {
            $query->where(fn ($q) => $q->where('snapshot->condiciones->empleado', 'like', '%'.$f['empleado'].'%')->orWhere('snapshot->condiciones->codigo', 'like', '%'.$f['empleado'].'%'));
        }
        $totales = (clone $query)->where('vigente', true)->groupBy('estado')->selectRaw('estado,count(*) as total')->pluck('total', 'estado');
        if (isset($f['estado'])) {
            $query->where('estado', $f['estado']);
        }
        $eventos = $query
            ->where('vigente', ! $r->boolean('historico'))
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->paginate(config('constantes.itemsPorPagina'))->withQueryString();
        $catalogos = [];
        foreach (['centro_id' => 'centros', 'departamento_id' => 'departamentos', 'personal_id' => 'personal'] as $campo => $tabla) {
            $columnas = ['id', 'empresa_id', 'nombre'];
            if ($tabla === 'personal') {
                $columnas[] = 'codigo';
            }
            $catalogos[$campo] = DB::table($tabla)->whereIn('empresa_id', $empresas->modelKeys())
                ->orderBy('nombre')->get($columnas);
        }

        return view('justificaciones.index', $this->vista() + compact('empresas', 'totales', 'catalogos', 'eventos', 'f'));
    }

    public function show(Request $r, int $evento)
    {
        $row = $this->evento($r, $evento);
        $snapshot = json_decode($row->snapshot, true);
        $marcas = DB::table('asistencias')
            ->where('empresa_id', $row->empresa_id)
            ->where('personal_id', $row->personal_id)
            ->where('fecha', '>=', $row->fecha)
            ->where('fecha', '<', CarbonImmutable::parse($row->fecha)->addDay()->toDateString())->first(['llegada', 'salida', 'timezone_entrada', 'timezone_salida']);
        $historial = DB::table('justificacion_historial as h')
            ->leftJoin('users as u', 'u.id', '=', 'h.user_id')
            ->where('h.irregularidad_id', $evento)
            ->orderByDesc('h.id')
            ->get(['h.*', 'u.name as actor']);
        $resoluciones = DB::table('justificaciones')->where('empresa_id', $row->empresa_id)->where('irregularidad_id', $evento)->get();
        $actual = $resoluciones->firstWhere('efectiva_id', $evento);
        $docs = DB::table('justificacion_comprobantes')
            ->whereIn('justificacion_id', $resoluciones->pluck('id'))
            ->get()
            ->groupBy('justificacion_id');

        $companero = null;
        if ($row->vigente && $row->estado === 'pendiente' && $row->asistencia_id
            && in_array($row->tipo, ['fuera_entrada', 'fuera_salida'], true)) {
            $companero = DB::table('asistencia_irregularidades')->where('empresa_id', $row->empresa_id)
                ->where('personal_id', $row->personal_id)->where('fecha', $row->fecha)
                ->where('asistencia_id', $row->asistencia_id)->where('vigente', true)
                ->where('estado', 'pendiente')->where('tipo', $row->tipo === 'fuera_entrada' ? 'fuera_salida' : 'fuera_entrada')->first();
        }

        return response()->view('justificaciones.show', $this->vista() + compact('row', 'snapshot', 'marcas', 'historial', 'actual', 'docs', 'companero'))->header('Cache-Control', 'private, no-store');
    }

    public function resolver(Request $r, int $evento, Resoluciones $servicio)
    {
        $row = $this->evento($r, $evento);
        $data = $r->validate([
            'accion' => 'required|in:justificada,no_justificada,revocar',
            'companero' => 'nullable|integer',
            'resolucion_id' => 'required_if:accion,revocar|nullable|integer',
            'motivo' => ['required', 'string', 'regex:/\S/u', 'max:5000'],
            'comprobantes' => 'prohibited_unless:accion,justificada|array|max:3',
            'comprobantes.*' => DocumentosPrivadosService::reglasArchivo('pdf,jpg,jpeg,png,webp'),
        ], ['motivo.required' => 'Escribe el motivo de la decisión.', 'comprobantes.max' => 'Adjunta hasta tres comprobantes.']);
        $companero = isset($data['companero']) ? $this->evento($r, (int) $data['companero']) : null;
        $servicio->guardar($r->user(), $row, $data['accion'], trim($data['motivo']), $r->file('comprobantes', []), $data['resolucion_id'] ?? null, $companero);

        return redirect()->route('justificaciones.show', $evento)->with('status', 'Se registró la decisión en el historial.');
    }

    public function archivo(Request $r, int $evento, int $archivo, DocumentosPrivadosService $archivos)
    {
        $row = $this->evento($r, $evento);
        $doc = DB::table('justificacion_comprobantes as c')
            ->join('justificaciones as j', 'j.id', '=', 'c.justificacion_id')
            ->where('j.empresa_id', $row->empresa_id)
            ->where('j.irregularidad_id', $evento)
            ->where('c.id', $archivo)
            ->select('c.*')
            ->firstOrFail();

        return $archivos->responder($doc->ruta_privada, $doc->nombre_original, $doc->mime, true);
    }
}
