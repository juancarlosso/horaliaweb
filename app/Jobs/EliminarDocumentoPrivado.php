<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class EliminarDocumentoPrivado implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [60, 300, 1800];

    public function __construct(private string $ruta) {}

    public function handle(): void
    {
        if (! Storage::disk('wasabi')->delete($this->ruta)) {
            throw new RuntimeException('No se pudo retirar un documento privado de Wasabi.');
        }
    }
}
