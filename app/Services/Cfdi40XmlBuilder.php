<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\IntentoPago;
use CfdiUtils\Certificado\Certificado;
use CfdiUtils\CfdiCreator40;
use CfdiUtils\XmlResolver\XmlResolver;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class Cfdi40XmlBuilder
{
    public function build(
        IntentoPago $payment,
        Empresa $company,
        array $amounts,
        int $folio,
        string $usoCfdi,
        string $formaPago,
    ): string {
        $issuer = config('constantes.emisor', []);
        $invoice = config('constantes.facturacion', []);
        $concept = config('constantes.concepto_factura', []);
        $diskName = (string) ($invoice['disco_csd'] ?? 'local');
        $directory = trim((string) ($invoice['directorio_csd'] ?? 'csd'), '/');
        $disk = Storage::disk($diskName);
        $files = $disk->files($directory);
        $certificates = array_values(array_filter($files, fn (string $path) => str_ends_with(strtolower($path), '.cer')));
        $privateKeys = array_values(array_filter($files, fn (string $path) => str_ends_with(strtolower($path), '.key.pem')));

        if (count($certificates) !== 1 || count($privateKeys) !== 1) {
            throw new RuntimeException('Configura un solo certificado .cer y una sola llave .key.pem en el directorio privado del CSD.');
        }

        $certificatePath = $disk->path($certificates[0]);
        $privateKeyPath = $disk->path($privateKeys[0]);
        $certificate = new Certificado($certificatePath);
        $expectedRfc = strtoupper(trim((string) ($issuer['rfc'] ?? '')));

        if (strtoupper($certificate->getRfc()) !== $expectedRfc) {
            throw new RuntimeException('El RFC del CSD no coincide con el RFC del emisor configurado.');
        }
        if ($certificate->getValidFrom() > now()->timestamp || $certificate->getValidTo() < now()->timestamp) {
            throw new RuntimeException('El CSD del emisor no está vigente a la fecha.');
        }

        $password = (string) config('services.sifei.password_csd_emisor', '');
        if ($password === '') {
            throw new RuntimeException('Falta configurar la contraseña privada del CSD del emisor.');
        }

        $rate = (int) config('constantes.tasa_iva', 16);
        $creator = new CfdiCreator40([
            'Version' => '4.0',
            'Serie' => (string) ($invoice['serie'] ?? 'H'),
            'Folio' => (string) $folio,
            'Fecha' => now()->format('Y-m-d\TH:i:s'),
            'SubTotal' => $amounts['subtotal'],
            'Moneda' => strtoupper((string) $payment->moneda),
            'Total' => $amounts['total'],
            'TipoDeComprobante' => (string) ($invoice['tipo_comprobante'] ?? 'I'),
            'Exportacion' => (string) ($invoice['exportacion'] ?? '01'),
            'MetodoPago' => (string) ($invoice['metodo_pago'] ?? 'PUE'),
            'FormaPago' => $formaPago,
            'LugarExpedicion' => (string) ($issuer['codigo_postal'] ?? ''),
        ], $certificate, $this->satXmlResolver());

        $comprobante = $creator->comprobante();
        $comprobante->addEmisor([
            'RegimenFiscal' => (string) ($issuer['regimen_clave'] ?? ''),
        ]);
        $comprobante->addReceptor([
            'Rfc' => strtoupper(trim((string) $company->rfc)),
            'Nombre' => mb_strtoupper(trim((string) $company->razon_social), 'UTF-8'),
            'DomicilioFiscalReceptor' => trim((string) $company->domicilio_codigo_postal),
            'RegimenFiscalReceptor' => (string) $company->regimen_fiscal,
            'UsoCFDI' => $usoCfdi,
        ]);

        $comprobante->addConcepto([
            'ClaveProdServ' => (string) ($concept['clave_prod_serv'] ?? ''),
            'Cantidad' => '1',
            'ClaveUnidad' => (string) ($concept['clave_unidad'] ?? ''),
            'Unidad' => (string) ($concept['unidad'] ?? ''),
            'Descripcion' => (string) ($concept['descripcion'] ?? ''),
            'ValorUnitario' => $amounts['subtotal'],
            'Importe' => $amounts['subtotal'],
            'ObjetoImp' => (string) ($concept['objeto_impuesto'] ?? ''),
        ])->addTraslado([
            'Base' => $amounts['subtotal'],
            'Impuesto' => '002',
            'TipoFactor' => 'Tasa',
            'TasaOCuota' => number_format($rate / 100, 6, '.', ''),
            'Importe' => $amounts['iva'],
        ]);

        $creator->addSumasConceptos(null, 2);
        $creator->addSello('file://' . $privateKeyPath, $password);
        $creator->moveSatDefinitionsToComprobante();

        if ($creator->validate()->hasErrors()) {
            throw new RuntimeException('El CFDI no superó las validaciones estructurales de CFDI 4.0.');
        }

        return $creator->asXml();
    }

    private function satXmlResolver(): XmlResolver
    {
        $path = storage_path('app/private/cfdi/sat-resources');
        if (File::isDirectory($path)) {
            return new XmlResolver($path);
        }

        $temporaryPath = $path . '-' . Str::uuid();

        try {
            if (!File::makeDirectory($temporaryPath, 0750, true, true)) {
                throw new RuntimeException('No se pudo crear el directorio temporal de recursos del SAT.');
            }

            $resolver = new XmlResolver($temporaryPath);
            $resolver->resolveCadenaOrigenLocation('4.0');
            $resolver->resolve('http://www.sat.gob.mx/sitio_internet/cfd/4/cfdv40.xsd');

            // Publish both resources and their dependencies together.
            if (!File::moveDirectory($temporaryPath, $path) && !File::isDirectory($path)) {
                throw new RuntimeException('No se pudo guardar la caché de recursos del SAT.');
            }
        } catch (Throwable $exception) {
            report($exception);

            throw new RuntimeException('No se pudieron preparar los recursos del SAT para generar la factura. Intenta de nuevo más tarde.', 0, $exception);
        } finally {
            if (File::isDirectory($temporaryPath)) {
                File::deleteDirectory($temporaryPath);
            }
        }

        return new XmlResolver($path);
    }
}
