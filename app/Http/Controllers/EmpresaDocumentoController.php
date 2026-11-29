<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesCompanyCatalogs;
use App\Models\Empresa;
use App\Services\DocumentosPrivadosService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class EmpresaDocumentoController extends Controller
{
    use ManagesCompanyCatalogs;

    public function guardar(Request $request, int $empresa, DocumentosPrivadosService $archivos)
    {
        $company = $this->manageableCompany($request, $empresa);

        $datos = $request->validateWithBag('institucionales', [
            'tipo' => ['required', 'string', Rule::in(collect(config('documentos_institucionales'))->collapse()->keys()->all())],
            'archivo' => DocumentosPrivadosService::reglasArchivo('pdf'),
        ]);

        try {
            $archivos->guardar(
                'empresas/empresa-'.$company->id.'/institucionales',
                $request->file('archivo'),
                ['application/pdf'],
                function ($ruta, $nombre) use ($company, $datos, $request) {
                    $empresa = Empresa::query()->lockForUpdate()->findOrFail($company->id);

                    return $empresa->documentosInstitucionales()->create([
                        'tipo' => $datos['tipo'],
                        'ruta_privada' => $ruta,
                        'nombre_original' => $nombre,
                        'cargado_por' => $request->user()->id,
                    ]);
                },
            );
        } catch (ValidationException $error) {
            throw $error->errorBag('institucionales');
        } catch (Throwable $error) {
            report($error);

            return $this->pestana($company)->withErrors(['archivo' => 'No se pudo guardar el documento. Inténtalo de nuevo.'], 'institucionales');
        }

        return $this->pestana($company)->with('status', 'Documento cargado correctamente.');
    }

    public function archivo(Request $request, int $empresa, int $documento, string $accion, DocumentosPrivadosService $archivos)
    {
        $doc = $this->manageableCompany($request, $empresa)->documentosInstitucionales()->findOrFail($documento);

        return $archivos->responder($doc->ruta_privada, $doc->nombre_original, 'application/pdf', $accion === 'descargar');
    }

    public function eliminar(Request $request, int $empresa, int $documento, DocumentosPrivadosService $archivos)
    {
        $company = $this->manageableCompany($request, $empresa);
        DB::transaction(function () use ($company, $documento, $archivos) {
            Empresa::query()->lockForUpdate()->findOrFail($company->id);
            $doc = $company->documentosInstitucionales()->lockForUpdate()->findOrFail($documento);
            $doc->delete();
            $archivos->retirar($doc->ruta_privada);
        });

        return $this->pestana($company)->with('status', 'Documento eliminado correctamente.');
    }

    private function pestana(Empresa $company)
    {
        return redirect()->route('empresas.edit', ['empresa' => $company, 'tab' => 'documentos']);
    }
}
