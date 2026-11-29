<?php

namespace App\Services;

use App\Helper\Wasabi;
use App\Jobs\EliminarDocumentoPrivado;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

class DocumentosPrivadosService
{
    public static function reglasArchivo(string $formatos, bool $obligatorio = true): array
    {
        return [$obligatorio ? 'required' : 'nullable', 'file', 'mimes:'.$formatos, 'max:'.(int) config('filesystems.personal_document_max_kb', 10240)];
    }

    public function guardar(string $carpeta, UploadedFile $archivo, array $mimes, Closure $persistir)
    {
        $nombre = Str::limit(preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $archivo->getClientOriginalName()))) ?? '', 255, '');
        if ($nombre === '' || $nombre === '.' || $nombre === '..') {
            throw ValidationException::withMessages(['archivo' => 'El nombre del archivo no es válido.']);
        }

        $mime = $archivo->getMimeType();
        if (! in_array($mime, $mimes, true)) {
            throw ValidationException::withMessages(['archivo' => 'El contenido del archivo no es un formato permitido.']);
        }

        $ruta = null;
        try {
            $ruta = Wasabi::uploadWithOriginalName($carpeta, $archivo, $nombre);
            if (! $ruta || ! Storage::disk('wasabi')->exists($ruta)) {
                throw new RuntimeException('Wasabi no confirmó la carga.');
            }

            return DB::transaction(fn () => $persistir($ruta, $nombre, $mime));
        } catch (Throwable $error) {
            if ($ruta) {
                $this->eliminar($ruta);
            }

            throw $error;
        }
    }

    public function responder(string $ruta, string $nombre, string $mime, bool $descargar = false)
    {
        $disk = Storage::disk('wasabi');
        try {
            $disponible = $disk->exists($ruta);
            $contenido = $disponible ? $disk->get($ruta) : null;
        } catch (Throwable $error) {
            report($error);
            abort(503, 'El almacenamiento no está disponible. Inténtalo de nuevo.');
        }
        abort_unless(is_string($contenido), 404, 'El archivo ya no está disponible.');
        $nombre = str_replace(['/', '\\'], '-', preg_replace('/[\x00-\x1F\x7F]/u', '', $nombre) ?? '');
        $alternativo = preg_replace('/[^\x20-\x7E]|%/', '_', Str::ascii($nombre));

        return response($contenido, 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($contenido),
            'Content-Disposition' => HeaderUtils::makeDisposition($descargar ? 'attachment' : 'inline', $nombre ?: 'documento', $alternativo ?: 'documento'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function retirar(?string $ruta): void
    {
        if (! $ruta) {
            return;
        }

        DB::afterCommit(fn () => $this->eliminar($ruta));
    }

    private function eliminar(string $ruta): void
    {
        try {
            (new EliminarDocumentoPrivado($ruta))->handle();
        } catch (Throwable $error) {
            report($error);
            try {
                EliminarDocumentoPrivado::dispatch($ruta)->beforeCommit();
            } catch (Throwable $queueError) {
                report($queueError);
            }
        }
    }
}
