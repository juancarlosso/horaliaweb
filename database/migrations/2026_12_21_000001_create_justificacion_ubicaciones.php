<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('justificacion_ubicaciones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('asistencia_id');
            $t->string('tipo', 8);
            $t->unsignedInteger('radio_metros')->nullable();
            $t->dateTime('capturada_utc');
            $t->unique(['asistencia_id', 'tipo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('justificacion_ubicaciones');
    }
};
