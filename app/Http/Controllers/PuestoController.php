<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesCompanyCatalogs;
use App\Models\Empresa;
use App\Models\Puesto;
use App\Services\DocumentosPrivadosService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;
use Illuminate\Http\Request;

class PuestoController extends Controller
{
    use ManagesCompanyCatalogs;

    public function index(Request $request)
    {
        $companies = $this->companiesFor($request);
        $companyIds = $companies->modelKeys();
        $selectedCompanyId = $this->selectedCompanyForFilter($request, $companies);

        if ($selectedCompanyId) {
            abort_unless(in_array($selectedCompanyId, $companyIds, true), 404);
        }

        $puestos = Puesto::query()
            ->with('empresa')
            ->whereIn('empresa_id', $companyIds)
            ->when($selectedCompanyId, fn ($query) => $query->where('empresa_id', $selectedCompanyId))
            ->orderBy('nombre')
            ->get();

        return view('puestos.index', [
            'navigation' => DashboardController::navigation(),
            'activeSection' => 'puestos',
            'puestos' => $puestos,
            'companies' => $companies,
            'selectedCompanyId' => $selectedCompanyId,
            'canCreate' => $this->companiesFor($request, true)->isNotEmpty(),
            'manageableIds' => $this->companyIdsFor($request, true),
        ]);
    }

    public function create(Request $request)
    {
        $companies = $this->companiesFor($request, true);
        abort_if($companies->isEmpty(), 403);

        return view('puestos.form', [
            'navigation' => DashboardController::navigation(),
            'activeSection' => 'puestos',
            'puesto' => new Puesto(['activo' => true]),
            'companies' => $companies,
            'selectedCompanyId' => $this->selectedCompanyForForm($request, $companies),
            'isEdit' => false,
        ]);
    }

    public function store(Request $request, DocumentosPrivadosService $archivos)
    {
        $data = $this->validatedData($request);
        $this->authorizeManageableCompany($request, (int) $data['empresa_id']);
        $puesto = $this->guardar($request, $data, $archivos);

        return redirect()->route('puestos.index', ['empresa_id' => $puesto->empresa_id])
            ->with('status', 'El puesto se creó correctamente.');
    }

    public function edit(Request $request, int $puesto)
    {
        $record = Puesto::query()
            ->whereIn('empresa_id', $this->companyIdsFor($request, true))
            ->findOrFail($puesto);

        return view('puestos.form', [
            'navigation' => DashboardController::navigation(),
            'activeSection' => 'puestos',
            'puesto' => $record,
            'companies' => $this->companiesFor($request, true),
            'isEdit' => true,
        ]);
    }

    public function update(Request $request, int $puesto, DocumentosPrivadosService $archivos)
    {
        $record = Puesto::query()
            ->whereIn('empresa_id', $this->companyIdsFor($request, true))
            ->findOrFail($puesto);
        $data = $this->validatedData($request);
        $this->authorizeManageableCompany($request, (int) $data['empresa_id']);
        $record = $this->guardar($request, $data, $archivos, $record);

        return redirect()->route('puestos.index', ['empresa_id' => $record->empresa_id])
            ->with('status', 'El puesto se actualizó correctamente.');
    }

    public function destroy(Request $request, int $puesto, DocumentosPrivadosService $archivos)
    {
        $record = Puesto::query()
            ->whereIn('empresa_id', $this->companyIdsFor($request, true))
            ->findOrFail($puesto);
        $companyId = $record->empresa_id;
        DB::transaction(function () use ($record, $companyId, $archivos) {
            Empresa::query()->whereKey($companyId)->lockForUpdate()->first();
            $locked = Puesto::query()->where('empresa_id', $companyId)->lockForUpdate()->findOrFail($record->id);
            $locked->delete();
            $archivos->retirar($locked->descripcion_pdf_ruta);
        });

        return redirect()->route('puestos.index', ['empresa_id' => $companyId])
            ->with('status', 'El puesto se eliminó correctamente.');
    }

    public function descripcion(Request $request, int $puesto, string $accion, DocumentosPrivadosService $archivos)
    {
        $record = Puesto::query()
            ->whereIn('empresa_id', $this->companyIdsFor($request, true))
            ->whereNotNull('descripcion_pdf_ruta')
            ->findOrFail($puesto);

        return $archivos->responder($record->descripcion_pdf_ruta, $record->descripcion_pdf_nombre, 'application/pdf', $accion === 'descargar');
    }

    private function guardar(Request $request, array $data, DocumentosPrivadosService $archivos, ?Puesto $actual = null): Puesto
    {
        unset($data['archivo'], $data['quitar_descripcion']);
        $persistir = function (?string $ruta = null, ?string $nombre = null) use ($request, $data, $actual, $archivos) {
            Empresa::query()->whereIn('id', array_filter([$data['empresa_id'], $actual?->empresa_id]))
                ->orderBy('id')->lockForUpdate()->get();
            $puesto = $actual
                ? Puesto::query()->where('empresa_id', $actual->empresa_id)->lockForUpdate()->findOrFail($actual->id)
                : new Puesto;

            $cambiaEmpresa = $puesto->exists && (int) $puesto->empresa_id !== (int) $data['empresa_id'];
            if ($cambiaEmpresa && $puesto->descripcion_pdf_ruta && ! $ruta && ! $request->boolean('quitar_descripcion')) {
                throw ValidationException::withMessages(['archivo' => 'Para cambiar de empresa, carga una descripción nueva o elimina la descripción adjunta.']);
            }
            if ($ruta || $request->boolean('quitar_descripcion')) {
                $archivos->retirar($puesto->descripcion_pdf_ruta);
                $puesto->descripcion_pdf_ruta = $ruta;
                $puesto->descripcion_pdf_nombre = $nombre;
            }
            $puesto->fill($data)->save();

            return $puesto;
        };

        if (! $request->hasFile('archivo')) {
            return DB::transaction(fn () => $persistir());
        }

        try {
            return $archivos->guardar(
                'empresas/empresa-'.$data['empresa_id'].'/puestos',
                $request->file('archivo'),
                ['application/pdf'],
                $persistir,
            );
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['archivo' => 'No se pudo guardar la descripción del puesto. Inténtalo de nuevo.']);
        }
    }

    private function validatedData(Request $request): array
    {
        return $request->validate([
            'empresa_id' => ['required', 'integer', 'exists:empresas,id'],
            'nombre' => ['required', 'string', 'max:255'],
            'activo' => ['required', 'boolean'],
            'archivo' => DocumentosPrivadosService::reglasArchivo('pdf', false),
            'quitar_descripcion' => ['sometimes', 'boolean'],
        ], [
            'empresa_id.required' => 'Selecciona la empresa.',
            'nombre.required' => 'Escribe el nombre del puesto.',
            'activo.required' => 'Selecciona el estatus del puesto.',
        ]);
    }
}
