@extends('layouts.dashboard', ['pageTitle' => $isEdit ? 'Editar puesto' : 'Agregar puesto', 'activeSection' => 'puestos'])

@section('content')
<style>
    .page-inner { max-width:none; }
    .catalog-form-page { width:100%; }
    .catalog-form-card-heading { flex-wrap:wrap; }
    .catalog-form-back { margin-left:auto; }
    .catalog-field-error { display:block; margin-top:.35rem; color:#dc2626; font-size:.775rem; }
    .catalog-input-error { border-color:#ef4444; }
    .catalog-form-actions { display:flex; justify-content:flex-start; gap:.5rem; flex-wrap:wrap; padding-top:1.25rem; margin-top:1.25rem; border-top:1px solid var(--body-border); }
    .catalog-form-actions i { font-size:15px; }
</style>

<section class="catalog-form-page">
    <div class="card-hr">
        <div class="card-hd catalog-form-card-heading"><div><h1 class="card-title-hr">Información del puesto</h1><p class="card-subtitle-hr">Los campos marcados con * son obligatorios.</p></div><a class="btn-hr btn-outline-hr catalog-form-back" href="{{ route('puestos.index', $puesto->empresa_id ? ['empresa_id' => $puesto->empresa_id] : []) }}"><i class="{{ config('constantes.tipo_iconos') }} fa-arrow-left" aria-hidden="true"></i> Regresar</a></div>
        <div class="card-bd">
            <form method="POST" action="{{ $isEdit ? route('puestos.update', $puesto) : route('puestos.store') }}" enctype="multipart/form-data">
                @csrf @if($isEdit) @method('PUT') @endif
                <div class="row g-3">
                    <div class="col-lg-5 col-md-6">
                        <label class="form-label-hr" for="empresa_id">Empresa <span class="text-danger" aria-hidden="true">*</span></label>
                        <select class="hr-input select2 @error('empresa_id') catalog-input-error @enderror" id="empresa_id" name="empresa_id" required>
                            <option value="">Selecciona una empresa</option>
                            @foreach($companies as $company)<option value="{{ $company->id }}" @selected((string) old('empresa_id', $puesto->empresa_id ?? $selectedCompanyId ?? request('empresa_id')) === (string) $company->id)>{{ $company->nombre }}</option>@endforeach
                        </select>
                        @error('empresa_id')<span class="catalog-field-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="col-lg-5 col-md-6">
                        <label class="form-label-hr" for="nombre">Puesto <span class="text-danger" aria-hidden="true">*</span></label>
                        <input class="hr-input @error('nombre') catalog-input-error @enderror" id="nombre" name="nombre" type="text" value="{{ old('nombre', $puesto->nombre) }}" maxlength="255" required>
                        @error('nombre')<span class="catalog-field-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="col-lg-2 col-md-6">
                        <label class="form-label-hr" for="activo">Estatus <span class="text-danger" aria-hidden="true">*</span></label>
                        <select class="hr-input select2 @error('activo') catalog-input-error @enderror" id="activo" name="activo" required>
                            <option value="1" @selected((string) old('activo', $puesto->exists ? (int) $puesto->activo : 1) === '1')>Activo</option>
                            <option value="0" @selected((string) old('activo', $puesto->exists ? (int) $puesto->activo : 1) === '0')>Inactivo</option>
                        </select>
                        @error('activo')<span class="catalog-field-error">{{ $message }}</span>@enderror
                    </div>
                </div>
                <div class="mt-3">
                    <label class="form-label-hr" for="puesto-descripcion-pdf">Descripción del puesto (PDF)</label>
                    <input class="hr-input" id="puesto-descripcion-pdf" type="file" name="archivo" accept=".pdf,application/pdf" aria-describedby="puesto-descripcion-ayuda">
                    <small class="form-text" id="puesto-descripcion-ayuda">Opcional. Máximo {{ number_format(config('filesystems.personal_document_max_kb', 10240) / 1024, 0) }} MB.</small>
                    @error('archivo')<span class="catalog-field-error">{{ $message }}</span>@enderror
                    @if($puesto->descripcion_pdf_ruta)
                        <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                            <span class="text-break">{{ $puesto->descripcion_pdf_nombre }}</span>
                            @include('documentos.acciones', [
                                'nombre' => $puesto->descripcion_pdf_nombre,
                                'ver' => route('puestos.descripcion', [$puesto, 'ver']),
                                'descargar' => route('puestos.descripcion', [$puesto, 'descargar']),
                            ])
                        </div>
                        <label class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" name="quitar_descripcion" value="1" @checked(old('quitar_descripcion'))>
                            Eliminar descripción adjunta
                        </label>
                    @endif
                </div>
                <div class="catalog-form-actions">
                    <button class="btn-hr btn-primary-hr" type="submit"><i class="{{ config('constantes.tipo_iconos') }} fa-floppy-disk" aria-hidden="true"></i> {{ $isEdit ? 'Guardar cambios' : 'Guardar puesto' }}</button>
                    <a class="btn-hr btn-outline-hr" href="{{ route('puestos.index', $puesto->empresa_id ? ['empresa_id' => $puesto->empresa_id] : []) }}">Cancelar</a>
                </div>
            </form>
        </div>
    </div>
</section>
@endsection
