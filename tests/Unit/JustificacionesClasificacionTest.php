<?php

namespace Tests\Unit;

use App\Services\Justificaciones\Clasificacion;
use PHPUnit\Framework\TestCase;

class JustificacionesClasificacionTest extends TestCase
{
    public function test_denominaciones_aprobadas(): void
    {
        foreach ([
            'falta' => ['Falta', 'Falta Justificada', 'Falta Injustificada'],
            'retardo' => ['Retardo', 'Retardo Justificado', 'Retardo Injustificado'],
            'salida_anticipada' => ['Salida Anticipada', 'Salida Anticipada Justificada', 'Salida Anticipada Injustificada'],
            'omision_salida' => ['Omisión de Salida', 'Omisión de Salida Justificada', 'Omisión de Salida Injustificada'],
        ] as $tipo => $etiquetas) {
            foreach (['pendiente', 'justificada', 'no_justificada'] as $i => $estado) {
                $this->assertSame($etiquetas[$i], Clasificacion::etiqueta($tipo, $estado));
            }
        }
    }
}
