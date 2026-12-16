<?php

namespace Tests\Feature;

use App\Mail\ChecadorPinMail;
use App\Models\Centro;
use App\Models\Empresa;
use App\Models\Personal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use App\Notifications\QueuedResetPassword;
use Tests\TestCase;
use ZipArchive;

final class ImportarPersonalTest extends TestCase
{
    use RefreshDatabase;

    private string $directorio;

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['HTTP_HOST'] = 'localhost';
        $this->directorio = sys_get_temp_dir().'/horalia-import-test-'.bin2hex(random_bytes(8));
        File::makeDirectory($this->directorio.'/app/private/importaciones', 0700, true);
        $this->app->useStoragePath($this->directorio);
        Mail::fake();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directorio);
        parent::tearDown();
    }

    private function empresa(): Empresa
    {
        $empresa = new Empresa(['rfc' => 'AAA010101AAA', 'nombre' => 'Colegio ficticio']);
        $empresa->id = 198;
        $empresa->save();
        Centro::create(['empresa_id' => 198, 'nombre' => 'Centro anterior inactivo', 'activo' => false]);
        Centro::create(['empresa_id' => 198, 'nombre' => 'Centro Z', 'activo' => true]);
        Centro::create(['empresa_id' => 198, 'nombre' => 'Centro A', 'activo' => true]);

        return $empresa;
    }

    private function excel(array $filas, bool $conTitulo = false): void
    {
        if ($conTitulo) {
            array_unshift($filas, ['Table 1'], ['Nombre', 'Puesto', 'e-mail']);
        } else {
            array_unshift($filas, ['Personal', 'Puesto', 'Correo']);
        }
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        $strings = '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $ind = 0;
        foreach ($filas as $i => $datos) {
            $n = $i + 1;
            $xml .= '<row r="'.$n.'">';
            foreach ($datos as $j => $valor) {
                $ref = chr(65 + $j).$n;
                $texto = htmlspecialchars($valor, ENT_QUOTES | ENT_XML1, 'UTF-8');
                if ($j === 2) {
                    $xml .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.$texto.'</t></is></c>';
                } else {
                    $xml .= '<c r="'.$ref.'" t="s"><v>'.$ind++.'</v></c>';
                    $strings .= '<si><t>'.$texto.'</t></si>';
                }
            }
            $xml .= '</row>';
        }
        $z = new ZipArchive();
        $this->assertTrue($z->open($this->directorio.'/app/private/importaciones/198.xlsx', ZipArchive::CREATE));
        $z->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Personal" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
        $z->addFromString('xl/sharedStrings.xml', $strings.'</sst>');
        $z->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        $z->close();
    }

    public function test_previsualiza_y_aplica_con_empresa_del_nombre_y_un_solo_acceso_por_persona(): void
    {
        $this->empresa();
        $otroHorario = \App\Models\HorarioEmpresa::create([
            'empresa_id' => 198, 'nombre_horario' => 'Docentes',
            'hora_entrada' => '08:30', 'hora_salida' => '14:30',
        ]);
        $this->excel([
            ['Ejemplo Uno', 'docente', " UNO@example.test \n"],
            ['Ejemplo Uno', 'DIRECTIVO', 'uno@example.test'],
            ['Ejemplo Dos', 'Docente', 'dos@example.test'],
            ['Ejemplo Dos', 'Docente', 'dos@example.test'],
        ]);

        $this->artisan('horalia:importar-personal', ['archivo' => '198.xlsx', '--no-interaction' => true])
            ->expectsOutputToContain('2 personas únicas; 2 altas nuevas')
            ->expectsOutputToContain('Centro: Centro Z')->assertSuccessful();
        $this->assertDatabaseCount('personal', 0);
        $this->assertDatabaseCount('horarios_empresas', 1);
        Mail::assertNothingQueued();
        Notification::assertNothingSent();

        $this->artisan('horalia:importar-personal', ['archivo' => '198.xlsx'])
            ->expectsConfirmation('¿Confirmas las altas y sus correos de acceso para la empresa 198?', 'yes')
            ->assertSuccessful();
        $this->assertDatabaseCount('personal', 2);
        $this->assertDatabaseCount('horarios_empresas', 3);
        $this->assertStringStartsWith('08:30', $otroHorario->fresh()->hora_entrada);
        $this->assertDatabaseHas('horarios_empresas', ['empresa_id' => 198, 'nombre_horario' => 'Docentes-15.30']);
        $this->assertDatabaseCount('horarios', 10);
        $uno = Personal::where('email', 'uno@example.test')->firstOrFail();
        $dos = Personal::where('email', 'dos@example.test')->firstOrFail();
        $this->assertMatchesRegularExpression('/^\d{5}$/', $uno->pin);
        $this->assertNotSame($uno->pin, $dos->pin);
        $centro = Centro::query()->where('empresa_id', 198)->where('nombre', 'Centro Z')->firstOrFail();
        $this->assertEquals($centro->id, $uno->centro_id);
        $this->assertEquals($centro->id, $dos->centro_id);
        $this->assertSame('1@2@3@4@5', $uno->laborados);
        $this->assertEquals('Directivo', $uno->puesto->nombre);
        $this->assertStringStartsWith('08:00', $uno->horarios()->firstOrFail()->entrada);
        $this->assertStringStartsWith('07:30', $dos->horarios()->firstOrFail()->entrada);
        $this->assertEquals(3, $uno->usuario->profile);
        $this->assertDatabaseHas('users_empresas', ['user_id' => $uno->usuario->id, 'empresa_id' => 198, 'control_total' => 0]);
        Notification::assertSentTo($uno->usuario, QueuedResetPassword::class);
        Notification::assertSentTo($dos->usuario, QueuedResetPassword::class);
        Mail::assertQueuedCount(2);
        Mail::assertQueued(ChecadorPinMail::class, fn ($mail) => $mail->hasTo('uno@example.test'));

        $this->artisan('horalia:importar-personal', ['archivo' => '198.xlsx'])
            ->expectsOutputToContain('0 altas nuevas; 2 existentes')->assertSuccessful();
        Mail::assertQueuedCount(2);
        Notification::assertCount(2);
        $this->assertDatabaseCount('horarios', 10);
    }

    public function test_bloquea_dias_no_confirmados_y_correos_existentes_sin_escribir(): void
    {
        $this->empresa();
        $this->excel([['Ejemplo Dos', 'Docente', 'dos@example.test']]);
        config(['importacion_personal.dias_docentes' => []]);
        $this->artisan('horalia:importar-personal', ['archivo' => '198.xlsx'])
            ->expectsOutputToContain('Confirma primero los días')->assertFailed();
        User::factory()->create(['email' => 'DOS@example.test']);
        $this->artisan('horalia:importar-personal', ['archivo' => '198.xlsx'])
            ->expectsOutputToContain('el correo ya existe con otra cuenta o empresa')->assertFailed();
        $this->assertDatabaseCount('personal', 0);
        $this->assertDatabaseCount('horarios_empresas', 0);
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }

    public function test_acepta_formato_alterno_y_omite_solo_las_cuentas_aprobadas_de_otra_empresa(): void
    {
        $this->empresa();
        $origen = Empresa::query()->create(['rfc' => 'BBB010101BBB', 'nombre' => 'Empresa anterior']);
        $previo = Personal::create(['empresa_id' => $origen->id, 'nombre' => 'Persona previa', 'email' => 'previa@example.test', 'pin' => '00017']);
        $usuarioPrevio = User::factory()->create(['email' => 'previa@example.test', 'personal_id' => $previo->id, 'profile' => 3]);
        $this->excel([
            ['Persona previa', 'Docente', 'previa@example.test'],
            ['Nueva administrativa', 'Administrativo', 'nueva@example.test'],
            ['Nuevo directivo', 'Directivo', 'directivo@example.test'],
        ], true);
        File::put($this->directorio.'/app/private/importaciones/198.excluir.json', json_encode(['previa@example.test' => $origen->id]));
        $this->artisan('horalia:importar-personal', ['archivo' => '198.xlsx'])
            ->expectsOutputToContain('1 cuentas de otra empresa quedarán pendientes')
            ->expectsConfirmation('¿Confirmas las altas y sus correos de acceso para la empresa 198?', 'yes')
            ->assertSuccessful();

        $this->assertDatabaseCount('personal', 3);
        $this->assertDatabaseCount('horarios_empresas', 1);
        $this->assertEquals($origen->id, $previo->fresh()->empresa_id);
        $this->assertSame('00017', $previo->fresh()->pin);
        $nueva = Personal::where('email', 'nueva@example.test')->firstOrFail();
        $this->assertSame('Administrativo', $nueva->puesto->nombre);
        $this->assertSame('1@2@3@4@5', $nueva->laborados);
        $this->assertStringStartsWith('08:00', $nueva->horarios()->firstOrFail()->entrada);
        Mail::assertQueuedCount(2);
        Notification::assertNotSentTo($usuarioPrevio, QueuedResetPassword::class);
    }

    public function test_no_importa_si_la_empresa_no_tiene_centros_activos(): void
    {
        $empresa = $this->empresa();
        $empresa->centros()->update(['activo' => false]);
        $this->excel([['Ejemplo Dos', 'Directivo', 'dos@example.test']]);
        $this->artisan('horalia:importar-personal', ['archivo' => '198.xlsx'])
            ->expectsOutputToContain('no tiene ningún centro de trabajo activo')->assertFailed();
        $this->assertDatabaseCount('personal', 0);
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }

    public function test_alta_manual_conserva_flujo_de_pin_contrasena_y_horario(): void
    {
        $empresa = $this->empresa();
        $admin = User::factory()->create(['profile' => 2]);
        $admin->empresas()->attach($empresa->id, ['control_total' => true]);
        $turno = \App\Models\HorarioEmpresa::create([
            'empresa_id' => $empresa->id, 'nombre_horario' => 'Prueba',
            'hora_entrada' => '08:00', 'hora_salida' => '16:00',
        ]);
        $this->actingAs($admin)->post(route('personal.store'), [
            'empresa_id' => 198, 'centro_id' => $empresa->centros()->where('activo', true)->orderBy('id')->value('id'),
            'nombre' => 'Prueba manual', 'email' => 'manual@example.test', 'profile' => 3,
            'laborados' => ['lunes'], 'horarios' => ['lunes' => $turno->id],
            'modalidades' => ['lunes' => 'HOME_OFFICE'],
        ])->assertSessionHasNoErrors()->assertRedirect(route('personal.index', ['empresa_id' => 198]));
        $personal = Personal::query()->where('email', 'manual@example.test')->firstOrFail();
        $this->assertSame('HOME_OFFICE', $personal->horarios()->firstOrFail()->modalidad);
        Mail::assertQueued(ChecadorPinMail::class, fn ($mail) => $mail->hasTo('manual@example.test'));
        Notification::assertSentTo($personal->usuario, QueuedResetPassword::class);
    }
}
