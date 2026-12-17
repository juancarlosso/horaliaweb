<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class CapacidadApp
{
    public const MINUTO = 60;

    public const HORA = 600;

    public const AVISO = 80;

    private const GRUPOS = [
        'asistencia-pin' => 'Validar PIN de asistencia',
        'asistencia-registro' => 'Registrar asistencia',
        'pausa-pin' => 'Validar PIN de pausas',
        'pausa-registro' => 'Iniciar o terminar pausa',
        'login' => 'Iniciar sesión en la app',
    ];

    public static function grupo(Request $request): ?string
    {
        return match ($request->route()?->getName()) {
            'api.app.attendance.verify-pin' => 'asistencia-pin',
            'api.app.attendance.mark' => 'asistencia-registro',
            'api.app.pauses.verify-pin' => 'pausa-pin',
            'api.app.pauses.start', 'api.app.pauses.finish' => 'pausa-registro',
            'api.app.login' => 'login',
            default => null,
        };
    }

    public function observar(string $grupo, array $observacion): void
    {
        if (!$observacion) {
            return;
        }

        try {
            $clave = $this->clave($grupo).':picos';
            $actual = Cache::get($clave, []);
            if (!$this->sube($observacion, $actual)) {
                return;
            }

            // Al terminar la respuesta, serializa las actualizaciones de un nuevo pico.
            Cache::lock($clave.':lock', 3)->betweenBlockedAttemptsSleepFor(5)->block(1, function () use ($clave, $observacion) {
                $actual = Cache::get($clave, []);
                if ($this->sube($observacion, $actual)) {
                    foreach ($observacion as $periodo => $valor) {
                        $actual[$periodo] = max($valor, $actual[$periodo] ?? 0);
                    }
                    Cache::put($clave, $actual, now()->addDays(2));
                }
            });
        } catch (Throwable) {
            // La medición no forma parte de la transacción de asistencia.
        }
    }

    public function bloqueo(Request $request, string $tipo): void
    {
        if (!($grupo = self::grupo($request))) {
            return;
        }
        try {
            $clave = $this->clave($grupo).':'.$tipo;
            Cache::add($clave, 0, now()->addDays(2));
            Cache::increment($clave);
        } catch (Throwable) {
            // El límite real sigue activo aunque falle el indicador.
        }
    }

    public function resumenHoy(): ?array
    {
        try {
            $rows = [];
            $claves = [];
            foreach (array_keys(self::GRUPOS) as $grupo) {
                foreach (['picos', 'capacidad', 'proteccion'] as $sufijo) {
                    $claves[] = $this->clave($grupo).':'.$sufijo;
                }
            }
            $datos = Cache::many($claves);
            foreach (self::GRUPOS as $grupo => $nombre) {
                $clave = $this->clave($grupo);
                $picos = $datos[$clave.':picos'] ?? [];
                $capacidad = (int) ($datos[$clave.':capacidad'] ?? 0);
                $proteccion = (int) ($datos[$clave.':proteccion'] ?? 0);
                $minuto = $picos['minuto'] ?? null;
                $hora = $picos['hora'] ?? null;
                $uso = max(($minuto ?? 0) / self::MINUTO, ($hora ?? 0) / self::HORA);
                $estado = match (true) {
                    $capacidad > 0 || $uso >= 1 => 'limite',
                    $uso >= self::AVISO / 100 => 'cerca',
                    $minuto === null && $hora === null => 'sin-datos',
                    default => 'normal',
                };
                $rows[] = compact('grupo', 'nombre', 'minuto', 'hora', 'capacidad', 'proteccion', 'estado');
            }

            return $rows;
        } catch (Throwable) {
            return null;
        }
    }

    private function clave(string $grupo): string
    {
        return 'horalia:capacidad-app:v1:'.now()->toDateString().':'.$grupo;
    }

    private function sube(array $observacion, array $actual): bool
    {
        foreach ($observacion as $periodo => $valor) {
            if ($valor > ($actual[$periodo] ?? 0)) {
                return true;
            }
        }

        return false;
    }
}
