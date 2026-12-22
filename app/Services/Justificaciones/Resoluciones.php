<?php

namespace App\Services\Justificaciones;

use App\Models\User;
use App\Services\DocumentosPrivadosService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Resoluciones
{
    public function __construct(private DocumentosPrivadosService $archivos) {}

    public function guardar(User $actor, object $evento, string $accion, string $motivo, array $files, ?int $resolucion, ?object $companero = null): void
    {
        $docs = [];
        try {
            foreach ($files as $file) {
                $docs[] = $this->archivos->guardar("justificaciones/empresa-{$evento->empresa_id}/evento-{$evento->id}", $file, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
                    fn ($ruta, $nombre, $mime) => [
                        'ruta_privada' => $ruta,
                        'nombre_original' => $nombre,
                        'mime' => $mime,
                        'tamano' => $file->getSize(),
                        'user_id' => $actor->id,
                        'cargado_utc' => now('UTC'),
                    ]);
            }
            DB::transaction(function () use ($actor, $evento, $accion, $motivo, $docs, $resolucion, $companero) {
                if ($companero) {
                    if ($accion === 'revocar' || $evento->id == $companero->id) {
                        throw ValidationException::withMessages(['companero' => 'Selecciona dos eventos distintos.']);
                    }
                    $locked = DB::table('asistencia_irregularidades')->whereIn('id', [$evento->id, $companero->id])
                        ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    $a = $locked->get($evento->id);
                    $b = $locked->get($companero->id);
                    if (! $a || ! $b || $a->empresa_id != $b->empresa_id || $a->personal_id != $b->personal_id
                        || $a->fecha !== $b->fecha || $a->asistencia_id !== $b->asistencia_id
                        || ! $a->asistencia_id || collect([$a->tipo, $b->tipo])->sort()->values()->all() !== ['fuera_entrada', 'fuera_salida']
                        || ! $b->vigente || $b->estado !== 'pendiente' || $b->evidencia !== $companero->evidencia) {
                        throw ValidationException::withMessages(['companero' => 'Los eventos ya no se pueden resolver juntos.']);
                    }
                }
                foreach (array_filter([$evento, $companero]) as $seleccionado) {
                    $row = DB::table('asistencia_irregularidades')
                        ->where('empresa_id', $seleccionado->empresa_id)
                        ->where('id', $seleccionado->id)
                        ->lockForUpdate()
                        ->firstOrFail();
                    $perfil = (int) $actor->profile;
                    abort_unless($perfil === 1 || ($perfil === 2 && $actor->empresas()
                        ->whereKey($row->empresa_id)->wherePivot('control_total', true)->exists()), 403);
                    $revoca = $accion === 'revocar';
                    $transicionValida = $revoca ? $row->estado !== 'pendiente' : $row->estado === 'pendiente';
                    if (! $row->vigente || ! $transicionValida || $seleccionado->evidencia !== $row->evidencia) {
                        throw ValidationException::withMessages(['accion' => 'La irregularidad cambió. Consulta el detalle actualizado.']);
                    }
                    $now = now('UTC');
                    $ids = [];
                    if ($revoca) {
                        $id = DB::table('justificaciones')
                            ->where('empresa_id', $row->empresa_id)
                            ->where('irregularidad_id', $row->id)
                            ->where('efectiva_id', $row->id)
                            ->where('id', $resolucion)
                            ->lockForUpdate()->value('id');
                        if (! $id) {
                            throw ValidationException::withMessages(['accion' => 'La resolución ya no está vigente.']);
                        }
                        DB::table('justificaciones')
                            ->where('id', $id)
                            ->update(['efectiva_id' => null, 'revocada_por' => $actor->id, 'revocada_utc' => $now, 'motivo_revocacion' => $motivo]);
                        $nuevo = 'pendiente';
                    } else {
                        $nuevo = $accion;
                        $id = DB::table('justificaciones')->insertGetId([
                            'irregularidad_id' => $row->id,
                            'efectiva_id' => $row->id,
                            'empresa_id' => $row->empresa_id,
                            'resultado' => $nuevo,
                            'motivo' => $motivo,
                            'user_id' => $actor->id,
                            'resuelta_utc' => $now,
                        ]);
                        // Los metadatos de cada expediente apuntan al mismo archivo privado.
                        foreach ($docs as $doc) {
                            $ids[] = DB::table('justificacion_comprobantes')->insertGetId(['justificacion_id' => $id] + $doc);
                        }
                    }
                    DB::table('asistencia_irregularidades')->where('id', $row->id)->update(['estado' => $nuevo]);
                    DB::table('justificacion_historial')->insert([
                        'irregularidad_id' => $row->id,
                        'justificacion_id' => $id,
                        'accion' => $revoca ? 'revocada' : 'resuelta',
                        'anterior' => $row->estado,
                        'nuevo' => $nuevo,
                        'user_id' => $actor->id,
                        'motivo' => $motivo,
                        'fecha_utc' => $now,
                        'datos' => json_encode(['comprobantes' => $ids]),
                    ]);
                }
            });
        } catch (\Throwable $error) {
            foreach ($docs as $doc) {
                $this->archivos->retirar($doc['ruta_privada']);
            }
            throw $error;
        }
    }
}
