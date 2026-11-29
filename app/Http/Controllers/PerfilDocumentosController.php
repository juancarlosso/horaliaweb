<?php

namespace App\Http\Controllers;

use App\Models\Personal;
use App\Services\DocumentosPrivadosService;
use App\Services\PerfilPersonalService;
use Illuminate\Http\Request;

class PerfilDocumentosController extends Controller
{
    public function __construct(private PerfilPersonalService $perfil) {}

    public function institucional(Request $request, int $documento, string $accion, DocumentosPrivadosService $archivos)
    {
        $doc = $this->personal($request)->empresa->documentosInstitucionales()->findOrFail($documento);

        return $archivos->responder($doc->ruta_privada, $doc->nombre_original, 'application/pdf', $accion === 'descargar');
    }

    public function documentoPersonal(Request $request, int $documento, string $accion, DocumentosPrivadosService $archivos)
    {
        $doc = $this->perfil->expediente($this->personal($request))->findOrFail($documento);

        return $archivos->responder($doc->ruta_privada, $doc->nombre_original, $doc->mime, $accion === 'descargar');
    }

    public function descripcion(Request $request, int $puesto, string $accion, DocumentosPrivadosService $archivos)
    {
        $personal = $this->personal($request);
        $actual = $personal->puesto()->where('empresa_id', $personal->empresa_id)
            ->whereNotNull('descripcion_pdf_ruta')->findOrFail($puesto);

        return $archivos->responder($actual->descripcion_pdf_ruta, $actual->descripcion_pdf_nombre, 'application/pdf', $accion === 'descargar');
    }

    private function personal(Request $request): Personal
    {
        $personal = $this->perfil->personalDe($request->user());
        abort_unless($personal, 403);

        return $personal;
    }
}
