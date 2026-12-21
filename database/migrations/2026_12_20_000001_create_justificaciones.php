<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->crearTabla('justificacion_control', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->dateTime('activacion_utc');
            $t->dateTime('cursor_marcas');
            $t->boolean('lista')->default(false);
        });
        $this->crearTabla('justificacion_ejecuciones', function (Blueprint $t) {
            $t->id();
            $t->dateTime('inicio_utc');
            $t->dateTime('fin_utc')->nullable();
            $t->string('estado');
            $t->json('metricas')->nullable();
        });
        $this->crearTabla('horario_versiones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id');
            $t->unsignedBigInteger('personal_id');
            $t->dateTime('desde_utc', 6);
            $t->dateTime('hasta_utc', 6)->nullable();
            $t->dateTime('proxima_utc')->nullable()->index();
            $t->string('zona', 80);
            $t->json('condiciones');
            $t->string('origen');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('personal_vigente')->nullable()->unique();
            $t->index(['personal_id', 'desde_utc']);
        });
        $this->crearTabla('justificacion_jornadas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('version_id')->constrained('horario_versiones');
            $t->unsignedBigInteger('empresa_id');
            $t->unsignedBigInteger('personal_id');
            $t->date('fecha');
            $t->dateTime('cierre_utc');
            $t->dateTime('evaluar_utc')->nullable();
            $t->unsignedInteger('intentos')->default(0);
            $t->unique(['personal_id', 'fecha']);
            $t->index(['evaluar_utc', 'id']);
            $t->index(['fecha', 'empresa_id']);
        });
        $this->crearTabla('asistencia_irregularidades', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id');
            $t->unsignedBigInteger('personal_id');
            $t->unsignedBigInteger('centro_id');
            $t->unsignedBigInteger('departamento_id')->nullable();
            $t->unsignedBigInteger('asistencia_id')->nullable()->index();
            $t->date('fecha');
            $t->string('tipo', 32);
            $t->unsignedInteger('minutos')->nullable();
            $t->string('estado', 24)->default('pendiente');
            $t->boolean('vigente')->default(true);
            $t->json('snapshot');
            $t->json('revision')->nullable();
            $t->string('evidencia', 64);
            $t->dateTime('detectada_utc');
            $t->dateTime('invalidada_utc')->nullable();
            $t->string('causa')->nullable();
            $t->unique(['empresa_id', 'personal_id', 'fecha', 'tipo'], 'irregularidad_unica');
            $t->index(['empresa_id', 'vigente', 'fecha', 'id'], 'irregularidad_periodo');
            $t->index(['empresa_id', 'vigente', 'estado', 'fecha'], 'irregularidad_estado');
        });
        $this->crearTabla('justificaciones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('irregularidad_id')->constrained('asistencia_irregularidades');
            $t->unsignedBigInteger('efectiva_id')->nullable()->unique();
            $t->unsignedBigInteger('empresa_id');
            $t->string('resultado', 24);
            $t->text('motivo');
            $t->unsignedBigInteger('user_id');
            $t->dateTime('resuelta_utc');
            $t->unsignedBigInteger('revocada_por')->nullable();
            $t->dateTime('revocada_utc')->nullable();
            $t->text('motivo_revocacion')->nullable();
        });
        $this->crearTabla('justificacion_comprobantes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('justificacion_id')->constrained('justificaciones');
            $t->text('ruta_privada');
            $t->string('nombre_original');
            $t->string('mime');
            $t->unsignedBigInteger('tamano');
            $t->unsignedBigInteger('user_id');
            $t->dateTime('cargado_utc');
        });
        $this->crearTabla('justificacion_historial', function (Blueprint $t) {
            $t->id();
            $t->foreignId('irregularidad_id')->constrained('asistencia_irregularidades');
            $t->foreignId('justificacion_id')->nullable()->constrained('justificaciones');
            $t->string('accion');
            $t->string('anterior')->nullable();
            $t->string('nuevo');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->text('motivo');
            $t->dateTime('fecha_utc');
            $t->json('datos');
            $t->index(['irregularidad_id', 'id']);
        });
        $indice = collect(Schema::getIndexes('asistencias'))->firstWhere('name', 'marcas_actualizadas');
        if (! $indice) {
            Schema::table('asistencias', fn (Blueprint $t) => $t->index(['updated_at', 'id'], 'marcas_actualizadas'));
        } elseif ($indice['columns'] !== ['updated_at', 'id']) {
            throw new RuntimeException('El índice marcas_actualizadas tiene columnas distintas.');
        }
    }

    // MariaDB confirma cada sentencia DDL antes de que Laravel registre la migración.
    private function crearTabla(string $tabla, Closure $definir): void
    {
        if (! Schema::hasTable($tabla)) {
            Schema::create($tabla, $definir);

            return;
        }

        $plano = new Blueprint(DB::connection(), $tabla);
        $plano->create();
        $definir($plano);
        $plano->toSql(); // Incluye los índices declarados en las columnas.
        if (array_map(fn ($columna) => $columna->name, $plano->getColumns()) !== Schema::getColumnListing($tabla)) {
            throw new RuntimeException("Revisar columnas de {$tabla} antes de reanudar.");
        }

        $indices = collect(Schema::getIndexes($tabla));
        $foraneas = collect(Schema::getForeignKeys($tabla));
        foreach ($plano->getCommands() as $orden) {
            $valida = match ($orden->name) {
                'primary', 'unique', 'index' => $indices->contains(fn ($i) => $i['columns'] === $orden->columns
                    && ($orden->name !== 'unique' || $i['unique'])
                    && ($orden->name !== 'primary' || $i['primary'])),
                'foreign' => $foraneas->contains(fn ($f) => $f['columns'] === $orden->columns
                    && $f['foreign_table'] === $orden->on && $f['foreign_columns'] === (array) $orden->references),
                default => true,
            };
            if (! $valida) {
                throw new RuntimeException("Revisar {$orden->name} en {$tabla} antes de reanudar.");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('justificacion_control')->exists()) {
            throw new RuntimeException('Conserve el historial. Desactive el cron y revierta únicamente el código.');
        }
        Schema::table('asistencias', fn (Blueprint $t) => $t->dropIndex('marcas_actualizadas'));
        foreach (['justificacion_historial', 'justificacion_comprobantes', 'justificaciones', 'asistencia_irregularidades', 'justificacion_jornadas', 'horario_versiones', 'justificacion_ejecuciones', 'justificacion_control'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
