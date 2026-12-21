<?php

namespace App\Console\Commands;

use App\Services\Justificaciones\Detector;
use App\Services\Justificaciones\Vigencias;
use Carbon\CarbonImmutable as Fecha;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class DetectarIrregularidades extends Command
{
    protected $signature = 'horalia:detectar-irregularidades {--activar : Fijar el corte actual y crear la línea base}';

    protected $description = 'Planifica jornadas y reconcilia marcaciones y coberturas';

    public function handle(Vigencias $vigencias, Detector $detector): int
    {
        $lock = Cache::lock('horalia.justificaciones', 1800);
        if (! $lock->get()) {
            $this->warn('Ya hay una ejecución activa.');

            return self::SUCCESS;
        }
        $start = microtime(true);
        $now = Fecha::now('UTC');
        $errores = 0;
        $stats = ['versiones' => 0, 'marcas' => 0];
        $id = null;
        try {
            $id = DB::table('justificacion_ejecuciones')->insertGetId(['inicio_utc' => $now, 'estado' => 'procesando']);
            if ($this->option('activar')) {
                $vigencias->activar();
            }
            $control = DB::table('justificacion_control')->first();
            if (! $control?->lista) {
                $this->warn('Falta activar la línea base.');

                return self::FAILURE;
            }
            $stats['cursor_inicial'] = $control->cursor_marcas;
            while (microtime(true) - $start < 480 && ($num = $vigencias->planificar($now))) {
                $stats['versiones'] += $num;
            }
            // updated_at usa la zona de la aplicación. Releer media hora cubre confirmaciones tardías.
            $hasta = $now->setTimezone(config('app.timezone'))->toDateTimeString();
            $desde = Fecha::parse($control->cursor_marcas)->subMinutes(30)->toDateTimeString();
            $marcas = DB::table('asistencias')
                ->select(['id', 'personal_id', 'fecha', 'updated_at', 'llegada', 'salida'])
                ->whereBetween('updated_at', [$desde, $hasta])
                ->orderBy('updated_at')
                ->orderBy('id');
            $last = null;
            while (microtime(true) - $start < 850) {
                $query = clone $marcas;
                if ($last) {
                    $query->where(fn ($q) => $q->where('updated_at', '>', $last->updated_at)->orWhere(fn ($s) => $s->where('updated_at', $last->updated_at)->where('id', '>', $last->id)));
                }
                $batch = $query->limit(200)->get();
                if ($batch->isEmpty()) {
                    DB::table('justificacion_control')->where('id', 1)->update(['cursor_marcas' => $hasta]);
                    break;
                }
                foreach ($batch as $marca) {
                    if (! $marca->llegada && $marca->salida) {
                        Log::warning('Justificaciones: salida aislada', ['asistencia_id' => $marca->id]);
                    }
                }
                foreach ($batch->groupBy(fn ($r) => substr($r->fecha, 0, 10)) as $fecha => $group) {
                    DB::table('justificacion_jornadas')
                        ->where('fecha', $fecha)
                        ->whereIn('personal_id', $group->pluck('personal_id'))
                        ->update(['evaluar_utc' => $now]);
                }
                $last = $batch->last();
                $stats['marcas'] += $batch->count();
                DB::table('justificacion_control')->where('id', 1)->update(['cursor_marcas' => $last->updated_at]);
            }
            while (microtime(true) - $start < 1350) {
                $due = DB::table('justificacion_jornadas')
                    ->where('evaluar_utc', '<=', $now)
                    ->orderBy('evaluar_utc')
                    ->orderBy('id')
                    ->limit(300)
                    ->get(['id', 'empresa_id', 'fecha', 'intentos']);
                if ($due->isEmpty()) {
                    break;
                }
                foreach ($due->groupBy(fn ($r) => $r->empresa_id.'|'.$r->fecha) as $group) {
                    foreach ($group->chunk(100) as $items) {
                        $ids = $items->pluck('id')->all();
                        $detector->metricas['reintentos'] += $items->where('intentos', '>', 0)->count();
                        $anteriores = $detector->metricas;
                        try {
                            $detector->lote($ids, $now);
                        } catch (Throwable $e) {
                            $detector->metricas = $anteriores;
                            $errores++;
                            Log::error('Justificaciones: lote pendiente', ['ejecucion' => $id, 'clase' => $e::class, 'primera' => $ids[0], 'linea' => $e->getLine()]);
                            DB::table('justificacion_jornadas')
                                ->whereIn('id', $ids)
                                ->update(['evaluar_utc' => $now->addMinutes(10), 'intentos' => DB::raw('intentos+1')]);
                        }
                    }
                }
            }
            $stats['pendientes'] = DB::table('justificacion_jornadas')->where('evaluar_utc', '<=', $now)->count();
            $stats['cursor_final'] = DB::table('justificacion_control')->value('cursor_marcas');

            return $errores ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $errores++;
            $this->error($e::class.' en '.basename($e->getFile()).' línea '.$e->getLine());

            return self::FAILURE;
        } finally {
            try {
                $stats += $detector->metricas + [
                    'empresas' => count($detector->empresas),
                    'errores' => $errores,
                    'ms' => round((microtime(true) - $start) * 1000),
                    'memoria' => memory_get_peak_usage(true),
                ];
                if ($id) {
                    DB::table('justificacion_ejecuciones')->where('id', $id)->update([
                        'fin_utc' => Fecha::now('UTC'),
                        'estado' => $errores ? 'error' : (isset($stats['cursor_final']) ? 'finalizada' : 'inactiva'),
                        'metricas' => json_encode($stats),
                    ]);
                }
                $this->line(json_encode($stats));
            } finally {
                $lock->release();
            }
        }
    }
}
