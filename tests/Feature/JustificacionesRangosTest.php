<?php

namespace Tests\Feature;

use App\Models\Asistencia;
use App\Models\Centro;
use App\Models\Empresa;
use App\Models\Personal;
use App\Models\User;
use App\Services\Justificaciones\Detector;
use App\Services\Justificaciones\Vigencias;
use App\Services\ReporteIncidenciasService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class JustificacionesRangosTest extends TestCase
{
    use RefreshDatabase;

    public function test_ubicacion_resolucion_conjunta_y_reportes(): void
    {
        Storage::fake('wasabi');
        $_SERVER['HTTP_HOST'] = 'localhost';
        $this->travelTo(Carbon::parse('2026-12-21 07:00', 'America/Mexico_City'));
        $empresa = Empresa::create(['rfc'=>'HORA010101AAA','razon_social'=>'Prueba','direccion'=>'Prueba','telefono'=>'5500000000','activa'=>true,'metros_distancia_entrada'=>20]);
        $centro = Centro::create(['empresa_id'=>$empresa->id,'nombre'=>'Centro','activo'=>true,'geolocalizacion'=>'19.43,-99.13','timezone'=>'America/Mexico_City']);
        $admin = User::factory()->create(['profile'=>2]);
        $admin->empresas()->attach($empresa->id, ['control_total'=>true]);
        $this->actingAs($admin);
        $personas = [];
        foreach (['ambas','entrada','salida','home','dentro'] as $nombre) {
            $p = Personal::create(['empresa_id'=>$empresa->id,'centro_id'=>$centro->id,'nombre'=>$nombre,'activo'=>true,'laborados'=>'1']);
            $p->horarios()->create(['dia'=>1,'entrada'=>'09:00','salida'=>'18:00']);
            $personas[$nombre] = $p;
        }
        $this->artisan('horalia:detectar-irregularidades --activar')->assertSuccessful();
        $this->artisan('horalia:activar-corte-rangos')->assertSuccessful();
        $this->travelTo(Carbon::parse('2026-12-21 18:00', 'America/Mexico_City'));
        foreach ($personas as $nombre=>$p) {
            Asistencia::create([
                'empresa_id'=>$empresa->id,'personal_id'=>$p->id,'fecha'=>'2026-12-21',
                'llegada'=>'2026-12-21 09:00:00','salida'=>'2026-12-21 18:00:00',
                'llegada_utc'=>'2026-12-21 15:00:00','salida_utc'=>'2026-12-22 00:00:00',
                'modalidad'=>$nombre==='home'?'HOME_OFFICE':'PRESENCIAL',
                'rango_entrada'=>in_array($nombre,['ambas','entrada','home'],true)?'Fuera de rango':'En rango',
                'rango_salida'=>in_array($nombre,['ambas','salida','home'],true)?'Fuera de rango':'En rango',
                'distancia_entrada_metros'=>100,'distancia_salida_metros'=>100,
            ]);
        }
        $this->travelTo(Carbon::parse('2026-12-21 19:01', 'America/Mexico_City'));
        $this->artisan('horalia:detectar-irregularidades')->assertSuccessful();
        $q = DB::table('asistencia_irregularidades');
        $this->assertSame(4, $q->count());
        $this->assertDatabaseHas('justificacion_ubicaciones', ['tipo'=>'entrada','radio_metros'=>20]);
        $this->assertDatabaseHas('justificacion_ubicaciones', ['tipo'=>'salida','radio_metros'=>20]);
        $this->assertSame(0, (clone $q)->whereIn('personal_id', [$personas['home']->id,$personas['dentro']->id])->count());
        $entrada = (clone $q)->where('personal_id',$personas['ambas']->id)->where('tipo','fuera_entrada')->first();
        $salida = (clone $q)->where('personal_id',$personas['ambas']->id)->where('tipo','fuera_salida')->first();
        $url = route('justificaciones.resolver',$entrada->id);
        $this->get(route('justificaciones.show',$entrada->id))->assertOk()->assertSee('Irregularidades a resolver')->assertSee('Seleccionada inicialmente')->assertSee('Incluir fuera de rango de salida');
        // Resolver cada lado por separado y devolverlo a pendiente antes de probar la operación conjunta.
        foreach ([$entrada, $salida] as $evento) {
            $individual = route('justificaciones.resolver', $evento->id);
            $this->post($individual, ['accion'=>'justificada','motivo'=>'Individual'])->assertSessionHasNoErrors();
            $res = DB::table('justificaciones')->where('efectiva_id',$evento->id)->value('id');
            $this->post($individual, ['accion'=>'revocar','resolucion_id'=>$res,'motivo'=>'Revisión'])
                ->assertSessionHasNoErrors();
        }
        $this->post($url,['accion'=>'justificada','companero'=>$salida->id,'motivo'=>''])->assertSessionHasErrors('motivo');
        $extra = (clone $q)->where('personal_id',$personas['entrada']->id)->first();
        $this->post($url,['accion'=>'justificada','companero'=>$extra->id,'motivo'=>'Prueba'])->assertSessionHasErrors('companero');
        $otro = User::factory()->create(['profile'=>2]);
        $otra = Empresa::create(['rfc'=>'HORA010101AAB','razon_social'=>'Otra','direccion'=>'Prueba','telefono'=>'5500000000','activa'=>true]);
        $otro->empresas()->attach($otra->id,['control_total'=>true]);
        $this->actingAs($otro)->post($url,['accion'=>'justificada','motivo'=>'Prueba'])->assertNotFound();
        $this->actingAs($admin)->post($url,[
            'accion'=>'justificada','companero'=>$salida->id,'motivo'=>'Comisión',
            'comprobantes'=>[UploadedFile::fake()->createWithContent('prueba.pdf',"%PDF-1.4\n%%EOF")],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('asistencia_irregularidades',['id'=>$entrada->id,'estado'=>'justificada']);
        $this->assertDatabaseHas('asistencia_irregularidades',['id'=>$salida->id,'estado'=>'justificada']);
        $this->assertSame(2, DB::table('justificacion_comprobantes')->count());
        $this->post($url, ['accion'=>'justificada','companero'=>$salida->id,'motivo'=>'Repetida'])
            ->assertSessionHasErrors();
        $this->assertSame(2, DB::table('justificaciones')->whereNotNull('efectiva_id')->count());
        $res = DB::table('justificaciones')->where('efectiva_id',$entrada->id)->value('id');
        $this->post($url,['accion'=>'revocar','resolucion_id'=>$res,'motivo'=>'Revisión'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('asistencia_irregularidades',['id'=>$salida->id,'estado'=>'justificada']);
        $this->post(route('justificaciones.resolver',$entrada->id),[
            'accion'=>'no_justificada','companero'=>$salida->id,'motivo'=>'Prueba',
        ])->assertSessionHasErrors('companero');
        $this->artisan('horalia:revisar-rangos-justificaciones')->assertFailed();
        $this->artisan('horalia:detectar-irregularidades')->assertSuccessful();
        $this->assertSame(4, $q->count());
        $types = ['fuera_rango_entrada','fuera_rango_salida'];
        $rows = app(ReporteIncidenciasService::class)->generate($empresa->id,'2026-12-21','2026-12-21',$types);
        $this->assertCount(4,$rows);
        $this->assertTrue($rows->contains(fn($r)=>str_contains($r['etiqueta'],'Justificado') && $r['motivo']==='Comisión'));
        $this->travelTo(Carbon::parse('2026-12-22 10:00', 'America/Mexico_City'));
        $excel = $this->get(route('reportes.incidencias.exportar', ['empresa_id'=>$empresa->id,'desde'=>'2026-12-21','hasta'=>'2026-12-21','tipos'=>$types]))->assertOk();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($excel->baseResponse->getFile()->getPathname()) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('Fuera de rango de entrada', $sheet);
        $this->assertStringContainsString('Fuera de rango de salida', $sheet);
        $this->assertStringContainsString('Comisión', $sheet);
        $resSalida = DB::table('justificaciones')->where('efectiva_id',$salida->id)->value('id');
        $this->post(route('justificaciones.resolver',$salida->id), [
            'accion'=>'revocar','resolucion_id'=>$resSalida,'motivo'=>'Revisión',
        ])->assertSessionHasNoErrors();
        $this->post($url, ['accion'=>'no_justificada','companero'=>$salida->id,'motivo'=>'Sin evidencia'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('asistencia_irregularidades',['id'=>$entrada->id,'estado'=>'no_justificada']);
        $this->assertDatabaseHas('asistencia_irregularidades',['id'=>$salida->id,'estado'=>'no_justificada']);

    }
    public function test_corte_utc_inclusivo_sin_retroactividad(): void
    {
        $_SERVER['HTTP_HOST'] = 'localhost';
        $this->travelTo(Carbon::parse('2026-12-21 07:00', 'America/Mexico_City'));
        $empresa = Empresa::create(['rfc'=>'HORA010101AAA','razon_social'=>'Prueba','direccion'=>'Prueba','telefono'=>'5500000000','activa'=>true]);
        $centro = Centro::create(['empresa_id'=>$empresa->id,'nombre'=>'Centro','activo'=>true,'geolocalizacion'=>'19.43,-99.13','timezone'=>'America/Mexico_City']);
        foreach (['antes','limite','despues','home'] as $nombre) {
            $p[$nombre] = Personal::create(['empresa_id'=>$empresa->id,'centro_id'=>$centro->id,'nombre'=>$nombre,'activo'=>true,'laborados'=>'1']);
            $p[$nombre]->horarios()->create(['dia'=>1,'entrada'=>'09:00','salida'=>'18:00']);
        }
        $this->artisan('horalia:detectar-irregularidades --activar')->assertSuccessful();
        $this->assertDatabaseCount('justificacion_corte_rangos', 0);
        $this->travelTo(Carbon::parse('2026-12-21 09:00:00', 'America/Mexico_City'));
        $this->artisan('horalia:activar-corte-rangos')->assertSuccessful();
        $corte = DB::table('justificacion_corte_rangos')->value('activacion_utc');
        $this->assertSame('2026-12-21 15:00:00', $corte);
        $this->travelTo(Carbon::parse('2026-12-21 19:01', 'America/Mexico_City'));
        $times = ['antes'=>'08:59:59','limite'=>'09:00:00','despues'=>'09:00:01','home'=>'09:00:01'];
        foreach ($times as $nombre=>$hora) {
            $local = '2026-12-21 '.$hora;
            Asistencia::create([
                'empresa_id'=>$empresa->id,'personal_id'=>$p[$nombre]->id,'fecha'=>'2026-12-21',
                'llegada'=>$local,'llegada_utc'=>Carbon::parse($local,'America/Mexico_City')->utc(),
                'modalidad'=>$nombre==='home'?'HOME_OFFICE':'PRESENCIAL',
                'rango_entrada'=>'Fuera de rango','distancia_entrada_metros'=>100,
            ]);
        }
        DB::table('asistencias')->where('personal_id',$p['antes']->id)->update([
            'salida'=>'2026-12-21 09:00:00','salida_utc'=>'2026-12-21 15:00:00',
            'rango_salida'=>'Fuera de rango','distancia_salida_metros'=>100,
        ]);
        app(Detector::class)->marca($p['antes']->id, '2026-12-21');
        $this->artisan('horalia:activar-corte-rangos')->assertSuccessful();
        $this->assertSame($corte, DB::table('justificacion_corte_rangos')->value('activacion_utc'));
        $this->artisan('horalia:detectar-irregularidades')->assertSuccessful();
        $this->assertSame(3, DB::table('asistencia_irregularidades')->whereIn('tipo', ['fuera_entrada','fuera_salida'])->count());
        $this->assertDatabaseHas('asistencia_irregularidades', ['personal_id'=>$p['antes']->id,'tipo'=>'fuera_salida']);
        foreach (['limite','despues'] as $nombre) {
            $this->assertDatabaseHas('asistencia_irregularidades', ['personal_id'=>$p[$nombre]->id,'tipo'=>'fuera_entrada']);
        }
        DB::table('asistencias')->where('personal_id',$p['antes']->id)->update([
            'rango_entrada'=>'En rango','updated_at'=>now(),
        ]);
        DB::table('asistencias')->where('personal_id',$p['antes']->id)->update([
            'rango_entrada'=>'Fuera de rango','updated_at'=>now(),
        ]);
        $this->artisan('horalia:detectar-irregularidades')->assertSuccessful();
        $this->artisan('horalia:detectar-irregularidades')->assertSuccessful();
        $this->assertSame(3, DB::table('asistencia_irregularidades')->whereIn('tipo', ['fuera_entrada','fuera_salida'])->count());
        $this->assertDatabaseMissing('asistencia_irregularidades', ['personal_id'=>$p['antes']->id,'tipo'=>'fuera_entrada']);
        $this->assertDatabaseMissing('asistencia_irregularidades', ['personal_id'=>$p['home']->id,'tipo'=>'fuera_entrada']);
        $this->assertDatabaseCount('justificacion_corte_rangos', 1);
    }

}
