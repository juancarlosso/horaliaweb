<?php

namespace Tests\Feature;

use App\Jobs\GenerarReporte;
use App\Models\Asistencia;
use App\Models\Centro;
use App\Models\Empresa;
use App\Models\FestivoOficial;
use App\Models\HorarioEmpresa;
use App\Models\Personal;
use App\Models\ReporteGenerado;
use App\Models\User;
use App\Services\AltaPersonal;
use App\Services\DocumentosPrivadosService;
use App\Services\IncapacidadesService;
use App\Services\Justificaciones\Detector;
use App\Services\Justificaciones\Vigencias;
use App\Services\RegistroAsistenciaService;
use App\Services\ReporteIncidenciasService;
use App\Services\VacacionesService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class JustificacionesTest extends TestCase
{
    use RefreshDatabase;

    private function fecha(string $fecha)
    {
        $this->travelTo(Carbon::parse("2026-12-$fecha", 'America/Mexico_City'));
    }

    private function base($entrada = '09:00', $salida = '18:00')
    {
        $_SERVER['HTTP_HOST'] = 'localhost';
        $this->fecha('21 07:00');
        [$e,$p] = $this->employee('1@2');
        foreach ([1, 2] as $dia) {
            $p->horarios()->create(compact('dia', 'entrada', 'salida'));
        }
        $user = User::factory()->create(['profile' => 2]);
        $user->empresas()->attach($e->id, ['control_total' => true]);
        $this->actingAs($user);
        $this->artisan('horalia:detectar-irregularidades --activar')->assertSuccessful();

        return [$e, $p, $user];
    }

    private function cron()
    {
        $this->artisan('horalia:detectar-irregularidades')->assertSuccessful();
    }

    public function test_cierre_y_cobertura(): void
    {
        [$e,$p,$u] = $this->base();
        $this->fecha('21 18:59');
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 0);
        $this->fecha('21 19:00');
        $this->cron();
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 1);
        $this->assertDatabaseHas('asistencia_irregularidades', ['tipo' => 'falta']);
        $i = app(IncapacidadesService::class)->register(['empresa_id' => $e->id, 'personal_id' => $p->id, 'fecha_inicio' => '2026-12-21', 'fecha_fin' => '2026-12-21', 'motivo' => 'Maternidad'], $u->id);
        $this->cron();
        $this->assertDatabaseHas('asistencia_irregularidades', ['vigente' => 0]);
        $i->update(['estado' => 'cancelada']);
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 1);
        $this->assertDatabaseHas('asistencia_irregularidades', ['vigente' => 1]);
        $this->assertDatabaseCount('justificacion_historial', 3);
    }

    public function test_nocturna_y_omision_sin_alterar_evidencia(): void
    {
        [$e,$p] = $this->base('22:00', '06:00');
        $this->fecha('21 22:21');
        $a = Asistencia::create(['empresa_id' => $e->id, 'personal_id' => $p->id, 'fecha' => '2026-12-21', 'llegada' => now(), 'minutos_tarde' => 11]);
        $a->pausas()->create(['inicio' => now(), 'inicio_utc' => now('UTC'), 'tipo' => 'comida']);
        $this->fecha('22 00:00');
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 1);
        $this->assertDatabaseHas('asistencia_irregularidades', ['tipo' => 'retardo', 'minutos' => 11]);
        $p->centro->update(['timezone' => 'America/Tijuana']);
        $e->update(['minutos_tolerancia_entrada' => 50]);
        $this->fecha('22 06:59');
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 1);
        $this->fecha('22 07:00');
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 2);
        $this->assertDatabaseHas('asistencia_irregularidades', ['tipo' => 'omision_salida']);
        $this->assertDatabaseMissing('asistencia_irregularidades', ['tipo' => 'falta']);
        $this->assertSame(10, json_decode(DB::table('asistencia_irregularidades')->where('tipo', 'omision_salida')->value('snapshot'), true)['condiciones']['tolerancia']);
        $this->assertNull($a->fresh()->tiempoProductivoMinutos());
        $a->pausas()->first()->update(['fin' => now(), 'fin_utc' => now('UTC')]);
        $a->update(['salida' => now()]);
        $this->cron();
        $this->assertDatabaseHas('asistencia_irregularidades', ['tipo' => 'omision_salida', 'vigente' => false]);
    }

    public function test_filtros_y_desglose_de_vigentes_en_el_listado(): void
    {
        [$empresa, $persona] = $this->base();
        $this->fecha('22 19:01');
        $this->cron();
        $id = DB::table('asistencia_irregularidades')->where('fecha', '2026-12-21')->value('id');
        $this->post(route('justificaciones.resolver', $id), ['accion' => 'justificada', 'motivo' => 'Permiso'])->assertSessionHasNoErrors();

        $url = route('justificaciones.index');
        $this->get($url)->assertOk()
            ->assertSee('2026-12-01')->assertSee('2026-12-22')
            ->assertViewHas('eventos', fn ($rows) => $rows->total() === 1 && $rows->first()->estado === 'pendiente')
            ->assertViewHas('totales', fn ($counts) => $counts['pendiente'] === 1 && $counts['justificada'] === 1);
        $this->get($url.'?estado=&personal_id='.$persona->id.'&empresa_id='.$empresa->id)
            ->assertOk()->assertViewHas('eventos', fn ($rows) => $rows->total() === 2);
        $this->get($url.'?estado=justificada&desde=2026-12-22')
            ->assertOk()->assertViewHas('eventos', fn ($rows) => $rows->total() === 0)
            ->assertViewHas('totales', fn ($counts) => $counts->sum() === 1 && $counts['pendiente'] === 1);
        $this->get($url.'?tipo=retardo')->assertOk()->assertViewHas('totales', fn ($counts) => $counts->sum() === 0);
    }

    public function test_administracion_y_archivos(): void
    {
        Storage::fake('wasabi');
        [$e,$p,$admin] = $this->base();
        $this->fecha('21 19:02');
        $this->cron();
        $id = DB::table('asistencia_irregularidades')->value('id');
        $url = route('justificaciones.show', $id);
        $this->get(route('justificaciones.index', ['empleado' => 'Colab']))->assertOk()->assertSee('Colaborador');
        $this->get($url)->assertOk()->assertSee('Justificar');
        $ok = ['accion' => 'justificada', 'motivo' => 'Comisión externa'];
        foreach (['justificada', 'no_justificada', 'revocar'] as $accion) {
            $this->post($url, ['accion' => $accion, 'motivo' => '  '])->assertSessionHasErrors('motivo');
        }
        $pdf = fn () => UploadedFile::fake()->createWithContent('archivo.pdf', "%PDF-1.4\n%%EOF");
        $this->post($url, $ok + ['comprobantes' => [$pdf(), $pdf(), $pdf(), $pdf()]])->assertSessionHasErrors('comprobantes');
        $this->post($url, $ok + ['comprobantes' => [$pdf(), $pdf(), $pdf()]])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('justificacion_comprobantes', 3);
        $this->get($url)->assertOk()->assertSee('Comisión externa');
        $file = route('justificaciones.archivo', [$id, DB::table('justificacion_comprobantes')->value('id')]);
        $this->get($file)->assertOk();
        $this->post($url, $ok)->assertSessionHasErrors('accion');
        $this->post($url, ['accion' => 'revocar', 'motivo' => 'Cambio', 'resolucion_id' => DB::table('justificaciones')->value('id')])->assertSessionHasNoErrors();
        $this->get($file)->assertOk();
        $this->post($url, ['accion' => 'no_justificada', 'motivo' => 'Sin evidencia'])->assertSessionHasNoErrors();
        $this->post($url, ['accion' => 'revocar', 'motivo' => 'Revisar', 'resolucion_id' => DB::table('justificaciones')->max('id')])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('asistencia_irregularidades', ['estado' => 'pendiente']);
        $this->assertDatabaseCount('justificacion_historial', 5);
        $this->assertDatabaseCount('asistencias', 0);
        foreach ([3, 2] as $profile) {
            $user = User::factory()->create(compact('profile'));
            if ($profile === 2) {
                [$other] = $this->employee('1');
                $user->empresas()->attach($other->id, ['control_total' => true]);
            }
            $this->actingAs($user);
            foreach ([$url, $file] as $link) {
                $this->get($link)->assertStatus($profile === 2 ? 404 : 403);
            }
            $this->post($url, $ok)->assertStatus($profile === 2 ? 404 : 403);
        }
    }

    public function test_permisos_de_perfil_uno_y_control_total_por_empresa(): void
    {
        Storage::fake('wasabi');
        [$empresa] = $this->base();
        [$otra] = $this->employee('1@2');
        $this->fecha('21 19:02');
        $this->cron();
        $evento = DB::table('asistencia_irregularidades')->where('empresa_id', $empresa->id)->value('id');
        $this->assertNotNull($evento);
        $url = route('justificaciones.show', $evento);
        $indice = route('justificaciones.index');

        $super = User::factory()->create(['profile' => 1]);
        $this->actingAs($super);
        $this->assertArrayHasKey('justificaciones', \App\Http\Controllers\DashboardController::navigation());
        $this->get($indice)->assertOk()->assertViewHas('empresas', fn ($empresas) =>
            $empresas->pluck('id')->contains($empresa->id) && $empresas->pluck('id')->contains($otra->id));
        $this->get($url)->assertOk()->assertSee('Justificar')->assertSee('Historial');
        $pdf = UploadedFile::fake()->createWithContent('archivo.pdf', "%PDF-1.4\n%%EOF");
        $this->post($url, ['accion' => 'justificada', 'motivo' => 'Permiso', 'comprobantes' => [$pdf]])
            ->assertSessionHasNoErrors();
        $resolucion = DB::table('justificaciones')->where('irregularidad_id', $evento)->value('id');
        $archivo = DB::table('justificacion_comprobantes')->where('justificacion_id', $resolucion)->value('id');
        $this->assertNotNull($archivo);
        $file = route('justificaciones.archivo', [$evento, $archivo]);
        $this->get($url)->assertOk()->assertSee('Permiso')->assertSee('Revocar resolución');
        $this->get($file)->assertOk()->assertDownload('archivo.pdf');
        $this->post($url, ['accion' => 'revocar', 'motivo' => 'Revisión', 'resolucion_id' => $resolucion])
            ->assertSessionHasNoErrors();
        $this->post($url, ['accion' => 'no_justificada', 'motivo' => 'Sin evidencia'])->assertSessionHasNoErrors();

        $limitado = User::factory()->create(['profile' => 2]);
        $limitado->empresas()->attach($empresa->id, ['control_total' => false]);
        $limitado->empresas()->attach($otra->id, ['control_total' => true]);
        $this->actingAs($limitado);
        $this->assertArrayHasKey('justificaciones', \App\Http\Controllers\DashboardController::navigation());
        $this->get($indice)->assertOk()->assertViewHas('empresas', fn ($empresas) =>
            $empresas->count() === 1 && (int) $empresas->first()->id === (int) $otra->id);
        $this->get($url)->assertNotFound();
        $this->get($file)->assertNotFound();
        $this->post($url, ['accion' => 'revocar', 'motivo' => 'Cambio'])->assertNotFound();

        foreach ([2, 3] as $perfil) {
            $sinAcceso = User::factory()->create(['profile' => $perfil]);
            $sinAcceso->empresas()->attach($empresa->id, ['control_total' => false]);
            $this->actingAs($sinAcceso);
            $this->assertArrayNotHasKey('justificaciones', \App\Http\Controllers\DashboardController::navigation());
            $this->get($indice)->assertForbidden();
            $this->get($url)->assertForbidden();
            $this->get($file)->assertForbidden();
            $this->post($url, ['accion' => 'justificada', 'motivo' => 'Prueba'])->assertForbidden();
        }
    }

    private function reporte($tipo, $empresa, $user)
    {
        $r = ReporteGenerado::create(['tipo' => $tipo, 'user_id' => $user->id, 'empresa_id' => $empresa->id, 'desde' => '2026-12-21', 'hasta' => '2026-12-21', 'estado' => 'pendiente', 'filtros' => ['tipos' => ReporteIncidenciasService::TYPES]]);
        app()->call([new GenerarReporte($r->id), 'handle']);

        return $r->fresh();
    }

    public function test_reportes_y_revocacion(): void
    {
        [$e,$p,$u] = $this->base();
        $this->fecha('21 17:30');
        $a = Asistencia::create(['empresa_id' => $e->id, 'personal_id' => $p->id, 'fecha' => '2026-12-21', 'llegada' => '2026-12-21 09:35', 'salida' => now(), 'minutos_tarde' => 25, 'minutos_salida_temprano' => 30]);
        $before = $a->fresh()->getAttributes();
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 2);
        $this->fecha('22 10:00');
        $url = route('justificaciones.show', DB::table('asistencia_irregularidades')->where('tipo', 'retardo')->value('id'));
        $prev = $this->reporte('incidencias', $e, $u);
        $this->post($url, ['accion' => 'justificada', 'motivo' => 'Traslado de trabajo'])->assertSessionHasNoErrors();
        $this->cron();
        $this->get(route('reportes.generados.show', $prev))->assertOk()->assertDontSee('Retardo Justificado');
        $this->get(route('reportes.incidencias', ['empresa_id' => $e->id, 'desde' => '2026-12-21', 'hasta' => '2026-12-21', 'tipos' => ['retardos']]))->assertOk()->assertSee('Retardo Justificado')->assertSee('Traslado de trabajo');
        foreach (['general', 'incidencias', 'departamento'] as $tipo) {
            $r = $this->reporte($tipo, $e, $u);
            $this->assertSame($tipo === 'incidencias' ? 2 : 1, $r->resultado()->count());
            $this->get(route('reportes.generados.show', $r))->assertOk()->assertSee('Retardo Justificado')->assertSee('Salida Anticipada');
            $download = $this->get(route('reportes.generados.download', $r))->assertDownload();
            $zip = new \ZipArchive;
            $path = $download->baseResponse->getFile()->getPathname();
            $zip->open($path);
            $xml = $zip->getFromName('xl/worksheets/sheet'.($tipo === 'departamento' ? 2 : 1).'.xml');
            $zip->close();
            unlink($path);
            $this->assertStringContainsString('Traslado de trabajo', $xml);
        }
        $this->post($url, ['accion' => 'revocar', 'motivo' => 'Revisión', 'resolucion_id' => DB::table('justificaciones')->value('id')])->assertSessionHasNoErrors();
        $this->get(route('reportes.generados.show', $this->reporte('incidencias', $e, $u)))->assertOk()->assertDontSee('Traslado de trabajo');
        $this->assertEquals($before, $a->fresh()->getAttributes());
    }

    public function test_festivo_descanso_vacacion_y_salida_aislada(): void
    {
        [$e,$p,$admin] = $this->base();
        $this->fecha('21 19:01');
        $f = FestivoOficial::create(['fecha' => '2026-12-21', 'conmemoracion' => 'Festivo']);
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 0);
        $f->delete();
        $v = app(VacacionesService::class)->register(['empresa_id' => $e->id, 'personal_id' => $p->id, 'autorizado_por_personal_id' => $p->id, 'fecha_inicio' => '2026-12-21', 'fecha_fin' => '2026-12-21'], $admin->id);
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 0);
        $v->update(['estado' => 'cancelado']);
        $this->cron();
        $this->assertDatabaseHas('asistencia_irregularidades', ['fecha' => '2026-12-21', 'tipo' => 'falta']);
        $this->fecha('22 19:00');
        Asistencia::create(['empresa_id' => $e->id, 'personal_id' => $p->id, 'fecha' => '2026-12-22', 'salida' => now()]);
        $this->fecha('23 20:00');
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 1);
    }

    public function test_corte_alta_baja_y_festivo_obligatorio(): void
    {
        [$e,$p] = $this->base();
        $this->artisan('horalia:detectar-irregularidades --activar')->assertSuccessful();
        $this->assertDatabaseCount('horario_versiones', 1);
        $this->fecha('21 08:00');
        $p->horarios()->update(['trabaja_festivos' => true]);
        app(Vigencias::class)->persona($p->id, 'edicion');
        FestivoOficial::create(['fecha' => '2026-12-21', 'conmemoracion' => 'Prueba']);
        $this->fecha('21 19:00');
        $this->cron();
        $this->assertDatabaseHas('asistencia_irregularidades', ['tipo' => 'falta', 'fecha' => '2026-12-21']);
        $p->update(['activo' => false, 'fecha_baja' => now()]);
        app(Vigencias::class)->persona($p->id, 'baja');
        $this->fecha('22 20:00');
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 1);
        $this->assertDatabaseMissing('justificacion_jornadas', ['fecha' => '2026-12-22']);
    }

    public function test_fallo_diferido_y_recuperacion_sin_solape(): void
    {
        [$e,$p] = $this->base();
        $this->fecha('21 09:31');
        $this->mock(Detector::class)->shouldReceive('marca')->once()->andThrow(new \RuntimeException('Falla controlada'));
        $this->assertSame('entrada', app(RegistroAsistenciaService::class)->register($p, '127.0.0.1'));
        app(DeferredCallbackCollection::class)->invoke();
        $this->app->forgetInstance(Detector::class);
        $this->assertDatabaseCount('asistencias', 1);
        $this->assertDatabaseCount('asistencia_irregularidades', 0);
        $lock = Cache::lock('horalia.justificaciones', 1800);
        $lock->get();
        $this->cron();
        $this->assertDatabaseCount('asistencia_irregularidades', 0);
        $lock->release();
        $this->cron();
        $this->assertDatabaseHas('asistencia_irregularidades', ['tipo' => 'retardo', 'minutos' => 21]);
        $this->fecha('21 17:35');
        $this->assertSame('salida', app(RegistroAsistenciaService::class)->register($p, '127.0.0.1'));
        app(DeferredCallbackCollection::class)->invoke();
        $this->assertDatabaseHas('asistencia_irregularidades', ['tipo' => 'salida_anticipada', 'minutos' => 25]);
    }

    public function test_reactivacion_y_ausencia_justificada_sin_checadas(): void
    {
        [$e,$p,$u] = $this->base();
        $this->fecha('21 19:01');
        $this->cron();
        $original = DB::table('asistencia_irregularidades')->first();
        $url = route('justificaciones.show', $original->id);
        $this->post($url, ['accion' => 'justificada', 'motivo' => 'Razón privada'])->assertSessionHasNoErrors();
        $f = FestivoOficial::create(['fecha' => '2026-12-21', 'conmemoracion' => 'Prueba']);
        $this->cron();
        $this->get($url)->assertOk()->assertSee('Invalidada');
        $this->post($url, ['accion' => 'revocar', 'resolucion_id' => 1, 'motivo' => 'Cambio'])->assertSessionHasErrors('accion');
        $this->fecha('22 08:00');
        $this->assertSame(0, $this->reporte('incidencias', $e, $u)->resultado()->count());
        $f->delete();
        $this->cron();
        $this->assertDatabaseHas('asistencia_irregularidades', ['id' => $original->id, 'estado' => 'justificada', 'vigente' => 1, 'snapshot' => $original->snapshot]);
        $this->assertSame(0, $this->reporte('general', $e, $u)->resultado()->count());
        $this->assertSame(0, $this->reporte('departamento', $e, $u)->resultado()->count());
        $this->get(route('reportes.generados.show', $this->reporte('incidencias', $e, $u)))->assertSee('Falta Justificada')->assertSee('Razón privada');
        $super = User::factory()->create(['profile' => 1]);
        $this->actingAs($super);
        $this->get(route('reportes.generados.show', $this->reporte('incidencias', $e, $super)))->assertOk()->assertSee('Falta Justificada')->assertDontSee('Razón privada');
    }

    public function test_documentos_invalidos_y_reversion_de_carga_parcial(): void
    {
        $disk = Storage::fake('wasabi');
        $this->base();
        $this->fecha('21 19:00');
        $this->cron();
        $url = route('justificaciones.show', DB::table('asistencia_irregularidades')->value('id'));
        $ok = ['accion' => 'justificada', 'motivo' => 'Justificación'];
        $this->post($url, $ok + ['comprobantes' => [UploadedFile::fake()->create('n.txt', 1, 'text/plain')]])->assertSessionHasErrors('comprobantes.0');
        $this->post($url, $ok + ['comprobantes' => [UploadedFile::fake()->create('n.pdf', config('filesystems.personal_document_max_kb') + 1, 'application/pdf')]])->assertSessionHasErrors('comprobantes.0');
        $pdf = fn () => UploadedFile::fake()->createWithContent('archivo.pdf', "%PDF-1.4\n%%EOF");
        $this->partialMock(DocumentosPrivadosService::class, function ($mock) {
            $mock->shouldReceive('guardar')->once()->ordered()->passthru();
            $mock->shouldReceive('guardar')->once()->ordered()->andThrow(ValidationException::withMessages(['archivo' => 'Carga interrumpida']));
        });
        $this->post($url, $ok + ['comprobantes' => [$pdf(), $pdf()]])->assertSessionHasErrors('archivo');
        $this->assertEmpty($disk->allFiles());
        $this->assertDatabaseCount('justificaciones', 0);
        $this->app->forgetInstance(DocumentosPrivadosService::class);
        $this->post($url, $ok + ['comprobantes' => [$pdf()]])->assertSessionHasNoErrors();
        $this->assertCount(1, $disk->allFiles());
    }

    public function test_medicion_por_lotes_y_coste_de_entrada(): void
    {
        $_SERVER['HTTP_HOST'] = 'localhost';
        $this->fecha('21 07:00');
        [$e,$p] = $this->employee('1@2');
        $p->update(['pin' => '99999']);
        foreach (array_chunk(range(10001, 11000), 100) as $chunk) {
            DB::table('personal')->insert(array_map(fn ($n) => ['id' => $n, 'nombre' => 'Persona '.$n, 'activo' => true, 'empresa_id' => $e->id, 'centro_id' => $p->centro_id, 'laborados' => '1@2', 'pin' => (string) $n], $chunk));
            foreach ([1, 2] as $dia) {
                DB::table('horarios')->insert(array_map(fn ($n) => ['personal_id' => $n, 'dia' => $dia, 'entrada' => '09:00', 'salida' => '18:00'], $chunk));
            }
        }
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $medir = function ($nombre, $accion) use (&$queries) {
            $queries = 0;
            $start = hrtime(true);
            $accion();
            $ms = (hrtime(true) - $start) / 1e6;
            if (getenv('HORALIA_BENCH')) {
                fwrite(STDERR, sprintf("%s %.2f ms %d consultas %.1f MiB\n", $nombre, $ms, $queries, memory_get_peak_usage(true) / 1048576));
            }
        };
        $medir('Activación', fn () => $this->artisan('horalia:detectar-irregularidades --activar')->assertSuccessful());
        $this->fecha('21 09:20');
        $service = app(RegistroAsistenciaService::class);
        $ids = Personal::whereBetween('id', [10001, 10200])->get();
        $sin = [];
        $con = [];
        foreach ($ids as $k => $persona) {
            $begin = hrtime(true);
            if ($k % 2 === 0) {
                Asistencia::withoutEvents(fn () => $service->register($persona, '127.0.0.1'));
            } else {
                $service->register($persona, '127.0.0.1');
            }
            $t = (hrtime(true) - $begin) / 1e6;
            if ($k % 2 === 0) {
                $sin[] = $t;
            } else {
                $con[] = $t;
            }
        }
        foreach (['Sin listener' => $sin, 'Con listener' => $con] as $label => $duraciones) {
            sort($duraciones);
            if (getenv('HORALIA_BENCH')) {
                fwrite(STDERR, sprintf("%s p50 %.3f ms p95 %.3f ms\n", $label, $duraciones[49], $duraciones[94]));
            }
        }
        $medir('Diferidas', fn () => app(DeferredCallbackCollection::class)->invoke());
        $this->fecha('22 19:01');
        $medir('Recuperación', fn () => $this->cron());
        $this->assertDatabaseCount('justificacion_jornadas', 2000);
        $this->assertDatabaseCount('asistencia_irregularidades', 2200);
        $this->fecha('22 19:31');
        $medir('Sin cambios', fn () => $this->cron());
        $this->assertLessThan(25, $queries);
        if (getenv('HORALIA_BENCH') && in_array(DB::getDriverName(), ['sqlite', 'mysql', 'mariadb'], true)) {
            $prefijo = DB::getDriverName() === 'sqlite' ? 'EXPLAIN QUERY PLAN ' : 'EXPLAIN ';
            $consultas = [
                "select id from horario_versiones where proxima_utc<='2026-12-23' order by proxima_utc,id limit 100",
                "select id from justificacion_jornadas where evaluar_utc<='2026-12-23' order by evaluar_utc,id limit 300",
                "select personal_id,fecha from asistencias where updated_at between '2026-12-21' and '2026-12-22' order by updated_at,id limit 200",
                "select * from asistencia_irregularidades where empresa_id={$e->id} and vigente=1 and estado='pendiente' order by fecha desc,id desc limit 50",
                "select * from asistencia_irregularidades where empresa_id={$e->id} and vigente=1 order by fecha desc,id desc limit 50",
                "select tipo from asistencia_irregularidades where empresa_id={$e->id} and personal_id=10001 and fecha='2026-12-21' and tipo='retardo'",
            ];
            foreach ($consultas as $sql) {
                foreach (DB::select($prefijo.$sql) as $plan) {
                    fwrite(STDERR, ($plan->detail ?? json_encode($plan))."\n");
                }
            }
        }
    }

    public function test_legacy_y_nueva_alta_sin_ausencias_anteriores(): void
    {
        [$e,$p] = $this->base();
        $this->fecha('21 11:00');
        $h = HorarioEmpresa::create(['empresa_id' => $e->id, 'nombre_horario' => 'Matutino', 'hora_entrada' => '09:00', 'hora_salida' => '17:00']);
        $nuevo = app(AltaPersonal::class)->crear(['empresa_id' => $e->id, 'nombre' => 'Nueva alta', 'centro_id' => $p->centro_id, 'email' => 'prueba@example.org'], 3, ['lunes', 'martes'], ['lunes' => $h->id, 'martes' => $h->id]);
        $this->fecha('22 19:00');
        $this->cron();
        $this->assertDatabaseMissing('asistencia_irregularidades', ['personal_id' => $nuevo->id, 'fecha' => '2026-12-21']);
        $this->assertDatabaseHas('asistencia_irregularidades', ['personal_id' => $nuevo->id, 'fecha' => '2026-12-22', 'tipo' => 'falta']);
        $legacy = app(ReporteIncidenciasService::class)->generate($e->id, '2026-12-14', '2026-12-14', ['posibles_faltas'])->firstWhere('employee_id', $p->id);
        $this->assertSame('posibles_faltas', $legacy['tipo']);
        $this->assertArrayNotHasKey('etiqueta', $legacy);
        $this->assertDatabaseMissing('asistencia_irregularidades', ['fecha' => '2026-12-14']);
    }

    public function test_marca_tardia_invalida_falta_y_preserva_pausa_y_asistencia(): void
    {
        [$e,$p] = $this->base();
        $this->fecha('21 19:05');
        $this->cron();
        $this->fecha('21 19:08');
        $a = Asistencia::create(['empresa_id' => $e->id, 'personal_id' => $p->id, 'fecha' => '2026-12-21', 'llegada' => now(), 'minutos_tarde' => 598]);
        $a->pausas()->create(['inicio' => now(), 'inicio_utc' => now('UTC'), 'tipo' => 'comida']);
        $evidencia = fn () => [DB::table('asistencias')->get()->toJson(), DB::table('asistencia_pausas')->get()->toJson()];
        $antes = $evidencia();
        $this->cron();
        $this->assertDatabaseHas('asistencia_irregularidades', ['tipo' => 'falta', 'vigente' => false]);
        $this->assertDatabaseCount('asistencia_irregularidades', 3);
        $id = DB::table('asistencia_irregularidades')->where('tipo', 'omision_salida')->value('id');
        $url = route('justificaciones.show', $id);
        $this->post($url, ['accion' => 'justificada', 'motivo' => 'Aclaración'])->assertSessionHasNoErrors();
        $this->cron();
        $this->post($url, ['accion' => 'revocar', 'motivo' => 'Corrección', 'resolucion_id' => DB::table('justificaciones')->value('id')])->assertSessionHasNoErrors();
        $this->assertSame($antes, $evidencia());
        $this->assertNull($a->fresh()->tiempoProductivoMinutos());
    }

    public function test_reintento_lote_fallido_conserva_pendiente(): void
    {
        $this->base();
        $this->fecha('21 19:00');
        $this->partialMock(Detector::class)->shouldReceive('lote')->once()->andThrow(new \RuntimeException('Fallo controlado'));
        $this->artisan('horalia:detectar-irregularidades')->assertFailed();
        $this->assertDatabaseHas('justificacion_jornadas', ['intentos' => 1]);
        $this->app->forgetInstance(Detector::class);
        $this->fecha('21 19:30');
        $this->cron();
        $this->assertDatabaseHas('justificacion_jornadas', ['intentos' => 0, 'evaluar_utc' => null]);
        $this->assertDatabaseCount('asistencia_irregularidades', 1);
    }

    private function employee(string $workdays): array
    {
        $company = Empresa::query()->create(['rfc' => 'HORA010101AA'.Empresa::count(), 'razon_social' => 'Empresa Horalia', 'direccion' => 'Calle de prueba', 'telefono' => '5500000000', 'activa' => true]);
        $center = Centro::query()->create(['empresa_id' => $company->id, 'nombre' => 'Centro de prueba', 'activo' => true, 'geolocalizacion' => '19.4326,-99.1332', 'timezone' => 'America/Mexico_City']);
        $employee = Personal::query()->create(['empresa_id' => $company->id, 'centro_id' => $center->id, 'nombre' => 'Colaborador', 'pin' => (string) random_int(10000, 99999), 'activo' => true, 'laborados' => $workdays]);

        return [$company, $employee];
    }
}
