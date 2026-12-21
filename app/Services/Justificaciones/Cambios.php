<?php

namespace App\Services\Justificaciones;

use App\Models\Asistencia;
use App\Models\Centro;
use App\Models\Empresa;
use App\Models\FestivoEmpresa;
use App\Models\FestivoOficial;
use App\Models\Incapacidad;
use App\Models\Personal;
use App\Models\Vacacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use function Illuminate\Support\defer;

class Cambios
{
    public static function registrar(): void
    {
        Asistencia::saved(function (Asistencia $a) {
            // Conservar el radio aplicado al guardar la marca, dentro de su transacción.
            foreach (['entrada' => 'llegada', 'salida' => 'salida'] as $lado => $marca) {
                if ($a->{$marca} && ($a->wasRecentlyCreated || $a->wasChanged([$marca, 'rango_'.$lado, 'distancia_'.$lado.'_metros']))) {
                    DB::table('justificacion_ubicaciones')->updateOrInsert(
                        ['asistencia_id' => $a->id, 'tipo' => $lado],
                        ['radio_metros' => $a->modalidad === 'HOME_OFFICE' ? null : Empresa::whereKey($a->empresa_id)->value('metros_distancia_entrada'),
                         'capturada_utc' => now('UTC')]
                    );
                }
        }
            $persona = $a->personal_id;
            $fecha = $a->fecha->toDateString();
            DB::afterCommit(function () use ($persona, $fecha) {
                defer(function () use ($persona, $fecha) {
                    try {
                        app(Detector::class)->marca($persona, $fecha);
                    } catch (\Throwable $e) {
                        Log::warning('Justificaciones: recuperar marca por cron', ['clase' => $e::class, 'personal_id' => $persona, 'fecha' => $fecha]);
                    }
                })->always();
            });
        });
        Centro::updated(function ($c) {
            if ($c->wasChanged(['timezone', 'activo', 'empresa_id'])) {
                app(Vigencias::class)->capturar(Personal::where('centro_id', $c->id), 'centro');
            }
        });
        Empresa::updated(function ($e) {
            if ($e->wasChanged(['minutos_tolerancia_entrada', 'activa'])) {
                app(Vigencias::class)->capturar(Personal::where('empresa_id', $e->id), 'empresa');
            }
        });
        foreach ([Vacacion::class, Incapacidad::class] as $modelo) {
            $modelo::saved(fn ($r) => DB::table('justificacion_jornadas')->where('empresa_id', $r->empresa_id)->where('personal_id', $r->personal_id)->whereBetween('fecha', [$r->fecha_inicio->toDateString(), $r->fecha_fin->toDateString()])->update(['evaluar_utc' => now('UTC')]));
        }
        foreach ([FestivoEmpresa::class, FestivoOficial::class] as $modelo) {
            $callback = function ($f) {
                $dias = array_filter([substr((string) $f->getRawOriginal('fecha'), 0, 10), $f->fecha->toDateString()]);
                DB::table('justificacion_jornadas')
                    ->whereIn('fecha', $dias)
                    ->when($f instanceof FestivoEmpresa, fn ($q) => $q->whereIn('empresa_id', array_filter([$f->getRawOriginal('empresa_id'), $f->empresa_id])))
                    ->update(['evaluar_utc' => now('UTC')]);
            };
            $modelo::saved($callback);
            $modelo::deleted($callback);
        }
    }
}
