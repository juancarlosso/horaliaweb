<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empresa_documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('tipo', 80);
            $table->string('ruta_privada', 1024);
            $table->string('nombre_original');
            $table->foreignId('cargado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['empresa_id', 'tipo']);
        });

        Schema::table('puestos', function (Blueprint $table) {
            $table->string('descripcion_pdf_ruta', 1024)->nullable();
            $table->string('descripcion_pdf_nombre')->nullable();
        });

        Schema::table('personal_documentos', function (Blueprint $table) {
            $table->boolean('visible_para_empleado')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('personal_documentos', fn (Blueprint $table) => $table->dropColumn('visible_para_empleado'));
        Schema::table('puestos', fn (Blueprint $table) => $table->dropColumn(['descripcion_pdf_ruta', 'descripcion_pdf_nombre']));
        Schema::dropIfExists('empresa_documentos');
    }
};
