<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EmpresaDocumento;
use App\Models\PersonalDocumento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class PerfilDocumentosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['HTTP_HOST'] = 'localhost';
        Storage::fake('wasabi');
    }

    public function test_institutional_documents_support_private_crud_multiple_other_and_tenant_authorization(): void
    {
        [$empresa, $admin, $empleado] = $this->equipo('Primera empresa');
        [$ajena, $adminAjeno, $empleadoAjeno] = $this->equipo('Otra empresa');
        $this->actingAs($admin)->get(route('empresas.edit', $empresa))->assertOk()->assertSee('Documentos institucionales');
        $subir = route('empresas.documentos.store', $empresa);
        $this->post($subir, ['tipo' => 'inventado', 'archivo' => $this->pdf()])->assertSessionHasErrorsIn('institucionales', 'tipo');
        $texto = UploadedFile::fake()->createWithContent('falso.txt', 'texto');
        $falsoPdf = new UploadedFile($texto->getPathname(), 'falso.pdf', 'application/pdf', test: true);
        $this->post($subir, ['tipo' => 'otro', 'archivo' => $falsoPdf])
            ->assertSessionHasErrorsIn('institucionales', 'archivo');
        foreach (['Aviso A.pdf', 'Aviso B.pdf'] as $nombre) {
            $this->post($subir, ['tipo' => 'otro', 'archivo' => $this->pdf($nombre)])
                ->assertRedirect(route('empresas.edit', ['empresa' => $empresa, 'tab' => 'documentos']))
                ->assertSessionHasNoErrors();
        }

        $doc = $empresa->documentosInstitucionales()->oldest('id')->firstOrFail();
        $this->assertStringEndsWith('/Aviso A.pdf', $doc->ruta_privada);
        $ver = route('empresas.documentos.archivo', [$empresa, $doc, 'ver']);
        $descargar = route('empresas.documentos.archivo', [$empresa, $doc, 'descargar']);
        $this->get($ver)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($descargar)->assertDownload('Aviso A.pdf');
        $this->get(route('empresas.edit', [$empresa, 'tab' => 'documentos']))
            ->assertOk()->assertSee('OTRO')->assertSee('Aviso A.pdf')->assertSee('Aviso B.pdf')->assertDontSee('Reemplazar');
        $this->actingAs($adminAjeno)->get($ver)->assertNotFound();
        $this->get(route('empresas.documentos.archivo', [$ajena, $doc, 'ver']))->assertNotFound();
        $this->delete(route('empresas.documentos.destroy', [$ajena, $doc]))->assertNotFound();

        $lectura = route('profile.documentos.institucional', [$doc, 'ver']);
        $this->actingAs($empleadoAjeno)->get($lectura)->assertNotFound();
        $this->actingAs($empleado)->get($ver)->assertNotFound();
        $this->get($lectura)->assertOk();
        $this->get(route('profile.documentos.institucional', [$doc, 'descargar']))->assertDownload('Aviso A.pdf');
        $this->get(route('profile.edit'))->assertOk()->assertSee('Aviso A.pdf')->assertSee('Aviso B.pdf')
            ->assertDontSee('Cargar documento')->assertDontSee('Reemplazar archivo');

        $eliminar = route('empresas.documentos.destroy', [$empresa, $doc]);
        $this->actingAs($admin)->put($eliminar, [
            'tipo' => 'reglamento_interior', 'archivo' => $this->pdf('Reglamento.pdf'),
        ])->assertStatus(405);
        $this->assertSame('Aviso A.pdf', $doc->fresh()->nombre_original);
        Storage::disk('wasabi')->assertExists($doc->ruta_privada);
        $this->delete($eliminar)->assertRedirect();
        $this->assertModelMissing($doc);
        Storage::disk('wasabi')->assertMissing($doc->ruta_privada);

        $this->post($subir, ['tipo' => 'otro', 'archivo' => $this->pdf('Nuevo aviso.pdf')])
            ->assertRedirect()->assertSessionHasNoErrors();
        $nuevo = $empresa->documentosInstitucionales()->latest('id')->firstOrFail();
        $this->assertSame('Nuevo aviso.pdf', $nuevo->nombre_original);
        Storage::disk('wasabi')->assertExists($nuevo->ruta_privada);
        $this->actingAs($empleado)->get($lectura)->assertNotFound();
        $this->get(route('profile.documentos.institucional', [$nuevo, 'ver']))->assertOk();
    }

    public function test_failed_creation_keeps_existing_documents_and_removes_the_failed_upload(): void
    {
        [$empresa, $admin] = $this->equipo('Empresa');
        $this->actingAs($admin)->post(route('empresas.documentos.store', $empresa), [
            'tipo' => 'otro', 'archivo' => $this->pdf('Anterior.pdf'),
        ])->assertSessionHasNoErrors();
        $doc = $empresa->documentosInstitucionales()->firstOrFail();
        EmpresaDocumento::creating(fn () => throw new RuntimeException('Error de escritura simulado'));

        $this->post(route('empresas.documentos.store', $empresa), [
            'tipo' => 'otro', 'archivo' => $this->pdf('Fallido.pdf'),
        ])->assertSessionHasErrorsIn('institucionales', 'archivo');
        $this->assertSame('Anterior.pdf', $doc->fresh()->nombre_original);
        $this->assertSame([$doc->ruta_privada], Storage::disk('wasabi')->allFiles());
    }

    public function test_personal_files_are_hidden_by_default_and_each_request_checks_ownership_and_visibility(): void
    {
        [$empresa, $admin, $empleado] = $this->equipo('Empresa');
        $colega = $empresa->personal()->create(['nombre' => 'Colega', 'activo' => true]);
        $otro = User::factory()->create(['profile' => 3, 'personal_id' => $colega->id]);
        $otro->empresas()->attach($empresa);
        $personal = $empleado->personal;
        $ruta = route('personal.documentos.store', $personal);
        $this->actingAs($admin)->post($ruta, ['tipo' => 'CURP', 'archivo' => $this->pdf('Personal.pdf')])
            ->assertRedirect()->assertSessionHasNoErrors();
        $doc = PersonalDocumento::query()->firstOrFail();
        $this->assertFalse($doc->visible_para_empleado);
        $this->get(route('personal.documentos.download', [$personal, $doc]))->assertDownload('Personal.pdf');
        $this->get(route('personal.edit', $personal))->assertOk()->assertSee('Visible para el empleado')->assertSee('role="switch"', false)
            ->assertDontSee('Guardar visibilidad');
        $ver = route('profile.documentos.personal', [$doc, 'ver']);
        $descargar = route('profile.documentos.personal', [$doc, 'descargar']);
        $editar = route('personal.documentos.visibilidad', [$personal, $doc]);

        $this->actingAs($empleado)->get($ver)->assertNotFound();
        $this->get($descargar)->assertNotFound();
        $this->get(route('profile.edit'))->assertOk()->assertSee('Aún no tienes documentos personales disponibles');
        $this->patchJson($editar, ['visible_para_empleado' => true])->assertForbidden();

        $this->actingAs($admin)->patchJson($editar, ['visible_para_empleado' => 'inválido'])->assertUnprocessable();
        $this->patchJson($editar, ['visible_para_empleado' => true])->assertOk()->assertExactJson(['visible_para_empleado' => true]);
        $this->actingAs($otro)->get($ver)->assertNotFound();
        $this->get($descargar)->assertNotFound();
        $this->actingAs($empleado)->get($ver)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($descargar)->assertDownload('Personal.pdf');
        $this->get(route('profile.edit'))->assertOk()->assertSee('Personal.pdf')->assertSee('Identidad');

        $this->actingAs($admin)->patchJson($editar, ['visible_para_empleado' => false])->assertOk()
            ->assertExactJson(['visible_para_empleado' => false]);
        $this->actingAs($empleado)->get($ver)->assertNotFound();
        $this->get($descargar)->assertNotFound();

        $this->actingAs($admin)->post($ruta, [
            'tipo' => 'CURP', 'archivo' => $this->pdf('Visible desde carga.pdf'), 'visible_para_empleado' => true,
        ])->assertSessionHasNoErrors();
        $visible = PersonalDocumento::query()->latest('id')->firstOrFail();
        Storage::disk('wasabi')->delete($visible->ruta_privada);
        $this->actingAs($empleado)->get(route('profile.documentos.personal', [$visible, 'ver']))->assertNotFound();
    }

    public function test_position_pdf_follows_the_current_assignment_and_mi_perfil_shows_the_actual_schedule(): void
    {
        [$empresa, $admin, $empleado] = $this->equipo('Empresa');
        [$ajena, $adminAjeno] = $this->equipo('Ajena');
        $puesto = $empresa->puestos()->create(['nombre' => 'Operaciones']);
        $puestoNuevo = $empresa->puestos()->create(['nombre' => 'Coordinación']);
        $puestoAjeno = $ajena->puestos()->create(['nombre' => 'Confidencial']);
        $personal = $empleado->personal;
        $personal->update(['puesto_id' => $puesto->id, 'codigo' => 'H-23', 'laborados' => '1@2']);
        $personal->horarios()->create(['dia' => 1, 'entrada' => '22:00:00', 'salida' => '06:00:00', 'modalidad' => 'PRESENCIAL']);
        $personal->horarios()->create(['dia' => 2, 'entrada' => '08:30:00', 'salida' => '16:30:00', 'modalidad' => 'HOME_OFFICE', 'trabaja_festivos' => true]);
        $datos = route('profile.edit');
        $ver = route('profile.documentos.puesto', [$puesto, 'ver']);

        $this->actingAs($empleado)->get($datos)->assertOk()->assertSeeInOrder(['Generales', 'Doctos. institucionales', 'Doctos. personales'])
            ->assertSee('H-23')->assertSee('Operaciones')->assertSee('22:00–06:00')->assertSee('día siguiente')
            ->assertSee('08:30–16:30')->assertSee('Home Office')->assertSee('Descanso')->assertSee('Ciudad de México')
            ->assertSee('Tu puesto aún no tiene una descripción en PDF.')->assertSee('No configurado');
        $this->get($ver)->assertNotFound();

        $this->actingAs($admin)->post(route('puestos.store'), [
            'empresa_id' => $empresa->id, 'nombre' => 'Soporte', 'activo' => true, 'archivo' => $this->pdf('Soporte.pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Soporte.pdf', $empresa->puestos()->where('nombre', 'Soporte')->firstOrFail()->descripcion_pdf_nombre);

        foreach ([$puesto, $puestoNuevo] as $p) {
            $this->put(route('puestos.update', $p), [
                'empresa_id' => $empresa->id, 'nombre' => $p->nombre, 'activo' => true, 'archivo' => $this->pdf($p->nombre.'.pdf'),
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->actingAs($adminAjeno)->put(route('puestos.update', $puestoAjeno), [
            'empresa_id' => $ajena->id, 'nombre' => $puestoAjeno->nombre, 'activo' => true, 'archivo' => $this->pdf(),
        ])->assertSessionHasNoErrors();
        $this->get(route('puestos.descripcion', [$puesto, 'ver']))->assertNotFound();
        $this->actingAs($admin)->get(route('puestos.descripcion', [$puesto, 'descargar']))->assertDownload('Operaciones.pdf');
        $this->actingAs($empleado)->get($ver)->assertOk();
        $this->get(route('profile.documentos.puesto', [$puesto, 'descargar']))->assertDownload('Operaciones.pdf');
        $this->get(route('profile.documentos.puesto', [$puestoAjeno, 'ver']))->assertNotFound();

        $personal->update(['puesto_id' => $puestoNuevo->id]);
        $this->get($ver)->assertNotFound();
        $this->get(route('profile.documentos.puesto', [$puestoNuevo, 'ver']))->assertOk();
        $this->get($datos)->assertSee('Coordinación')->assertDontSee('Operaciones');

        $puestoNuevo->refresh();
        $this->actingAs($admin)->put(route('puestos.update', $puestoNuevo), [
            'empresa_id' => $empresa->id, 'nombre' => $puestoNuevo->nombre, 'activo' => true, 'quitar_descripcion' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();
        Storage::disk('wasabi')->assertMissing($puestoNuevo->descripcion_pdf_ruta);
        $this->actingAs($empleado)->get(route('profile.documentos.puesto', [$puestoNuevo, 'ver']))->assertNotFound();

        $admin->update(['personal_id' => $personal->id]);
        $this->actingAs($admin->fresh())->get($datos)->assertOk()->assertSee('H-23');
        $this->actingAs($adminAjeno)->get($datos)->assertOk()->assertDontSee('Doctos. institucionales');
    }

    public function test_mi_perfil_prioritizes_work_data_and_uses_the_same_private_document_permissions(): void
    {
        [$empresa, $admin, $empleado] = $this->equipo('Empresa principal');
        [, , $empleadoAjeno] = $this->equipo('Empresa ajena');
        $personal = $empleado->personal;
        $puesto = $empresa->puestos()->create([
            'nombre' => 'Operaciones', 'descripcion_pdf_ruta' => 'prueba/puesto.pdf', 'descripcion_pdf_nombre' => 'Puesto.pdf',
        ]);
        $personal->update(['puesto_id' => $puesto->id, 'codigo' => 'HOR-84', 'pin' => '81728']);

        $institucional = $empresa->documentosInstitucionales()->create([
            'tipo' => 'organigrama', 'nombre_original' => 'Organigrama.pdf', 'ruta_privada' => 'prueba/organigrama.pdf',
        ]);
        $expediente = PersonalDocumento::query()->create([
            'empresa_id' => $empresa->id, 'personal_id' => $personal->id, 'tipo' => 'CURP',
            'nombre_original' => 'Identidad.pdf', 'ruta_privada' => 'prueba/identidad.pdf', 'mime' => 'application/pdf',
            'tamano' => 20, 'visible_para_empleado' => true, 'cargado_por' => $admin->id,
        ]);
        foreach ([$puesto->descripcion_pdf_ruta, $institucional->ruta_privada, $expediente->ruta_privada] as $ruta) {
            Storage::disk('wasabi')->put($ruta, '%PDF-1.4');
        }

        $institucionalUrl = route('profile.documentos.institucional', [$institucional, 'ver']);
        $personalUrl = route('profile.documentos.personal', [$expediente, 'ver']);
        $puestoUrl = route('profile.documentos.puesto', [$puesto, 'descargar']);
        $this->actingAs($empleado)->get(route('profile.edit'))->assertOk()
            ->assertSee('data-sidebar-tooltip="Mi Perfil"', false)->assertDontSee('data-sidebar-tooltip="Mis Datos"', false)
            ->assertSeeInOrder(['Generales', 'Doctos. institucionales', 'Doctos. personales'])
            ->assertSee('HOR-84')->assertSee('Horario de trabajo')->assertSee('Organigrama.pdf')->assertSee('Identidad.pdf')
            ->assertSee($institucionalUrl, false)->assertSee($personalUrl, false)->assertSee($puestoUrl, false)
            ->assertDontSee('81728')->assertDontSee('Guardar cambios');
        $this->put(route('profile.update'), ['name' => 'Intento'])->assertForbidden();
        $this->get($institucionalUrl)->assertOk();
        $this->get($personalUrl)->assertOk();
        $this->get($puestoUrl)->assertDownload('Puesto.pdf');
        $this->get(route('mis-datos.index'))->assertRedirect(route('profile.edit'));
        $this->get(route('mis-datos.institucional', [$institucional, 'ver']))->assertOk();

        $this->actingAs($empleadoAjeno)->get($institucionalUrl)->assertNotFound();
        $this->get($personalUrl)->assertNotFound();
        $this->get($puestoUrl)->assertNotFound();
        $expediente->update(['visible_para_empleado' => false]);
        $this->actingAs($empleado)->get($personalUrl)->assertNotFound();
        $this->get(route('profile.edit'))->assertDontSee('Identidad.pdf');

        $this->actingAs($admin)->get(route('profile.edit'))->assertOk()->assertSee('Guardar cambios')->assertDontSee('Doctos. personales');
        $this->get($personalUrl)->assertForbidden();
        $admin->update(['personal_id' => $personal->id, 'name' => $personal->nombre]);
        $this->actingAs($admin->fresh())->get(route('profile.edit'))->assertOk()->assertSee('Guardar cambios')
            ->assertSee('Doctos. institucionales')->assertSee('Horario de trabajo')->assertDontSee('Nombre completo');
        $this->put(route('profile.update'), ['name' => 'Nombre actualizado'])->assertRedirect(route('profile.edit'));
        $this->assertSame('Nombre actualizado', $personal->fresh()->nombre);
    }

    public function test_mi_perfil_reveals_only_the_signed_in_users_pin_and_does_not_cache_it(): void
    {
        [, $admin, $empleado] = $this->equipo('Empresa principal');
        [, , $otro] = $this->equipo('Empresa ajena');
        $empleado->personal->update(['pin' => '04867']);
        $url = route('profile.pin-checador');

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($admin)->getJson($url)->assertNotFound();
        $this->actingAs($otro)->get(route('profile.edit'))->assertSee('No configurado')->assertDontSee('Mostrar PIN');
        $this->getJson($url.'?personal_id='.$empleado->personal_id)->assertNotFound();

        $this->actingAs($empleado)->get(route('profile.edit'))->assertOk()
            ->assertSee('Mostrar PIN')->assertDontSee('04867');
        $this->getJson($url.'?personal_id='.$otro->personal_id)->assertOk()
            ->assertExactJson(['pin' => '04867'])->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_migration_keeps_legacy_expedient_files_private(): void
    {
        $migration = require database_path('migrations/2026_11_29_120000_add_documentos_institucionales_y_mis_datos.php');
        $migration->down();
        [$empresa, $admin, $empleado] = $this->equipo('Empresa');
        $legacy = PersonalDocumento::query()->create([
            'empresa_id' => $empresa->id, 'personal_id' => $empleado->personal_id, 'tipo' => 'CURP',
            'ruta_privada' => 'expediente/legado.pdf', 'nombre_original' => 'legado.pdf',
            'mime' => 'application/pdf', 'tamano' => 20, 'cargado_por' => $admin->id,
        ]);
        $migration->up();

        $this->assertFalse($legacy->fresh()->visible_para_empleado);
        $this->actingAs($empleado)->get(route('profile.documentos.personal', [$legacy, 'ver']))->assertNotFound();
    }

    private function equipo(string $nombre): array
    {
        $empresa = Empresa::query()->create([
            'rfc' => sprintf('DOC%06dAAA', crc32($nombre) % 1000000),
            'nombre' => $nombre, 'razon_social' => $nombre, 'direccion' => 'Calle de prueba', 'activa' => true,
        ]);
        $personal = $empresa->personal()->create(['nombre' => 'Colaborador '.$nombre, 'activo' => true]);
        $admin = User::factory()->create(['profile' => 2]);
        $empleado = User::factory()->create(['profile' => 3, 'personal_id' => $personal->id]);
        $admin->empresas()->attach($empresa, ['control_total' => true]);
        $empleado->empresas()->attach($empresa, ['control_total' => false]);

        return [$empresa, $admin, $empleado];
    }

    private function pdf(string $name = 'Documento.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    }
}
