<?php

namespace App\Services\Justificaciones;

use App\Models\Incapacidad;
use Carbon\CarbonImmutable as Fecha;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Detector
{
    public const TIPOS = [
        'fuera_entrada' => 'Fuera de rango de entrada',
        'fuera_salida' => 'Fuera de rango de salida',
        'falta' => 'Falta',
        'retardo' => 'Retardo',
        'salida_anticipada' => 'Salida Anticipada',
        'omision_salida' => 'Omisión de Salida',
    ];

    public const ESTADOS = ['pendiente' => 'Pendiente', 'justificada' => 'Justificada', 'no_justificada' => 'No justificada'];

    public array $metricas = [
        'jornadas' => 0,
        'omitidas' => 0,
        'invalidadas' => 0,
        'reactivadas' => 0,
        'reevaluadas' => 0,
        'reintentos' => 0,
        'detecciones' => [],
    ];

    public array $empresas = [];

    public function marca(int $persona, string $fecha): void
    {
        if (! DB::table('justificacion_control')->value('lista')) {
            return;
        }
        $now = Fecha::now('UTC');
        app(Vigencias::class)->planificar($now, $persona);
        $id = DB::table('justificacion_jornadas')->where('personal_id', $persona)->where('fecha', $fecha)->value('id');
        if ($id) {
            $this->lote([$id], $now);
        }
    }

    public function lote(array $ids, Fecha $now): void
    {
        DB::transaction(function () use ($ids, $now) {
            // Bloquear el trabajo de este lote, nunca las checadas.
            $dias = DB::table('justificacion_jornadas')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($dias->isEmpty()) {
                return;
            }
            $versiones = DB::table('horario_versiones')->whereIn('id', $dias->pluck('version_id'))->get()->keyBy('id');
            $personas = $dias->pluck('personal_id')->unique();
            $rango = [$dias->min('fecha'), $dias->max('fecha')];
            $limite = Fecha::parse($rango[1])->addDay()->toDateString();
            $key = fn ($r) => $r->personal_id.'|'.substr($r->fecha, 0, 10);
            $marcas = DB::table('asistencias')
                ->whereIn('personal_id', $personas)
                ->where('fecha', '>=', $rango[0])
                ->where('fecha', '<', $limite)
                ->get([
                    'id',
                    'empresa_id',
                    'personal_id',
                    'fecha',
                    'llegada',
                    'salida',
                    'llegada_utc',
                    'salida_utc',
                    'timezone_entrada',
                    'timezone_salida',
                    'modalidad',
                    'minutos_tarde',
                    'minutos_salida_temprano',
                    'rango_entrada', 'rango_salida',
                    'distancia_entrada_metros', 'distancia_salida_metros',
                    'centro_trabajo_entrada_id', 'centro_trabajo_salida_id',
                ])->keyBy($key);
            $corteRangos = DB::table('justificacion_corte_rangos')->where('id', 1)->value('activacion_utc');
            $ubicaciones = DB::table('justificacion_ubicaciones')
                ->whereIn('asistencia_id', $marcas->pluck('id'))
                ->get()->keyBy(fn ($r) => $r->asistencia_id.'|'.$r->tipo);
            $festivos = DB::table('festivos_oficiales')
                ->where('fecha', '>=', $rango[0])
                ->where('fecha', '<', $limite)
                ->orderBy('id')
                ->get(['id', 'fecha', 'conmemoracion'])
                ->groupBy(fn ($f) => substr($f->fecha, 0, 10));
            $locales = DB::table('festivos_empresas')
                ->whereIn('empresa_id', $dias->pluck('empresa_id'))
                ->where('fecha', '>=', $rango[0])
                ->where('fecha', '<', $limite)
                ->orderBy('id')
                ->get(['id', 'empresa_id', 'fecha', 'conmemoracion'])
                ->groupBy(fn ($f) => $f->empresa_id.'|'.substr($f->fecha, 0, 10));
            $vacaciones = DB::table('vacaciones_fechas as f')
                ->join('vacaciones as v', 'v.id', '=', 'f.vacacion_id')
                ->whereIn('v.personal_id', $personas)
                ->where('f.fecha', '>=', $rango[0])
                ->where('f.fecha', '<', $limite)
                ->where('v.estado', 'registrado')
                ->get(['v.empresa_id', 'v.personal_id', 'f.fecha', 'v.id'])
                ->keyBy($key);
            $incap = [];
            foreach (Incapacidad::whereIn('personal_id', $personas)->where('estado', 'vigente')->where('fecha_inicio', '<', $limite)->where('fecha_fin', '>=', $rango[0])->get(['id', 'personal_id', 'empresa_id', 'snapshot']) as $i) {
                foreach ($i->snapshot['fechas'] ?? [] as $f) {
                    if ($f['laborable'] ?? false) {
                        $incap[$i->empresa_id.'|'.$i->personal_id.'|'.$f['fecha']] = $i->id;
                    }
                }
            }
            $actuales = DB::table('asistencia_irregularidades')
                ->select(['id', 'empresa_id', 'personal_id', 'fecha', 'tipo', 'estado', 'vigente', 'evidencia'])
                ->whereIn('empresa_id', $dias->pluck('empresa_id'))
                ->whereIn('personal_id', $personas)
                ->where('fecha', '>=', $rango[0])
                ->where('fecha', '<', $limite)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->groupBy($key);
            $nuevas = [];
            $logs = [];
            $siguientes = [];
            $invalidaciones = [];
            $reactivaciones = [];
            foreach ($dias as $j) {
                $this->metricas['jornadas']++;
                $this->empresas[$j->empresa_id] = true;
                $v = $versiones[$j->version_id];
                $d = json_decode($v->condiciones, true, 512, JSON_THROW_ON_ERROR);
                $fecha = $j->fecha;
                $k = $key($j);
                $m = $marcas->get($k);
                $zona = $v->zona;
                $day = Fecha::parse($fecha, $zona);
                $h = $d['turnos'][$day->dayOfWeekIso];
                $inicio = $day->setTimeFromTimeString($h['entrada']);
                $fin = Fecha::parse($j->cierre_utc, 'UTC')->subMinutes(Vigencias::MARGEN);
                $cal = ['oficial' => ($festivos->get($fecha) ?? collect())->values()->all(), 'empresa' => ($locales->get($j->empresa_id.'|'.$fecha) ?? collect())->values()->all()];
                $vac = $vacaciones->get($k);
                $cobertura = ['vacacion' => $vac && $vac->empresa_id == $j->empresa_id ? $vac->id : null, 'incapacidad' => $incap[$j->empresa_id.'|'.$k] ?? null];
                $cerrada = $now->toDateTimeString() >= $j->cierre_utc;
                $causa = null;
                $tipos = [];
                if ($m && ($m->empresa_id != $j->empresa_id || ! $m->llegada)) {
                    $causa = 'Registro de asistencia inconsistente';
                    Log::warning('Justificaciones: asistencia inconsistente', ['asistencia_id' => $m->id]);
                } elseif (array_filter($cobertura)) {
                    $causa = 'Cobertura vigente';
                } elseif (array_filter($cal) && ! $h['trabaja_festivos']) {
                    $causa = 'Festivo sin obligación laboral';
                } else {
                    if (! $m && $cerrada) {
                        $tipos['falta'] = null;
                    }
                    if ($m && $m->minutos_tarde > 0) {
                        $tipos['retardo'] = (int) $m->minutos_tarde;
                    }
                    if ($m && ! $m->salida && $cerrada) {
                        $tipos['omision_salida'] = null;
                    }
                    if ($m && $m->salida && $m->minutos_salida_temprano > 0) {
                        $tipos['salida_anticipada'] = (int) $m->minutos_salida_temprano;
                    }
                }
                if ($m && $m->empresa_id == $j->empresa_id && $m->llegada && $m->modalidad !== 'HOME_OFFICE') {
                    foreach (['entrada' => ['llegada', 'fuera_entrada'], 'salida' => ['salida', 'fuera_salida']] as $lado => [$marca, $tipo]) {
                        $instante = $m->{$lado === 'entrada' ? 'llegada_utc' : 'salida_utc'} ?? null;
                        if ($corteRangos && $instante && $instante >= $corteRangos
                            && $m->{$marca} && $m->{'rango_'.$lado} === 'Fuera de rango'
                            && is_numeric($m->{'distancia_'.$lado.'_metros'}) && $m->{'distancia_'.$lado.'_metros'} >= 0) {
                            $tipos[$tipo] = null;
                        }
                    }
                }
                if (! $tipos) {
                    $this->metricas['omitidas']++;
                }
                $siguientes[$cerrada ? '' : $j->cierre_utc][] = $j->id;
                $existentes = ($actuales->get($k) ?? collect())->where('empresa_id', $j->empresa_id)->keyBy('tipo');
                if (! $tipos && ! $existentes->count()) {
                    continue;
                }
                $base = ['empresa_id' => $j->empresa_id, 'personal_id' => $j->personal_id, 'fecha' => $fecha];
                $evidencia = $base + [
                    'version_id' => $v->id,
                    'condiciones' => $d,
                    'turno' => $h,
                    'inicio' => $inicio->toIso8601String(),
                    'fin' => $fin->setTimezone($zona)->toIso8601String(),
                    'inicio_utc' => $inicio->utc()->toDateTimeString(),
                    'fin_utc' => $fin->toDateTimeString(),
                    'margen' => Vigencias::MARGEN,
                    'festivos' => $cal,
                    'cobertura' => $cobertura,
                    'asistencia' => $m,
                    'ubicacion' => [
                        'entrada' => $m ? ($ubicaciones->get($m->id.'|entrada') ?? null) : null,
                        'salida' => $m ? ($ubicaciones->get($m->id.'|salida') ?? null) : null,
                    ],
                    'regla' => 1,
                    'evaluacion_utc' => $now->toDateTimeString(),
                ];
                foreach (array_unique([...array_keys($tipos), ...$existentes->keys()->all()]) as $tipo) {
                    // Los eventos de ubicación anteriores al corte quedan intactos.
                    if (in_array($tipo, ['fuera_entrada', 'fuera_salida'], true)) {
                        $instante = $tipo === 'fuera_entrada' ? ($m->llegada_utc ?? null) : ($m->salida_utc ?? null);
                        if (! $corteRangos || ! $instante || $instante < $corteRangos) {
                            continue;
                        }
                    }
                    $valida = array_key_exists($tipo, $tipos);
                    $min = $tipos[$tipo] ?? null;
                    $snap = $evidencia + ['tipo' => $tipo, 'minutos' => $min];
                    $json = json_encode($snap, JSON_THROW_ON_ERROR);
                    // Una salida posterior no cambia la evidencia de un retardo.
                    $huella = hash('sha256', json_encode([$v->id, $tipo, $min, $m?->id, $m?->llegada, $tipo === 'salida_anticipada' ? $m?->salida : null, $cal], JSON_THROW_ON_ERROR));
                    if (in_array($tipo, ['fuera_entrada', 'fuera_salida'], true)) {
                        $lado = $tipo === 'fuera_entrada' ? 'entrada' : 'salida';
                        $marca = $lado === 'entrada' ? 'llegada' : 'salida';
                        $huella = hash('sha256', json_encode([$v->id, $tipo, $m?->id, $m?->{$marca}, $m?->{'rango_'.$lado}, $m?->{'distancia_'.$lado.'_metros'}], JSON_THROW_ON_ERROR));
                    }
                    $row = $existentes->get($tipo);
                    if (! $row) {
                        $nuevas[] = $base + [
                            'tipo' => $tipo,
                            'centro_id' => $d['centro_id'],
                            'departamento_id' => $d['departamento_id'],
                            'asistencia_id' => $m?->id,
                            'minutos' => $min,
                            'snapshot' => $json,
                            'evidencia' => $huella,
                            'detectada_utc' => $now->toDateTimeString(),
                        ];
                        $this->metricas['detecciones'][$tipo] = ($this->metricas['detecciones'][$tipo] ?? 0) + 1;

                        continue;
                    }
                    $cambio = $valida && $row->evidencia !== $huella;
                    if ((bool) $row->vigente === $valida && ! $cambio) {
                        continue;
                    }
                    $motivo = $causa ?? ($valida ? 'Obligación y evidencia verificadas' : 'Marcación posterior');
                    $estado = $row->estado;
                    $update = [
                        'revision' => $json,
                        'vigente' => $valida,
                        'invalidada_utc' => $valida ? null : $now->toDateTimeString(),
                        'causa' => $valida ? null : $motivo,
                    ];
                    if ($cambio) {
                        $estado = 'pendiente';
                        $motivo = 'Cambio material de evidencia';
                        $update += ['estado' => $estado, 'minutos' => $min, 'evidencia' => $huella, 'asistencia_id' => $m?->id];
                        DB::table('justificaciones')
                            ->where('efectiva_id', $row->id)
                            ->update(['efectiva_id' => null, 'revocada_utc' => $now, 'motivo_revocacion' => $motivo]);
                        DB::table('asistencia_irregularidades')->where('id', $row->id)->update($update);
                    } elseif (! $valida) {
                        $invalidaciones[$motivo][] = $row->id;
                    } else {
                        $reactivaciones[] = $row->id;
                    }
                    $this->metricas[$valida ? ($row->vigente ? 'reevaluadas' : 'reactivadas') : 'invalidadas']++;
                    $logs[] = [
                        'irregularidad_id' => $row->id,
                        'accion' => $valida ? ($row->vigente ? 'reevaluada' : 'reactivada') : 'invalidada',
                        'anterior' => $row->estado,
                        'nuevo' => $estado,
                        'motivo' => $motivo,
                        'fecha_utc' => $now->toDateTimeString(),
                        'datos' => $json,
                    ];
                }
            }
            foreach ($invalidaciones as $razon => $eventos) {
                DB::table('asistencia_irregularidades')
                    ->whereIn('id', $eventos)
                    ->update(['vigente' => false, 'invalidada_utc' => $now, 'causa' => $razon]);
            }
            if ($reactivaciones) {
                DB::table('asistencia_irregularidades')
                    ->whereIn('id', $reactivaciones)
                    ->update(['vigente' => true, 'invalidada_utc' => null, 'causa' => null]);
            }
            if ($nuevas) {
                foreach (array_chunk($nuevas, 50) as $batch) {
                    DB::table('asistencia_irregularidades')->insert($batch);
                }
                $map = DB::table('asistencia_irregularidades')
                    ->whereIn('empresa_id', $dias->pluck('empresa_id'))
                    ->whereIn('personal_id', $personas)
                    ->where('fecha', '>=', $rango[0])
                    ->where('fecha', '<', $limite)
                    ->get(['id', 'empresa_id', 'personal_id', 'fecha', 'tipo'])
                    ->keyBy(fn ($r) => $r->empresa_id.'|'.$key($r).'|'.$r->tipo);
                foreach ($nuevas as $n) {
                    $logs[] = [
                        'irregularidad_id' => $map[implode('|', [$n['empresa_id'], $n['personal_id'], $n['fecha'], $n['tipo']])]->id,
                        'accion' => 'detectada',
                        'anterior' => null,
                        'nuevo' => 'pendiente',
                        'motivo' => self::TIPOS[$n['tipo']],
                        'fecha_utc' => $n['detectada_utc'],
                        'datos' => '{}',
                    ];
                }
            }
            foreach (array_chunk($logs, 75) as $batch) {
                DB::table('justificacion_historial')->insert($batch);
            }
            foreach ($siguientes as $at => $list) {
                DB::table('justificacion_jornadas')->whereIn('id', $list)->update(['evaluar_utc' => $at ?: null, 'intentos' => 0]);
            }
        });
    }
}
