<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class RevisarRangosJustificaciones extends Command
{
    protected $signature = 'horalia:revisar-rangos-justificaciones';
    protected $description = 'Comando retirado de revisión histórica de ubicación';

    public function handle(): int
    {
        $this->error('Revisión histórica deshabilitada. Usa horalia:activar-corte-rangos para activar la detección futura.');
        return self::FAILURE;
    }
}
