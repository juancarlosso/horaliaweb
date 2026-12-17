<?php

namespace Tests\Feature;

use App\Models\Centro;
use App\Models\Empresa;
use App\Models\Personal;
use App\Models\User;
use App\Services\CapacidadApp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class CapacidadAppDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_muestra_capacidad_solo_al_perfil_uno(): void
    {
        $host = $_SERVER['HTTP_HOST'] ?? null;
        $_SERVER['HTTP_HOST'] = 'localhost';
        try {
            config(['filesystems.disks.wasabi.bucket' => null]);
            $administrador = User::factory()->create(['profile' => 1]);
            $this->actingAs($administrador)->get('/home')->assertOk()
                ->assertSee('Capacidad del checador móvil')->assertSee('Sin tráfico medido');

            app(CapacidadApp::class)->observar('asistencia-pin', ['minuto' => 48, 'hora' => 55]);
            $this->get('/home')->assertOk()
                ->assertSee('48 / 60')->assertSee('55 / 600')->assertSee('Cerca del límite');
            app(CapacidadApp::class)->observar('asistencia-pin', ['minuto' => 60, 'hora' => 56]);
            $this->get('/home')->assertOk()->assertSee('Revisar parámetros');

            $empleado = User::factory()->create(['profile' => 3]);
            $this->actingAs($empleado)->get('/home')->assertOk()->assertDontSee('Capacidad del checador móvil');
        } finally {
            if ($host === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $host;
            }
        }
    }

    public function test_distingue_capacidad_y_proteccion_sin_sumar_sesiones(): void
    {
        $this->travelTo(Carbon::parse('2026-07-06 09:00:00', 'America/Mexico_City'));
        $empresa = Empresa::create(['rfc' => 'AAA010101AAA', 'razon_social' => 'Empresa ficticia', 'activa' => true]);
        $centro = Centro::create(['empresa_id' => $empresa->id, 'nombre' => 'Centro ficticio', 'activo' => true,
            'timezone' => 'America/Mexico_City']);
        $persona = Personal::create(['empresa_id' => $empresa->id, 'centro_id' => $centro->id,
            'nombre' => 'Empleado ficticio', 'pin' => '21000', 'activo' => true, 'laborados' => '1']);
        $persona->horarios()->create(['dia' => 1, 'entrada' => '08:00:00', 'salida' => '17:00:00']);
        $cuenta = User::factory()->create(['profile' => 2]);
        $cuenta->empresas()->attach($empresa->id, ['control_total' => true]);
        $sesion = fn () => $cuenta->createToken('ficticio', ['horalia-app', 'empresa:'.$empresa->id])->plainTextToken;
        $primera = $sesion();
        $segunda = $sesion();
        $ruta = '/api/app/attendance/verify-pin';
        $post = function ($token, $pin) use ($ruta) {
            Auth::forgetGuards();

            return $this->withToken($token)->postJson($ruta, ['pin' => $pin]);
        };

        for ($i = 0; $i < 48; $i++) {
            $post($primera, '21000')->assertOk();
        }
        for ($i = 0; $i < 8; $i++) {
            $post($segunda, '99999')->assertUnprocessable();
        }
        $post($segunda, '99999')->assertTooManyRequests()->assertHeader('Retry-After');
        $fila = collect(app(CapacidadApp::class)->resumenHoy())->firstWhere('grupo', 'asistencia-pin');
        $this->assertSame(48, $fila['minuto']);
        $this->assertSame(48, $fila['hora']);
        $this->assertSame('cerca', $fila['estado']);
        $this->assertSame(0, $fila['capacidad']);
        $this->assertSame(1, $fila['proteccion']);

        for ($i = 48; $i < 60; $i++) {
            $post($primera, '21000')->assertOk();
        }
        $post($primera, '21000')->assertTooManyRequests()->assertHeader('Retry-After');
        $fila = collect(app(CapacidadApp::class)->resumenHoy())->firstWhere('grupo', 'asistencia-pin');
        $this->assertSame(60, $fila['minuto']);
        $this->assertSame('limite', $fila['estado']);
        $this->assertSame(1, $fila['capacidad']);
        $this->assertSame(1, $fila['proteccion']);

        $this->travel(1)->day();
        $this->assertSame('sin-datos', collect(app(CapacidadApp::class)->resumenHoy())
            ->firstWhere('grupo', 'asistencia-pin')['estado']);
    }
}
