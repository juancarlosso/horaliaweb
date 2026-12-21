<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ActivarCorteRangos extends Command
{
    protected $signature = 'horalia:activar-corte-rangos';
    protected $description = 'Fijar una sola vez el corte UTC de las irregularidades de ubicación';

    public function handle(): int
    {
        if (! DB::table('justificacion_control')->where('lista', true)->exists()) {
            $this->error('Inicializa primero la línea base de horarios.');
            return self::FAILURE;
        }
        DB::table('justificacion_corte_rangos')->insertOrIgnore([
            'id' => 1,
            'activacion_utc' => now('UTC')->format('Y-m-d H:i:s'),
        ]);
        $this->info('Corte UTC · '.DB::table('justificacion_corte_rangos')->where('id', 1)->value('activacion_utc'));
        return self::SUCCESS;
    }
}
