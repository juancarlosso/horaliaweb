<?php

namespace App\Http\Controllers;

use App\Helper\Wasabi;
use App\Http\Controllers\Concerns\ManagesCompanyCatalogs;
use App\Services\DocumentosPrivadosService;
use App\Models\Empresa;
use App\Models\UserEmpresa;
use App\Services\StripeCardService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Throwable;

class EmpresaController extends Controller
{
    use ManagesCompanyCatalogs;

    public function index(Request $request)
    {
        $user = $request->user();
        $isAdmin = (int) $user->profile === 1;
        $query = Empresa::query();
        $query->withCount('personal');
        if (!$isAdmin) {
            $query->whereHas('usuarios', fn ($users) => $users->where('users.id', $user->id));
        }
        $empresas = $query->orderBy('nombre')->get();
        $manageableIds = $isAdmin
            ? []
            : $user->empresas()->wherePivot('control_total', true)->pluck('empresas.id')->map(fn ($id) => (int) $id)->all();

        return view('empresas.index', [
            'empresas' => $empresas,
            'isAdmin' => $isAdmin,
            'manageableIds' => $manageableIds,
            'canCreate' => $isAdmin || $user->empresas()->wherePivot('control_total', true)->exists(),
            'navigation' => DashboardController::navigation(),
            'activeSection' => 'empresas',
        ]);
    }

    public function create(Request $request)
    {
        $this->authorizeCompanyCreation($request);

        return view('empresas.form', [
            'empresa' => new Empresa([
                'minutos_tolerancia_entrada' => 10,
                'metros_distancia_entrada' => 20,
                'incluir_pausas_tiempo_trabajado' => false,
            ]),
            'isEdit' => false,
            'entidadesFederativas' => config('constantes.entidades_federativas'),
            'regimenesFiscales' => config('constantes.regimenes_fiscales'),
            'navigation' => DashboardController::navigation(),
            'activeSection' => 'empresas',
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeCompanyCreation($request);
        $data = $this->validatedData($request);
        try {
            $logoPath = $request->hasFile('logo')
                ? Wasabi::upload('empresas/logos', $request->file('logo'))
                : null;
        } catch (Throwable $exception) {
            report($exception);

            return back()->withInput()->withErrors(['logo' => 'No se pudo guardar el logotipo. Inténtalo de nuevo.']);
        }
        if ($request->hasFile('logo') && !$logoPath) {
            return back()->withInput()->withErrors(['logo' => 'No se pudo guardar el logotipo. Inténtalo de nuevo.']);
        }

        try {
            DB::transaction(function () use ($request, $data, $logoPath) {
                $empresa = Empresa::create($data + ['logo' => $logoPath]);

                if ((int) $request->user()->profile !== 1) {
                    UserEmpresa::create([
                        'user_id' => $request->user()->id,
                        'empresa_id' => $empresa->id,
                        'control_total' => true,
                    ]);
                }
            });
        } catch (Throwable $exception) {
            $this->deleteLogo($logoPath);
            throw $exception;
        }

        return redirect()->route('empresas.index')->with('status', 'La empresa se creó correctamente.');
    }

    public function edit(Request $request, int $empresa)
    {
        $record = $this->manageableCompany($request, $empresa);

        return view('empresas.form', [
            'empresa' => $record,
            'documentosInstitucionales' => $record->documentosInstitucionales()->latest('id')->get()->groupBy('tipo'),
            'isEdit' => true,
            'entidadesFederativas' => config('constantes.entidades_federativas'),
            'regimenesFiscales' => config('constantes.regimenes_fiscales'),
            'navigation' => DashboardController::navigation(),
            'activeSection' => 'empresas',
        ]);
    }

    public function update(Request $request, int $empresa)
    {
        $record = $this->manageableCompany($request, $empresa);
        $data = $this->validatedData($request, $record);
        $oldLogoPath = $record->logo;
        try {
            $newLogoPath = $request->hasFile('logo')
                ? Wasabi::upload('empresas/logos', $request->file('logo'))
                : null;
        } catch (Throwable $exception) {
            report($exception);

            return back()->withInput()->withErrors(['logo' => 'No se pudo guardar el logotipo. Inténtalo de nuevo.']);
        }
        if ($request->hasFile('logo') && !$newLogoPath) {
            return back()->withInput()->withErrors(['logo' => 'No se pudo guardar el logotipo. Inténtalo de nuevo.']);
        }

        try {
            DB::transaction(function () use ($record, $data, $newLogoPath) {
                $locked = Empresa::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                $locked->fill($data);
                if ($newLogoPath) {
                    $locked->logo = $newLogoPath;
                }
                $locked->save();
            });
        } catch (Throwable $exception) {
            $this->deleteLogo($newLogoPath);
            throw $exception;
        }

        if ($newLogoPath && $oldLogoPath !== $newLogoPath) {
            $this->deleteLogo($oldLogoPath);
        }

        return redirect()->route('empresas.index')->with('status', 'La empresa se actualizó correctamente.');
    }

    public function destroy(Request $request, int $empresa, StripeCardService $stripe, DocumentosPrivadosService $documentos)
    {
        $record = $this->manageableCompany($request, $empresa);
        if (DB::table('personal')->where('empresa_id', $record->id)->exists()) {
            return redirect()->route('empresas.index')->with(
                'error',
                'Esta empresa conserva registros de personal e historial. La eliminación definitiva requiere una solicitud a Solventia y revisión de las obligaciones de conservación.'
            );
        }
        $personalIds = DB::table('personal')->where('empresa_id', $record->id)->pluck('id');
        $attemptIds = DB::table('intentos_pago')->where('empresa_id', $record->id)->pluck('id');
        $attendancePhotos = DB::table('asistencias')
            ->join('personal', 'personal.id', '=', 'asistencias.personal_id')
            ->where('personal.empresa_id', $record->id)
            ->get(['asistencias.foto_entrada', 'asistencias.foto_salida'])
            ->flatMap(fn ($row) => [$row->foto_entrada, $row->foto_salida]);
        $personalPhotos = DB::table('personal')->where('empresa_id', $record->id)->pluck('foto');
        $invoiceFiles = DB::table('facturas')->whereIn('intento_pago_id', $attemptIds)
            ->get(['xml_path', 'pdf_path', 'xml_staging_path', 'pdf_staging_path'])
            ->flatMap(fn ($row) => [$row->xml_path, $row->pdf_path, $row->xml_staging_path, $row->pdf_staging_path]);
        $logoPath = $record->logo;

        try {
            // Remove the company's saved payment methods at Stripe before deleting its local customer.
            $stripe->deleteCustomer($record);

            DB::transaction(function () use ($record, $personalIds, $attemptIds, $documentos) {
                Empresa::query()->lockForUpdate()->findOrFail($record->id);
                $paths = $record->documentosInstitucionales()->pluck('ruta_privada')
                    ->merge($record->puestos()->whereNotNull('descripcion_pdf_ruta')->pluck('descripcion_pdf_ruta'));
                foreach ($paths as $path) {
                    $documentos->retirar($path);
                }

                DB::table('facturas')->whereIn('intento_pago_id', $attemptIds)->delete();
                DB::table('users_empresas')->where('empresa_id', $record->id)->delete();

                // Employee accounts with no other company association belong only to this company.
                $companyOnlyUserIds = DB::table('users')
                    ->whereIn('personal_id', $personalIds)
                    ->whereNotIn('id', function ($query) use ($record) {
                        $query->select('user_id')->from('users_empresas')->where('empresa_id', '!=', $record->id);
                    })
                    ->pluck('id');
                if ($companyOnlyUserIds->isNotEmpty()) {
                    $companyOnlyUserEmails = DB::table('users')->whereIn('id', $companyOnlyUserIds)->pluck('email');
                    DB::table('sessions')->whereIn('user_id', $companyOnlyUserIds)->delete();
                    DB::table('password_reset_tokens')->whereIn('email', $companyOnlyUserEmails)->delete();
                    DB::table('users')->whereIn('id', $companyOnlyUserIds)->delete();
                }

                DB::table('intentos_pago')->whereIn('id', $attemptIds)->delete();
                $record->delete();
            });
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('empresas.index')->with(
                'error',
                'No se pudo completar la eliminación y los datos locales de la empresa siguen en Horalia. Si ya tenía cliente de Stripe, verifica su estado antes de reintentar.'
            );
        }

        $cleanupPaths = collect([$logoPath])->merge($personalPhotos)->merge($attendancePhotos)->merge($invoiceFiles)->filter()->unique();
        $cleanupFailed = false;
        foreach ($cleanupPaths as $path) {
            try {
                $deleted = str_starts_with($path, 'storage/')
                    ? Storage::disk('public')->delete(substr($path, strlen('storage/')))
                    : (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
                        ? true
                        : (str_starts_with($path, 'facturas/staging/')
                            ? Storage::disk('local')->delete($path)
                            : (str_starts_with($path, 'empresas/logos/')
                                ? Storage::disk('public')->delete($path)
                                : Storage::disk('wasabi')->delete($path))));
                $cleanupFailed = !$deleted || $cleanupFailed;
            } catch (Throwable $exception) {
                report($exception);
                $cleanupFailed = true;
            }
        }

        if ($cleanupFailed) {
            return redirect()->route('empresas.index')->with(
                'warning',
                'La empresa y sus registros se eliminaron, pero algunos archivos asociados no pudieron borrarse del almacenamiento.'
            );
        }

        return redirect()->route('empresas.index')->with('status', 'La empresa se eliminó correctamente.');
    }

    private function validatedData(Request $request, ?Empresa $empresa = null): array
    {
        $uniqueRfc = Rule::unique('empresas', 'rfc');
        if ($empresa) {
            $uniqueRfc->ignore($empresa->id);
        }

        $regimenes = config('constantes.regimenes_fiscales');

        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:255'],
            'rfc' => [
                'nullable', 'string', 'min:12', 'max:13',
                $uniqueRfc,
            ],
            'razon_social' => ['nullable', 'string', 'max:255'],
            'domicilio_calle' => ['nullable', 'string', 'max:255'],
            'domicilio_numero_exterior' => ['nullable', 'string', 'max:30'],
            'domicilio_numero_interior' => ['nullable', 'string', 'max:30'],
            'domicilio_colonia' => ['nullable', 'string', 'max:150'],
            'domicilio_codigo_postal' => ['nullable', 'regex:/^\d{5}$/'],
            'domicilio_municipio' => ['nullable', 'string', 'max:150'],
            'domicilio_ciudad' => ['nullable', 'string', 'max:150'],
            'domicilio_estado' => ['nullable', Rule::in(config('constantes.entidades_federativas'))],
            'regimen_fiscal' => ['nullable', Rule::in(array_keys($regimenes))],
            'correo_facturacion' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:100'],
            'minutos_tolerancia_entrada' => ['required', 'integer', 'min:1'],
            'metros_distancia_entrada' => ['required', 'integer', 'min:1'],
            'restringir_checadas_fuera_rango' => ['sometimes', 'boolean'],
            'incluir_pausas_tiempo_trabajado' => ['required', 'boolean'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'nombre.required' => 'Escribe el nombre de la empresa.',
            'rfc.min' => 'El RFC debe tener entre 12 y 13 caracteres.',
            'rfc.max' => 'El RFC debe tener entre 12 y 13 caracteres.',
            'rfc.unique' => 'Ya existe una empresa con ese RFC.',
            'razon_social.max' => 'La razón social no puede exceder 255 caracteres.',
            'domicilio_calle.max' => 'La calle no puede exceder 255 caracteres.',
            'domicilio_numero_exterior.max' => 'El número exterior no puede exceder 30 caracteres.',
            'domicilio_numero_interior.max' => 'El número interior no puede exceder 30 caracteres.',
            'domicilio_colonia.max' => 'La colonia no puede exceder 150 caracteres.',
            'domicilio_codigo_postal.regex' => 'El código postal fiscal debe contener exactamente 5 dígitos.',
            'domicilio_municipio.max' => 'La alcaldía o municipio no puede exceder 150 caracteres.',
            'domicilio_ciudad.max' => 'La ciudad no puede exceder 150 caracteres.',
            'domicilio_estado.in' => 'Selecciona una entidad federativa válida.',
            'regimen_fiscal.in' => 'Selecciona una clave del catálogo de regímenes fiscales.',
            'correo_facturacion.email' => 'Escribe un correo de facturación válido.',
            'correo_facturacion.max' => 'El correo de facturación no puede exceder 255 caracteres.',
            'telefono.max' => 'El teléfono no puede exceder 100 caracteres.',
            'minutos_tolerancia_entrada.integer' => 'Los minutos de tolerancia deben ser un número entero.',
            'minutos_tolerancia_entrada.required' => 'Indica los minutos de tolerancia.',
            'minutos_tolerancia_entrada.min' => 'Los minutos de tolerancia deben ser al menos 1.',
            'metros_distancia_entrada.integer' => 'Los metros de tolerancia deben ser un número entero.',
            'metros_distancia_entrada.required' => 'Indica los metros de tolerancia.',
            'metros_distancia_entrada.min' => 'Los metros de tolerancia deben ser al menos 1.',
            'logo.image' => 'Selecciona un archivo de imagen válido para el logotipo.',
            'logo.mimes' => 'El logotipo debe estar en formato JPG, PNG o WebP.',
            'logo.max' => 'El logotipo no puede pesar más de 5 MB.',
        ]);

        $data['nombre'] = trim($data['nombre']);
        $data['rfc'] = isset($data['rfc']) && trim($data['rfc']) !== '' ? mb_strtoupper(trim($data['rfc'])) : null;
        if (!$data['rfc']) {
            $data['rfc'] = $empresa?->rfc ?: $this->generatePlaceholderRfc();
        }
        $data['razon_social'] = isset($data['razon_social']) && trim($data['razon_social']) !== '' ? trim($data['razon_social']) : null;
        foreach (['domicilio_calle', 'domicilio_numero_exterior', 'domicilio_numero_interior', 'domicilio_colonia', 'domicilio_codigo_postal', 'domicilio_municipio', 'domicilio_ciudad', 'domicilio_estado', 'regimen_fiscal', 'correo_facturacion'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]) === '' ? null : trim($data[$field]);
            }
        }
        unset($data['logo']);

        return $data;
    }

    private function generatePlaceholderRfc(): string
    {
        do {
            $rfc = 'FAL' . now()->format('ymd') . Str::upper(Str::random(3));
        } while (Empresa::query()->where('rfc', $rfc)->exists());

        return $rfc;
    }

    private function authorizeCompanyCreation(Request $request): void
    {
        $user = $request->user();
        abort_unless(
            (int) $user->profile === 1 || $user->empresas()->wherePivot('control_total', true)->exists(),
            403
        );
    }

    private function deleteLogo(?string $path): void
    {
        if ($path && str_starts_with($path, 'empresas/logos/')) {
            Storage::disk('public')->delete($path);
        } elseif ($path) {
            Storage::disk('wasabi')->delete($path);
        }
    }
}
