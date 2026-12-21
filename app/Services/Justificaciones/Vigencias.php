<?php

namespace App\Services\Justificaciones;

use App\Models\Personal;
use App\Services\RegistroAsistenciaService;
use App\Support\HoraliaTimezones;
use Carbon\CarbonImmutable as Fecha;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Vigencias
{
    public const MARGEN = 60;

    public function __construct(private RegistroAsistenciaService $registro) {}

    public function activar(): void
    {
        $now = Fecha::now();
        DB::table('justificacion_control')->insertOrIgnore(['id' => 1, 'activacion_utc' => $now->utc(), 'cursor_marcas' => $now->format('Y-m-d H:i:s')]);
        if (DB::table('justificacion_control')->value('lista')) {
            return;
        }
        $this->capturar(Personal::query(), 'activacion');
        DB::table('justificacion_control')->where('id', 1)->update(['lista' => true]);
    }

    public function persona(int $id, string $origen): void
    {
        $this->capturar(Personal::whereKey($id), $origen);
    }

    public function capturar($query, string $origen): void
    {
        if (! DB::table('justificacion_control')->exists()) {
            return;
        }
        $query->select('id')->chunkById(100, function ($ids) use ($origen) {
            DB::transaction(function () use ($ids, $origen) {
                $personas = Personal::with(['empresa', 'centro', 'horarios', 'departamento'])
                    ->whereKey($ids->modelKeys())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $old = DB::table('horario_versiones')
                    ->whereIn('personal_vigente', $ids->modelKeys())
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('personal_id');
                $desde = Fecha::now('UTC')->format('Y-m-d H:i:s.u');
                $rows = [];
                $cerrar = [];
                foreach ($personas as $p) {
                    $prev = $old->get($p->id);
                    if (! $p->empresa_id) {
                        Log::warning('Justificaciones: empleado sin empresa', ['personal_id' => $p->id]);

                        continue;
                    }
                    if ($prev && $origen === 'activacion') {
                        continue;
                    }
                    $c = $p->centro;
                    $e = $p->empresa;
                    $zona = HoraliaTimezones::forCenter($c?->timezone);
                    $turnos = $this->registro->horariosLaborales($p)
                        ->filter(fn ($h) => $this->horaValida($h->entrada) && $this->horaValida($h->salida))->sortKeys()
                        ->map(fn ($h) => $h->only(['entrada', 'salida', 'horario_id', 'modalidad', 'trabaja_festivos']))->all();
                    $dias = array_values($this->registro->diasLaborados($p));
                    sort($dias);
                    $configurada = $c && $c->empresa_id == $p->empresa_id && $c->timezone === $zona;
                    $activo = $p->activo && $e?->activa && $c?->activo && $configurada;
                    $datos = [
                        'empresa_id' => $p->empresa_id,
                        'empresa' => $e?->nombre ?: $e?->razon_social,
                        'personal_id' => $p->id,
                        'empleado' => $p->nombre,
                        'codigo' => $p->codigo,
                        'centro_id' => $p->centro_id,
                        'centro' => $c?->nombre,
                        'zona' => $zona,
                        'departamento_id' => $p->departamento_id,
                        'departamento' => $p->departamento?->nombre,
                        'activo' => $activo,
                        'baja' => $p->getRawOriginal('fecha_baja'),
                        'dias' => $dias,
                        'turnos' => $turnos,
                        'tolerancia' => $e?->minutos_tolerancia_entrada,
                    ];
                    if ($prev && json_decode($prev->condiciones, true) == $datos) {
                        continue;
                    }
                    if ($prev) {
                        $cerrar[] = $prev->id;
                    }
                    if ($p->activo && (! $configurada || ! $turnos || array_diff($dias, array_keys($turnos)))) {
                        Log::warning('Justificaciones: configuración incompleta', ['personal_id' => $p->id]);
                    }
                    $rows[] = [
                        'empresa_id' => $p->empresa_id,
                        'personal_id' => $p->id,
                        'personal_vigente' => $p->id,
                        'desde_utc' => $desde,
                        'zona' => $zona,
                        'condiciones' => json_encode($datos, JSON_THROW_ON_ERROR),
                        'origen' => $origen === 'alta' && app()->runningInConsole() && ! auth()->check() ? 'importacion' : $origen,
                        'user_id' => $origen === 'activacion' ? null : auth()->id(),
                        'proxima_utc' => $activo && $turnos ? substr($desde, 0, 19) : null,
                    ];
                }
                if ($cerrar) {
                    DB::table('horario_versiones')->whereIn('id', $cerrar)->update(['hasta_utc' => $desde, 'personal_vigente' => null]);
                }
                if ($rows) {
                    DB::table('horario_versiones')->insert($rows);
                }
            }, 3);
        });
    }

    private function horaValida(?string $hora): bool
    {
        return $hora !== null && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $hora) === 1;
    }

    // Cada versión solo programa inicios en [desde, hasta). Se recupera una semana por lote.
    public function planificar(Fecha $ahora, ?int $persona = null): int
    {
        return DB::transaction(function () use ($ahora, $persona) {
            $versiones = DB::table('horario_versiones')->where('proxima_utc', '<=', $ahora)
                ->when($persona, fn ($q) => $q->where('personal_id', $persona))
                ->orderBy('proxima_utc')
                ->orderBy('id')
                ->limit(100)
                ->lockForUpdate()
                ->get();
            $rows = [];
            $cursors = [];
            foreach ($versiones as $v) {
                $d = json_decode($v->condiciones, true, 512, JSON_THROW_ON_ERROR);
                $dia = Fecha::parse($v->proxima_utc, 'UTC')->setTimezone($v->zona)->startOfDay();
                $next = null;
                for ($i = 0; $i < 15; $i++,$dia = $dia->addDay()) {
                    $h = $d['turnos'][$dia->dayOfWeekIso] ?? null;
                    if (! $h) {
                        continue;
                    }
                    $inicio = $dia->setTimeFromTimeString($h['entrada'])->utc();
                    if ($inicio->lt(Fecha::parse($v->desde_utc, 'UTC'))) {
                        continue;
                    }
                    if ($d['baja'] && $inicio->gte(Fecha::parse($d['baja'])->utc())) {
                        break;
                    }
                    if ($v->hasta_utc && $inicio->gte(Fecha::parse($v->hasta_utc, 'UTC'))) {
                        break;
                    }
                    if ($inicio->gt($ahora) || $i >= 7) {
                        $next = $inicio->toDateTimeString();
                        break;
                    }
                    $fecha = $dia->toDateString();
                    $cierre = $this->registro->scheduledExit((object) $h, $fecha, $v->zona)->utc()->addMinutes(self::MARGEN)->toDateTimeString();
                    $rows[] = [
                        'version_id' => $v->id,
                        'empresa_id' => $v->empresa_id,
                        'personal_id' => $v->personal_id,
                        'fecha' => $fecha,
                        'cierre_utc' => $cierre,
                        'evaluar_utc' => $ahora->toDateTimeString(),
                    ];
                }
                $cursors[$next ?? ''][] = $v->id;
            }
            foreach (array_chunk($rows, 100) as $batch) {
                DB::table('justificacion_jornadas')->insertOrIgnore($batch);
            }
            foreach ($cursors as $next => $ids) {
                DB::table('horario_versiones')->whereIn('id', $ids)->update(['proxima_utc' => $next ?: null]);
            }

            return $versiones->count();
        }, 3);
    }
}
