<?php

namespace App\Services;

use App\Models\Personal;
use App\Models\PersonalDocumento;
use Illuminate\Http\UploadedFile;

class PersonalDocumentosService
{
    public function __construct(private DocumentosPrivadosService $archivos) {}

    public static function reglasArchivo(): array
    {
        return DocumentosPrivadosService::reglasArchivo('pdf,jpg,jpeg,png,webp');
    }

    public function descargar(PersonalDocumento $documento)
    {
        return $this->archivos->responder($documento->ruta_privada, $documento->nombre_original, $documento->mime, true);
    }

    public function guardar(Personal $empleado, UploadedFile $archivo, int $usuario, array $datos): PersonalDocumento
    {
        return $this->archivos->guardar(
            'personal/expedientes/empresa-'.$empleado->empresa_id.'/personal-'.$empleado->id,
            $archivo,
            ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'],
            fn ($ruta, $nombre, $mime) => PersonalDocumento::create([
                'empresa_id' => $empleado->empresa_id,
                'personal_id' => $empleado->id,
                'ruta_privada' => $ruta,
                'nombre_original' => $nombre,
                'mime' => $mime,
                'tamano' => $archivo->getSize(),
                'cargado_por' => $usuario,
            ] + $datos),
        );
    }
}
