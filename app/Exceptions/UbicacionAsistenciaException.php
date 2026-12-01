<?php

namespace App\Exceptions;

use RuntimeException;

class UbicacionAsistenciaException extends RuntimeException
{
    public const UBICACION = 'ubicacion';
    public const CENTRO = 'centro';
    public const RANGO = 'rango';

    public static function alerta(string $motivo, ?float $distancia = null, ?int $limite = null, ?array $coordenadas = null): array
    {
        return match ($motivo) {
            self::CENTRO => [
                'title' => 'No pudimos validar tu centro de trabajo',
                'text' => 'Comunícate con el administrador de tu empresa para revisar la configuración del centro de trabajo.',
            ],
            self::RANGO => [
                'title' => 'Estás fuera del rango permitido',
                'text' => 'Para registrar tu asistencia, debes encontrarte dentro del rango autorizado de tu centro de trabajo. Acércate y vuelve a intentarlo.'
                    .' Distancia actual: '.number_format($distancia, 0).' m. Distancia máxima: '.number_format($limite, 0).' m.',
                'coordenadas' => $coordenadas,
            ],
            default => [
                'title' => 'No pudimos validar tu ubicación',
                'text' => 'Verifica que los servicios de ubicación estén activados y que Horalia tenga los permisos necesarios. Vuelve a intentarlo.',
            ],
        };
    }

    public function __construct(public readonly array $alerta)
    {
        parent::__construct($alerta['title']);
    }
}
