<?php

namespace App\Http\Middleware;

use App\Services\CapacidadApp;
use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;
use function Illuminate\Support\defer;

final class MedirCapacidadApp extends ThrottleRequests
{
    private array $picos = [];

    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        $this->picos = [];
        $respuesta = parent::handle($request, $next, $maxAttempts);
        if ($grupo = CapacidadApp::grupo($request)) {
            $picos = $this->picos;
            defer(static fn () => app(CapacidadApp::class)->observar($grupo, $picos))->always();
        }

        return $respuesta;
    }

    protected function addHeaders(Response $response, $maxAttempts, $remainingAttempts, $retryAfter = null)
    {
        // Laravel calcula estos valores para la sesión (o la IP de login) real.
        // Tomarlos antes de combinar cabeceras evita confundir el presupuesto de PIN incorrectos con la capacidad.
        $periodo = match ($maxAttempts) {
            CapacidadApp::MINUTO => 'minuto',
            CapacidadApp::HORA => 'hora',
            default => null,
        };
        if ($periodo) {
            $this->picos[$periodo] = max(0, $maxAttempts - $remainingAttempts);
        }

        return parent::addHeaders($response, $maxAttempts, $remainingAttempts, $retryAfter);
    }
}
