<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('justificacion_corte_rangos', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->dateTime('activacion_utc');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('justificacion_corte_rangos')->exists()) {
            throw new RuntimeException('Conserve el corte de ubicación y su historial.');
        }
        Schema::dropIfExists('justificacion_corte_rangos');
    }
};
