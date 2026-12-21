<?php

namespace App\Services\Justificaciones;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class Clasificacion
{
    public const FILTROS = [
        'fuera_entrada' => 'fuera_rango_entrada',
        'fuera_salida' => 'fuera_rango_salida',
        'retardo' => 'retardos',
        'salida_anticipada' => 'salidas_anticipadas',
        'omision_salida' => 'salidas_pendientes',
        'falta' => 'posibles_faltas',
    ];

    public static function etiqueta(string $tipo, string $estado): string
    {
        $base = Detector::TIPOS[$tipo];
        if ($estado === 'pendiente') {
            return $base;
        }
        $adjetivos = in_array($tipo, ['retardo', 'fuera_entrada', 'fuera_salida'], true) ? ['Justificado', 'Injustificado'] : ['Justificada', 'Injustificada'];

        return $base.' '.($estado === 'justificada' ? $adjetivos[0] : $adjetivos[1]);
    }

    public static function autorizado(int $empresa, ?int $usuario = null): bool
    {
        $user = $usuario ? User::find($usuario) : auth()->user();

        return (int) $user?->profile === 2 && $user->empresas()->whereKey($empresa)->wherePivot('control_total', true)->exists();
    }

    public static function texto(array $fila): string
    {
        $etiqueta = $fila['etiqueta'];
        if (! isset($fila['motivo'])) {
            return $etiqueta;
        }
        $key = 'motivos.'.auth()->id().'.'.$fila['empresa_id'];
        $attrs = request()->attributes;
        if (! $attrs->has($key)) {
            $attrs->set($key, self::autorizado($fila['empresa_id']));
        }

        return $attrs->get($key) ? $etiqueta.' · '.$fila['motivo'] : $etiqueta;
    }

    private static function query(int $empresa)
    {
        return DB::table('asistencia_irregularidades as i')->leftJoin('justificaciones as j', function ($join) {
            $join->on('j.efectiva_id', '=', 'i.id')->on('j.irregularidad_id', '=', 'i.id')->on('j.empresa_id', '=', 'i.empresa_id');
        })->where('i.empresa_id', $empresa)->where('i.vigente', true);
    }

    private static function resumen($r, bool $permitido): array
    {
        return ['empresa_id' => $r->empresa_id, 'etiqueta' => self::etiqueta($r->tipo, $r->estado), 'motivo' => $permitido ? $r->motivo : null];
    }

    public static function asistencias($records, int $empresa, ?bool $permitido = null): void
    {
        $rows = self::query($empresa)
            ->whereIn('i.asistencia_id', $records->pluck('id'))
            ->orderBy('i.tipo')
            ->get(['i.empresa_id', 'i.asistencia_id', 'i.tipo', 'i.estado', 'j.motivo'])
            ->groupBy('asistencia_id');
        $permitido ??= $rows->isNotEmpty() && self::autorizado($empresa);
        foreach ($records as $a) {
            $a->setRelation('clasificaciones', ($rows->get($a->id) ?? collect())->map(fn ($r) => self::resumen($r, $permitido))->all());
        }
    }

    public static function detalle($record): string
    {
        return implode(' | ', array_map(self::texto(...), $record->clasificaciones ?? []));
    }

    public static function totales(int $empresa, string $desde, string $hasta): array
    {
        return DB::table('asistencia_irregularidades')
            ->where('empresa_id', $empresa)
            ->where('vigente', true)
            ->whereNotNull('asistencia_id')
            ->whereBetween('fecha', [$desde, $hasta])
            ->groupBy('tipo', 'estado')
            ->selectRaw('tipo, estado, count(*) as total')
            ->get()
            ->mapWithKeys(fn ($r) => [self::etiqueta($r->tipo, $r->estado) => $r->total])
            ->all();
    }

    public static function departamentos($departamentos, int $empresa, string $desde, string $hasta): void
    {
        $rows = DB::table('asistencia_irregularidades as i')
            ->join('personal as p', 'p.id', '=', 'i.personal_id')
            ->where('i.empresa_id', $empresa)
            ->whereNotNull('i.asistencia_id')
            ->where('i.vigente', true)
            ->whereBetween('i.fecha', [$desde, $hasta])
            ->groupBy('p.departamento_id', 'i.tipo', 'i.estado')
            ->selectRaw('p.departamento_id,i.tipo,i.estado,count(*) as total')
            ->get()
            ->groupBy(fn ($r) => $r->departamento_id ?? 0);
        foreach ($departamentos as $d) {
            $d->clasificaciones = ($rows->get($d->id ?? 0) ?? collect())->mapWithKeys(fn ($r) => [self::etiqueta($r->tipo, $r->estado) => $r->total])->all();
        }
    }

    private static function ubicacionDetalle(array $s, string $tipo): string
    {
        $lado = $tipo === 'fuera_entrada' ? 'entrada' : 'salida';
        $distancia = $s['asistencia']['distancia_'.$lado.'_metros'] ?? null;
        $radio = $s['ubicacion'][$lado]['radio_metros'] ?? null;
        return 'Distancia: '.($distancia === null ? 'sin registro' : $distancia.' m')
            .' · Radio al registrar: '.($radio === null ? 'sin evidencia histórica' : $radio.' m');
    }

    public static function incidencias(int $empresa, string $desde, string $hasta, array $tipos, ?int $usuario = null): iterable
    {
        $permitido = self::autorizado($empresa, $usuario);
        $filas = self::query($empresa)
            ->whereBetween('i.fecha', [$desde, $hasta])
            ->whereIn('i.tipo', array_keys(array_intersect(self::FILTROS, $tipos)))
            ->select([
                'i.id',
                'i.empresa_id',
                'i.personal_id',
                'i.fecha',
                'i.tipo',
                'i.estado',
                'i.minutos',
                'i.snapshot',
                'i.revision',
                'j.motivo',
            ])->lazyById(200, 'i.id', 'id');
        foreach ($filas as $r) {
            $s = json_decode($r->revision ?? $r->snapshot, true);
            $d = $s['condiciones'];
            $detalle = match ($r->tipo) {
                'fuera_entrada', 'fuera_salida' => self::ubicacionDetalle($s, $r->tipo),
                'falta' => 'Sin entrada registrada.',
                'omision_salida' => 'Entrada '.substr($s['asistencia']['llegada'], 11, 5).' · Sin salida registrada.',
                'retardo' => 'Entrada '.substr($s['asistencia']['llegada'], 11, 5).' · '.$r->minutos.' min de retardo.',
                'salida_anticipada' => 'Salida '.substr($s['asistencia']['salida'], 11, 5).' · '.$r->minutos.' min de anticipación.',
            };
            yield self::resumen($r, $permitido) + [
                'employee_id' => $r->personal_id,
                'fecha' => $r->fecha,
                'empleado' => $d['empleado'],
                'codigo' => $d['codigo'],
                'tipo' => self::FILTROS[$r->tipo],
                'detalle' => substr($s['turno']['entrada'], 0, 5).'–'.substr($s['turno']['salida'], 0, 5).' · '.$detalle,
            ];
        }
    }
}
