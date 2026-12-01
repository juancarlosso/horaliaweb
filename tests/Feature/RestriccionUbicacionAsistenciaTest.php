<?php

namespace Tests\Feature;

use App\Models\Asistencia;
use App\Models\Centro;
use App\Models\Empresa;
use App\Models\Personal;
use App\Models\User;
use App\Services\AttendanceLocationService;
use App\Services\AttendancePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RestriccionUbicacionAsistenciaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['HTTP_HOST'] = 'localhost';
        $this->travelTo('2026-07-06 09:00:00 America/Mexico_City');
    }

    public function test_entry_and_exit_reject_outside_gps_before_upload_and_keep_the_shift_unchanged(): void
    {
        [$personal, $user] = $this->employee();
        Storage::fake('wasabi');
        $this->mock(AttendancePhotoService::class)->shouldNotReceive('uploadBase64Jpeg');
        Log::spy();
        $this->actingAs($user)->from(route('asistencia.index'))->post(route('asistencia.entrada'), [
            'latitud' => 19.432608, 'longitud' => -99.133209, 'rango' => 'En rango', 'foto_entrada' => 'data:image/jpeg;base64,ZmFrZQ==',
        ])->assertRedirect(route('asistencia.index'))
            ->assertSessionHas('alerta_ubicacion_asistencia.title', 'Estás fuera del rango permitido')
            ->assertSessionHas('alerta_ubicacion_asistencia.text', fn ($text) => str_contains($text, 'Distancia máxima: 20 m.'));
        $this->assertDatabaseCount('asistencias', 0);
        $this->get(route('asistencia.index'))->assertOk()->assertSee('Estás fuera del rango permitido')
            ->assertSeeInOrder(['Ubicación detectada', 'Latitud 19.4326080', 'longitud -99.1332090']);
        Log::shouldHaveReceived('warning')->once()->with('Checada rechazada por ubicación', \Mockery::on(
            fn ($context) => $context['accion'] === 'entrada' && $context['motivo'] === 'rango'
                && $context['personal_id'] === $personal->id && ! isset($context['latitud']) && ! isset($context['longitud']) && ! isset($context['coordenadas'])
        ));

        $this->post(route('asistencia.entrada'), ['latitud' => 0, 'longitud' => 0])->assertSessionHas('status');
        $attendance = Asistencia::query()->sole();
        $before = $attendance->getAttributes();
        $this->post(route('asistencia.salida'), [
            'latitud_salida' => 0, 'longitud_salida' => -2.5, 'en_rango' => true, 'tablet' => true,
            'modalidad' => 'HOME_OFFICE', 'foto_salida' => 'data:image/jpeg;base64,ZmFrZQ==',
        ])->assertSessionHas('alerta_ubicacion_asistencia.title', 'Estás fuera del rango permitido')
            ->assertSessionHas('alerta_ubicacion_asistencia.coordenadas', ['latitud' => 0.0, 'longitud' => -2.5]);
        $this->assertSame($before, $attendance->fresh()->getAttributes());
        $this->assertSame([], Storage::disk('wasabi')->allFiles());

        $locations = app(AttendanceLocationService::class);
        $this->assertSame('En rango', $locations->rangeForDistance(20, 20));
        $this->assertSame('Fuera de rango', $locations->rangeForDistance(20.00001, 20));
        $atBoundary = rad2deg(20 / 6371000);
        $this->assertSame(20.0, $locations->distanceFor($personal, $atBoundary, 0));
        $this->post(route('asistencia.salida'), ['latitud_salida' => $atBoundary, 'longitud_salida' => 0])->assertSessionHas('status');
        $this->assertSame('En rango', $attendance->fresh()->rango_salida);
    }

    public function test_missing_invalid_and_incomplete_location_or_center_have_specific_rejections(): void
    {
        [$personal, $user] = $this->employee();
        $this->actingAs($user);
        foreach ([[], ['latitud' => 12], ['latitud' => 91, 'longitud' => 1], ['latitud' => 0, 'longitud' => 0, 'precision' => -1]] as $datos) {
            $this->post(route('asistencia.entrada'), $datos)
                ->assertSessionHas('alerta_ubicacion_asistencia.title', 'No pudimos validar tu ubicación')
                ->assertSessionMissing('alerta_ubicacion_asistencia.coordenadas');
        }
        $personal->centro->update(['geolocalizacion' => 'dirección antigua']);
        $this->post(route('asistencia.entrada'), ['latitud' => 0, 'longitud' => 0])
            ->assertSessionHas('alerta_ubicacion_asistencia.title', 'No pudimos validar tu centro de trabajo');
        $personal->update(['centro_id' => null]);
        $this->post(route('asistencia.entrada'), ['latitud' => 0, 'longitud' => 0])
            ->assertSessionHas('alerta_ubicacion_asistencia.title', 'No pudimos validar tu centro de trabajo');
        $this->assertDatabaseCount('asistencias', 0);
    }

    public function test_home_office_keeps_its_original_modality_and_pauses_work_without_location(): void
    {
        [$personal, $user] = $this->employee();
        $personal->horarios()->update(['modalidad' => 'HOME_OFFICE']);
        $this->actingAs($user)->get(route('asistencia.index'))->assertOk()
            ->assertSee('data-kind="entrada" data-location-required="0"', false);
        $this->post(route('asistencia.entrada'))->assertSessionHas('status');
        $attendance = Asistencia::query()->sole();
        $this->assertSame('HOME_OFFICE', $attendance->modalidad);

        $this->post(route('pausas.start'), ['tipo' => 'comida'])->assertRedirect(route('pausas.index'))->assertSessionHas('status');
        $this->travel(5)->minutes();
        $this->post(route('pausas.finish'))->assertRedirect(route('pausas.index'))->assertSessionHas('status');
        $personal->horarios()->update(['modalidad' => 'PRESENCIAL']);
        $this->get(route('asistencia.index'))->assertOk()->assertSee('data-kind="salida" data-location-required="0"', false);
        $this->post(route('asistencia.salida'))->assertSessionHas('status');
        $this->assertSame('HOME_OFFICE', $attendance->fresh()->modalidad);
    }

    public function test_overnight_exit_uses_the_open_shift_modality_and_switch_leaves_history_intact(): void
    {
        [$personal, $user, $company] = $this->employee(false);
        $this->assertFalse($company->fresh()->restringir_checadas_fuera_rango);
        $this->travelTo('2026-07-06 22:00:00 America/Mexico_City');
        $personal->horarios()->update(['entrada' => '22:00:00', 'salida' => '06:00:00']);
        $personal->update(['laborados' => '1@2']);
        $personal->horarios()->create(['dia' => 2, 'entrada' => '08:00:00', 'salida' => '17:00:00', 'modalidad' => 'HOME_OFFICE']);
        $this->actingAs($user)->get(route('asistencia.index'))->assertOk()
            ->assertSee('data-kind="entrada" data-location-required="0"', false);
        $this->post(route('asistencia.entrada'), ['latitud' => 1, 'longitud' => 1])->assertSessionHas('status');
        $attendance = Asistencia::query()->sole();
        $before = $attendance->getAttributes();
        $this->assertSame('Fuera de rango', $attendance->rango_entrada);

        $company->update(['restringir_checadas_fuera_rango' => true]);
        $this->travelTo('2026-07-07 03:00:00 America/Mexico_City');
        $this->get(route('asistencia.index'))->assertOk()->assertSee('data-kind="salida" data-location-required="1"', false);
        $this->post(route('asistencia.salida'))->assertSessionHas('alerta_ubicacion_asistencia.title', 'No pudimos validar tu ubicación');
        $this->assertSame($before, $attendance->fresh()->getAttributes());
        $this->post(route('asistencia.salida'), ['latitud_salida' => 0, 'longitud_salida' => 0])->assertSessionHas('status');
        $this->assertDatabaseCount('asistencias', 1);
        $this->assertSame('Fuera de rango', $attendance->fresh()->rango_entrada);
        $this->assertSame('En rango', $attendance->fresh()->rango_salida);
        $after = $attendance->fresh()->getAttributes();
        $company->update(['restringir_checadas_fuera_rango' => false]);
        $this->assertSame($after, $attendance->fresh()->getAttributes());
    }

    public function test_only_an_authorized_admin_can_change_the_opt_in_and_existing_companies_start_disabled(): void
    {
        $migration = require database_path('migrations/2026_11_29_120100_add_restringir_checadas_fuera_rango_to_empresas.php');
        $migration->down();
        [, $empleado, $company] = $this->employee(false);
        $migration->up();
        $this->assertFalse($company->fresh()->restringir_checadas_fuera_rango);
        $ruta = route('empresas.update', $company);
        $datos = [
            'nombre' => $company->nombre, 'rfc' => $company->rfc,
            'metros_distancia_entrada' => 20, 'minutos_tolerancia_entrada' => 10, 'incluir_pausas_tiempo_trabajado' => false,
        ];
        $this->actingAs($empleado)->put($ruta, $datos + ['restringir_checadas_fuera_rango' => true])->assertNotFound();

        $administrator = User::factory()->create(['profile' => 2]);
        $administrator->empresas()->attach($company, ['control_total' => true]);
        $this->actingAs($administrator)->get(route('empresas.edit', $company))->assertOk()
            ->assertSee('Restringir checadas fuera del rango permitido');
        $this->put($ruta, $datos + ['restringir_checadas_fuera_rango' => true])->assertSessionHasNoErrors();
        $this->assertTrue($company->fresh()->restringir_checadas_fuera_rango);
        $this->put($ruta, $datos + ['restringir_checadas_fuera_rango' => false])->assertSessionHasNoErrors();
        $this->assertFalse($company->fresh()->restringir_checadas_fuera_rango);
    }

    private function employee(bool $restricted = true): array
    {
        $company = Empresa::query()->create([
            'rfc' => 'GPS010101AAA', 'nombre' => 'Empresa de prueba', 'razon_social' => 'Empresa de prueba', 'activa' => true,
            'metros_distancia_entrada' => 20, 'minutos_tolerancia_entrada' => 10,
        ]);
        if ($restricted) {
            $company->update(['restringir_checadas_fuera_rango' => true]);
        }
        $center = Centro::query()->create([
            'empresa_id' => $company->id, 'nombre' => 'Centro de prueba', 'activo' => true,
            'geolocalizacion' => '0,0', 'timezone' => 'America/Mexico_City',
        ]);
        $personal = Personal::query()->create([
            'empresa_id' => $company->id, 'centro_id' => $center->id, 'nombre' => 'Colaborador',
            'activo' => true, 'laborados' => '1',
        ]);
        $personal->horarios()->create(['dia' => 1, 'entrada' => '08:00:00', 'salida' => '17:00:00']);
        $user = User::factory()->create(['profile' => 3, 'personal_id' => $personal->id]);
        $user->empresas()->attach($company, ['control_total' => false]);

        return [$personal, $user, $company];
    }
}
