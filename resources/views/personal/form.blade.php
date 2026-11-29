@extends('layouts.dashboard', ['pageTitle' => $isEdit ? 'Editar personal' : 'Agregar personal', 'activeSection' => 'personal'])

@section('content')
@php
    $dayNumbers = array_keys($days);
    $savedDays = $isEdit
        ? $horariosSeleccionados->keys()->map(fn ($number) => $dayNumbers[(int) $number - 1] ?? null)->filter()->values()->all()
        : [];
    $selectedDays = (array) old('laborados', $savedDays);
    $selectedCompany = old('empresa_id', $selectedCompanyId ?? $empleado->empresa_id);
    $selectedCenter = old('centro_id', $empleado->centro_id);
    $selectedDepartment = old('departamento_id', $empleado->departamento_id);
    $selectedPosition = old('puesto_id', $empleado->puesto_id);
    $personalProfiles = config('constantes.perfilesPersonal', []);
    $selectedProfile = old('profile', $empleado->usuario?->profile ?? data_get($personalProfiles, 'empleado_regular.id'));
    $centerOptionsJson = $centros->map(fn ($center) => ['id' => $center->id, 'empresa_id' => $center->empresa_id, 'nombre' => $center->nombre])->values()->toJson();
    $departmentOptionsJson = $departamentos->map(fn ($department) => ['id' => $department->id, 'empresa_id' => $department->empresa_id, 'nombre' => $department->nombre])->values()->toJson();
    $positionOptionsJson = $puestos->map(fn ($position) => ['id' => $position->id, 'empresa_id' => $position->empresa_id, 'nombre' => $position->nombre])->values()->toJson();
    $scheduleOptionsJson = $horarios->map(fn ($schedule) => ['id' => $schedule->id, 'empresa_id' => $schedule->empresa_id, 'nombre' => $schedule->nombre_horario, 'entrada' => substr($schedule->hora_entrada, 0, 5), 'salida' => substr($schedule->hora_salida, 0, 5), 'dia_siguiente' => substr((string) $schedule->hora_salida, 0, 8) <= substr((string) $schedule->hora_entrada, 0, 8)])->values()->toJson();
@endphp
<style>
    .page-inner { max-width:none; }
    .personal-page { width:100%; }
    .personal-form-card-heading { flex-wrap:wrap; }
    .personal-form-heading-actions { display:flex; flex-wrap:wrap; justify-content:flex-end; gap:.5rem; margin-left:auto; }
    .personal-error { margin-bottom:1rem; padding:.75rem 1rem; border:1px solid rgba(239,68,68,.2); border-radius:.625rem; color:#b42318; background:rgba(239,68,68,.07); font-size:.845rem; }
    .personal-field-error { display:block; margin-top:.35rem; color:#dc2626; font-size:.775rem; }
    .personal-input-error { border-color:#ef4444; }
    .personal-field-label { display:flex; align-items:center; gap:.4rem; }
    .personal-info-button { display:inline-grid; place-items:center; width:1.25rem; height:1.25rem; padding:0; border:0; border-radius:50%; color:var(--body-text-muted); background:transparent; cursor:pointer; }
    .personal-info-button:hover,.personal-info-button:focus-visible { color:var(--color-primary); }
    .personal-info-button:focus-visible { outline:2px solid var(--color-primary); outline-offset:2px; }
    .personal-pin-input { position:relative; }
    .personal-pin-input .hr-input { padding-right:2.8rem; }
    .personal-pin-toggle { position:absolute; top:50%; right:.35rem; display:grid; place-items:center; width:2.1rem; height:2.1rem; padding:0; transform:translateY(-50%); border:0; border-radius:.45rem; color:var(--body-text-muted); background:transparent; cursor:pointer; }
    .personal-pin-toggle:hover,.personal-pin-toggle:focus-visible { color:var(--color-primary); background:var(--color-primary-light); }
    .personal-pin-toggle:focus-visible { outline:2px solid var(--color-primary); outline-offset:1px; }
    .personal-photo-row { display:flex; align-items:center; gap:1rem; padding-bottom:1.25rem; margin-bottom:1.25rem; border-bottom:1px solid var(--body-border); }
    .personal-photo-preview { position:relative; display:grid; place-items:center; width:88px; height:88px; flex:none; overflow:hidden; border-radius:1rem; color:#fff; background:linear-gradient(135deg,#4f6ef7,#8b5cf6); font-size:1.8rem; font-weight:800; }
    .personal-photo-preview img { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; }
    .personal-photo-help { margin:.4rem 0 0; color:var(--body-text-muted); font-size:.775rem; }
    .personal-section-title { margin:1.5rem 0 .8rem; color:var(--body-text); font-size:.95rem; font-weight:750; }
    .personal-day-card { height:100%; padding:1rem; border:1px solid var(--body-border); border-radius:.8rem; background:var(--card-bg); transition:border-color .15s ease,background .15s ease; }
    .personal-day-card.is-selected { border-color:var(--color-primary); background:var(--color-primary-light); }
    .personal-day-toggle { display:flex; align-items:center; gap:.55rem; margin:0; color:var(--body-text); font-size:.875rem; font-weight:650; cursor:pointer; }
    .personal-day-toggle input { width:1rem; height:1rem; accent-color:var(--color-primary); }
    .personal-day-schedule { margin-top:.85rem; }
    .personal-day-schedule[hidden] { display:none !important; }
    .personal-form-actions { display:flex; justify-content:flex-start; gap:.5rem; flex-wrap:wrap; padding-top:1.25rem; margin-top:1.25rem; border-top:1px solid var(--body-border); }
    .personal-form-actions i { font-size:15px; }
    @media(max-width:575px) { .personal-photo-row { align-items:flex-start; } }
</style>

<section class="personal-page" data-default-tab="{{ session('activePersonalTab', $errors->has('archivo') || ($isEdit && request()->query('tab') === 'documentos') ? 'documentos' : 'general') }}">
    <div class="card-hr">
        <div class="card-hd personal-form-card-heading">
            <h1 class="card-title-hr">Información del colaborador</h1>
            <div class="personal-form-heading-actions">
            <a class="btn-hr btn-outline-hr" href="{{ route('personal.index', $selectedCompany ? ['empresa_id' => $selectedCompany] : []) }}"><i class="{{ config('constantes.tipo_iconos') }} fa-arrow-left" aria-hidden="true"></i> Regresar</a>
            @if($isEdit)
                <form method="POST" action="{{ route('personal.password.regenerate', $empleado) }}" data-confirm-regenerate-password>
                    @csrf
                    <button class="btn-hr btn-outline-hr" type="submit"><i class="{{ config('constantes.tipo_iconos') }} fa-key" aria-hidden="true"></i> Regenerar contraseña</button>
                </form>
                <form method="POST" action="{{ route('personal.pin.resend', $empleado) }}" data-confirm-resend-pin data-recipient-email="{{ $empleado->email }}">
                    @csrf
                    <button class="btn-hr btn-outline-hr" type="submit"><i class="{{ config('constantes.tipo_iconos') }} fa-envelope" aria-hidden="true"></i> Reenviar PIN</button>
                </form>
            @endif
            </div>
        </div>

    @if($errors->has('personal'))<div class="personal-error" role="alert">{{ $errors->first('personal') }}</div>@endif
    @if($errors->has('foto'))<div class="personal-error" role="alert">{{ $errors->first('foto') }}</div>@endif

        <div class="card-bd">
            <div class="tab-bar mb-1rem" role="tablist" aria-label="Secciones del expediente">
                <button class="tab-btn active" type="button" role="tab" aria-selected="true" data-personal-tab="general">Datos Generales</button>
                <button class="tab-btn" type="button" role="tab" aria-selected="false" data-personal-tab="documentos" @unless($isEdit) disabled title="Guarda al colaborador para habilitar documentos" @endunless>Documentos</button>
            </div>
            <div data-personal-panel="general">
            <form method="POST" action="{{ $isEdit ? route('personal.update', $empleado) : route('personal.store') }}" enctype="multipart/form-data" id="personal-form">
                @csrf @if($isEdit) @method('PUT') @endif
                <div class="row g-3">
                    <div class="col-lg-6 col-md-12">
                        <label class="form-label-hr" for="empresa_id">Empresa <span class="text-danger" aria-hidden="true">*</span></label>
                        <select class="hr-input select2 @error('empresa_id') personal-input-error @enderror" id="empresa_id" name="empresa_id" required>
                            <option value="">Selecciona una empresa</option>
                            @foreach($companies as $company)<option value="{{ $company->id }}" @selected((string) $selectedCompany === (string) $company->id)>{{ $company->nombre }}</option>@endforeach
                        </select>
                        @error('empresa_id')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="col-lg-6 col-md-12">
                        <label class="form-label-hr" for="centro_id">Centro de trabajo <span class="text-danger" aria-hidden="true">*</span></label>
                        <select class="hr-input select2 @error('centro_id') personal-input-error @enderror" id="centro_id" name="centro_id" required>
                            <option value="">Selecciona un centro de trabajo</option>
                            @foreach($centros as $centro)<option value="{{ $centro->id }}" data-company-id="{{ $centro->empresa_id }}" @selected((string) $selectedCenter === (string) $centro->id)>{{ $centro->nombre }}</option>@endforeach
                        </select>
                        @error('centro_id')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                </div>

                <div class="personal-photo-row mt-1rem">
                    <div class="personal-photo-preview" id="foto-preview">
                        <span>{{ mb_strtoupper(mb_substr(trim($empleado->nombre ?? ''), 0, 1)) ?: 'P' }}</span>
                        <img src="{{ $empleado->avatarUrl() }}" id="foto-preview-image" alt="Vista previa de la foto de perfil" onerror="this.remove()">
                    </div>
                    <div class="flex-grow-1">
                        <label class="form-label-hr" for="foto">Foto de perfil</label>
                        <input class="hr-input @error('foto') personal-input-error @enderror" id="foto" name="foto" type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="foto-help">
                        <p class="personal-photo-help" id="foto-help">JPG, PNG o WebP. Tamaño máximo: 5 MB.</p>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-lg-2 col-md-3">
                        <div class="form-label-hr personal-field-label"><label class="mb-0" for="codigo">Código</label><button class="personal-info-button" type="button" aria-label="Información sobre Código" data-personal-popover data-bs-placement="top" data-bs-title="Código" data-bs-content="Es el código con el que se identifica al empleado, algunas empresas lo llaman &quot;Número de Empleado&quot;, &quot;ID del empleado&quot;, etc..."><i class="{{ config('constantes.tipo_iconos') }} fa-circle-info" aria-hidden="true"></i></button></div>
                        <input class="hr-input @error('codigo') personal-input-error @enderror" id="codigo" name="codigo" type="text" value="{{ old('codigo', $empleado->codigo) }}" maxlength="100">
                        @error('codigo')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="col-lg-2 col-md-3">
                        <div class="form-label-hr personal-field-label"><label class="mb-0" for="pin">PIN del checador</label><button class="personal-info-button" type="button" aria-label="Información sobre PIN del checador" data-personal-popover data-bs-placement="top" data-bs-title="PIN del Checador" data-bs-content="Es el PIN con el que el empleado podrá marcar sus entradas, salidas y pausas en el reloj checador. Se puede capturar manualmente o dejar en blanco para que el sistema lo asigne automáticamente."><i class="{{ config('constantes.tipo_iconos') }} fa-circle-info" aria-hidden="true"></i></button></div>
                        <div class="personal-pin-input">
                            <input class="hr-input @error('pin') personal-input-error @enderror" id="pin" name="pin" type="password" inputmode="numeric" pattern="[0-9]{5}" maxlength="5" value="{{ old('pin', $empleado->pin) }}" autocomplete="off">
                            <button class="personal-pin-toggle" id="pin-visibility-toggle" type="button" aria-label="Mostrar PIN" aria-pressed="false" aria-controls="pin"><i class="{{ config('constantes.tipo_iconos') }} fa-eye" aria-hidden="true"></i></button>
                        </div>
                        @error('pin')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="col-lg-5 col-md-4">
                        <label class="form-label-hr" for="nombre">Nombre completo <span class="text-danger" aria-hidden="true">*</span></label>
                        <input class="hr-input @error('nombre') personal-input-error @enderror" id="nombre" name="nombre" type="text" value="{{ old('nombre', $empleado->nombre) }}" maxlength="255" required autocomplete="name">
                        @error('nombre')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="col-lg-3 col-md-2">
                        <label class="form-label-hr" for="sexo">Sexo</label>
                        <select class="hr-input select2 @error('sexo') personal-input-error @enderror" id="sexo" name="sexo">
                            @foreach(['masculino' => 'Masculino', 'femenino' => 'Femenino', 'otro' => 'Otro'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('sexo', $empleado->sexo ?: 'masculino') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('sexo')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                </div>

                <div class="row g-3 mt-1">
                    <div class="col-lg-6 col-md-6">
                        <label class="form-label-hr" for="departamento_id">Departamento</label>
                        <select class="hr-input select2 @error('departamento_id') personal-input-error @enderror" id="departamento_id" name="departamento_id">
                            <option value="">Selecciona un departamento</option>
                            @foreach($departamentos as $departamento)<option value="{{ $departamento->id }}" data-company-id="{{ $departamento->empresa_id }}" @selected((string) $selectedDepartment === (string) $departamento->id)>{{ $departamento->nombre }}</option>@endforeach
                        </select>
                        @error('departamento_id')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="col-lg-6 col-md-6">
                        <label class="form-label-hr" for="puesto_id">Puesto</label>
                        <select class="hr-input select2 @error('puesto_id') personal-input-error @enderror" id="puesto_id" name="puesto_id">
                            <option value="">Selecciona un puesto</option>
                            @foreach($puestos as $puesto)<option value="{{ $puesto->id }}" data-company-id="{{ $puesto->empresa_id }}" @selected((string) $selectedPosition === (string) $puesto->id)>{{ $puesto->nombre }}</option>@endforeach
                        </select>
                        @error('puesto_id')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                </div>

                <div class="row g-3 mt-1">
                    <div class="col-lg-6 col-md-7">
                        <label class="form-label-hr" for="email">Correo electrónico <span class="text-danger" aria-hidden="true">*</span></label>
                        <input class="hr-input @error('email') personal-input-error @enderror" id="email" name="email" type="email" value="{{ old('email', $empleado->email) }}" maxlength="255" autocomplete="email" required>
                        @error('email')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="col-lg-6 col-md-5">
                        <label class="form-label-hr" for="profile">Perfil <span class="text-danger" aria-hidden="true">*</span></label>
                        <select class="hr-input select2 @error('profile') personal-input-error @enderror" id="profile" name="profile" required>
                            @foreach($personalProfiles as $profile)
                                <option value="{{ $profile['id'] }}" @selected((string) $selectedProfile === (string) $profile['id'])>{{ $profile['nombre'] }}</option>
                            @endforeach
                        </select>
                        @error('profile')<span class="personal-field-error">{{ $message }}</span>@enderror
                    </div>
                </div>

                <h3 class="personal-section-title">Días y horarios laborales <span class="text-danger" aria-hidden="true">*</span></h3>
                @error('laborados')<span class="personal-field-error mb-2">{{ $message }}</span>@enderror
                <div class="row g-3">
                    @foreach($days as $day => $label)
                        @php
                            $dayNumber = $loop->index + 1;
                            $selectedSchedule = $horariosSeleccionados->get($dayNumber);
                            $selectedScheduleId = old('horarios.' . $day, $selectedSchedule?->horario_id);
                            $isChecked = in_array($day, $selectedDays, true);
                        @endphp
                        <div class="col-xl-3 col-lg-4 col-md-6">
                            <div class="personal-day-card {{ $isChecked ? 'is-selected' : '' }}" data-day-card>
                                <label class="personal-day-toggle" for="laborados_{{ $day }}">
                                    <input class="working-day-check" type="checkbox" id="laborados_{{ $day }}" name="laborados[]" value="{{ $day }}" @checked($isChecked)>
                                    {{ $label }}
                                </label>
                                <div class="personal-day-schedule" @unless($isChecked) hidden @endunless>
                                    <label class="form-label-hr" for="horario_{{ $day }}">Horario <span class="text-danger" aria-hidden="true">*</span></label>
                                    <select class="hr-input select2 schedule-select @error('horarios.' . $day) personal-input-error @enderror" id="horario_{{ $day }}" name="horarios[{{ $day }}]" data-selected="{{ $selectedScheduleId }}" @if($isChecked) required @endif>
                                        <option value="">Selecciona un horario</option>
                                        @foreach($horarios as $horario)
                                            <option value="{{ $horario->id }}" data-company-id="{{ $horario->empresa_id }}" @selected((string) $selectedScheduleId === (string) $horario->id)>{{ $horario->nombre_horario }} · {{ substr($horario->hora_entrada, 0, 5) }}–{{ substr($horario->hora_salida, 0, 5) }}@if(substr((string) $horario->hora_salida, 0, 8) <= substr((string) $horario->hora_entrada, 0, 8)) (día siguiente)@endif</option>
                                        @endforeach
                                    </select>
                                    @error('horarios.' . $day)<span class="personal-field-error">{{ $message }}</span>@enderror
                                    <label class="form-label-hr mt-2" for="modalidad_{{ $day }}">Modalidad de trabajo</label>
                                    <select class="hr-input select2 modality-select" id="modalidad_{{ $day }}" name="modalidades[{{ $day }}]" @unless($isChecked) disabled @endunless>
                                        <option value="PRESENCIAL" @selected(old('modalidades.' . $day, $selectedSchedule?->modalidad ?? 'PRESENCIAL') === 'PRESENCIAL')>Presencial</option>
                                        <option value="HOME_OFFICE" @selected(old('modalidades.' . $day, $selectedSchedule?->modalidad ?? 'PRESENCIAL') === 'HOME_OFFICE')>Home Office</option>
                                    </select>
                                    <label class="form-check form-switch mt-2 mb-0 d-flex align-items-center gap-2" for="trabaja_festivos_{{ $day }}">
                                        <input class="form-check-input holiday-work-check" type="checkbox" role="switch" id="trabaja_festivos_{{ $day }}" name="trabaja_festivos[{{ $day }}]" value="1" @checked((bool) old('trabaja_festivos.' . $day, $selectedSchedule?->trabaja_festivos ?? false)) @unless($isChecked) disabled @endunless>
                                        <span>Trabaja en días festivos</span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="personal-form-actions">
                    <button class="btn-hr btn-primary-hr" type="submit"><i class="{{ config('constantes.tipo_iconos') }} fa-floppy-disk" aria-hidden="true"></i> {{ $isEdit ? 'Guardar cambios' : 'Guardar personal' }}</button>
                    <a class="btn-hr btn-outline-hr" href="{{ route('personal.index', $selectedCompany ? ['empresa_id' => $selectedCompany] : []) }}">Cancelar</a>
                </div>
            </form>
            </div>
            @if($isEdit)
            <div data-personal-panel="documentos" hidden>
                @if($errors->has('archivo'))<div class="personal-error" role="alert">{{ $errors->first('archivo') }}</div>@endif
                <form method="POST" action="{{ route('personal.documentos.store', $empleado) }}" enctype="multipart/form-data" class="row g-3 mb-4 align-items-start" id="personal-document-upload-form">
                    @csrf
                    <div class="col-lg-5"><label class="form-label-hr" for="documento_tipo">Tipo de documento *</label><select class="hr-input select2" id="documento_tipo" name="tipo" required><option value="">Selecciona un documento</option>@foreach($documentCatalog as $group => $types)<optgroup label="{{ $group }}">@foreach($types as $type)<option value="{{ $type }}">{{ $type }}</option>@endforeach</optgroup>@endforeach</select></div>
                    <div class="col-12" id="custom-document-name" hidden><label class="form-label-hr" for="nombre_personalizado">Nombre personalizado *</label><input class="hr-input" id="nombre_personalizado" name="nombre_personalizado" maxlength="255"></div>
                    <div class="col-lg-5"><label class="form-label-hr" for="documento_archivo">Archivo *</label><input class="hr-input" id="documento_archivo" name="archivo" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" required><small class="text-muted">PDF, JPG, PNG o WebP; máximo {{ number_format(config('filesystems.personal_document_max_kb', 10240) / 1024, 0) }} MB.</small></div>
                    <div class="col-lg-2 pt-lg-4"><button class="btn-hr btn-primary-hr" type="submit" data-document-upload-submit><i class="{{ config('constantes.tipo_iconos') }} fa-spinner fa-spin me-1" aria-hidden="true" data-document-upload-spinner hidden></i><span data-document-upload-label>Cargar documento</span></button></div>
                    <div class="col-12">
                        <label class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" name="visible_para_empleado" value="1" @checked(old('visible_para_empleado')) aria-describedby="documento-visible-ayuda">
                            Visible para el empleado
                        </label>
                        <small class="form-text" id="documento-visible-ayuda">Permite que el empleado consulte y descargue este documento desde Mi Perfil.</small>
                    </div>
                </form>
                <div class="table-wrap">
                    <table class="bs-table hover">
                        <thead><tr><th>Documento</th><th>Fecha de carga</th><th>Archivo</th><th>Visibilidad</th><th>Acciones</th></tr></thead>
                        <tbody>
                            @forelse($documentos as $documento)
                                <tr>
                                    <td>{{ $documento->nombre_personalizado ?: $documento->tipo }}</td>
                                    <td>{{ $documento->created_at->format('d/m/Y H:i') }}</td>
                                    <td>{{ $documento->nombre_original }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('personal.documentos.visibilidad', [$empleado, $documento]) }}" data-document-visibility>
                                            @csrf @method('PATCH')
                                            <label class="form-check form-switch mb-0">
                                                <input class="form-check-input" type="checkbox" role="switch" name="visible_para_empleado" value="1"
                                                    @checked($documento->visible_para_empleado) aria-describedby="documento-visible-ayuda" disabled>
                                                Visible para el empleado
                                            </label>
                                            <small class="d-block text-muted" role="status"></small>
                                        </form>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            @include('documentos.acciones', [
                                                'nombre' => $documento->nombre_original,
                                                'ver' => route('personal.documentos.show', [$empleado, $documento]),
                                                'descargar' => route('personal.documentos.download', [$empleado, $documento]),
                                            ])
                                            <form class="m-0" method="POST" action="{{ route('personal.documentos.destroy', [$empleado, $documento]) }}" data-confirm-document-delete>
                                                @csrf @method('DELETE')
                                                <button class="btn-hr btn-outline-hr btn-sm-hr text-danger" type="submit" aria-label="Eliminar {{ $documento->nombre_original }}" title="Eliminar">
                                                    <i class="{{ config('constantes.tipo_iconos') }} fa-trash" aria-hidden="true"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-muted">Aún no hay documentos en el expediente.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            @endif
        </div>
    </div>
</section>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-personal-popover]').forEach(function (element) {
            if (!window.bootstrap?.Popover) return;
            const popover = new window.bootstrap.Popover(element, { trigger: 'manual', container: 'body' });
            element.addEventListener('mouseenter', function () {
                document.querySelectorAll('[data-personal-popover]').forEach(function (otherElement) {
                    if (otherElement !== element) window.bootstrap.Popover.getInstance(otherElement)?.hide();
                });
                popover.show();
            });
            element.addEventListener('mouseleave', function () { popover.hide(); });
            element.addEventListener('focus', function () { popover.show(); });
            element.addEventListener('blur', function () { popover.hide(); });
            element.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') popover.hide();
            });
        });

        const personalTabs = document.querySelectorAll('[data-personal-tab]');
        function activatePersonalTab(name) {
            const targetButton = document.querySelector('[data-personal-tab="' + name + '"]');
            if (!targetButton || targetButton.disabled) return;
            document.querySelectorAll('[data-personal-panel]').forEach(panel => panel.hidden = panel.dataset.personalPanel !== name);
            personalTabs.forEach(tab => {
                const active = tab === targetButton;
                tab.classList.toggle('active', active);
                tab.setAttribute('aria-selected', String(active));
            });
        }
        activatePersonalTab(document.querySelector('.personal-page')?.dataset.defaultTab || 'general');
        personalTabs.forEach(button => button.addEventListener('click', function () {
            if (this.disabled) return;
            activatePersonalTab(this.dataset.personalTab);
        }));
        const documentUploadForm = document.getElementById('personal-document-upload-form');
        documentUploadForm?.addEventListener('submit', function () {
            const submitButton = this.querySelector('[data-document-upload-submit]');
            if (!submitButton || submitButton.disabled) return;
            submitButton.disabled = true;
            submitButton.setAttribute('aria-busy', 'true');
            submitButton.querySelector('[data-document-upload-spinner]')?.removeAttribute('hidden');
            submitButton.querySelector('[data-document-upload-label]').textContent = 'Cargando…';
        });

        const documentType = document.getElementById('documento_tipo');
        const customNameWrap = document.getElementById('custom-document-name');
        const customName = document.getElementById('nombre_personalizado');
        documentType?.addEventListener('change', function () { const custom = this.value === 'Otro documento'; customNameWrap.hidden = !custom; customName.required = custom; if (!custom) customName.value = ''; });
        document.querySelectorAll('[data-document-visibility]').forEach(form => {
            const control = form.elements.visible_para_empleado;
            const status = form.querySelector('[role="status"]');
            let saved = control.defaultChecked;
            control.disabled = false;

            control.addEventListener('change', async () => {
                control.disabled = true;
                status.classList.replace('text-danger', 'text-muted');
                status.textContent = 'Guardando…';

                try {
                    const response = await fetch(form.action, {
                        method: 'PATCH',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': form.elements._token.value,
                        },
                        body: JSON.stringify({ visible_para_empleado: control.checked }),
                    });
                    if (!response.ok) throw new Error();

                    const data = await response.json();
                    saved = data.visible_para_empleado;
                    control.checked = saved;
                    status.textContent = 'Guardado';
                } catch {
                    control.checked = saved;
                    status.classList.replace('text-muted', 'text-danger');
                    status.textContent = 'No se pudo guardar. Inténtalo de nuevo.';
                } finally {
                    control.disabled = false;
                }
            });
        });
        document.querySelectorAll('[data-confirm-document-delete]').forEach(form => form.addEventListener('submit', function (event) {
            event.preventDefault(); Swal.fire({ icon: 'warning', title: '¿Eliminar documento?', text: 'Se quitará del expediente. La eliminación física se sujeta a la política de conservación.', showCancelButton: true, confirmButtonText: 'Eliminar', cancelButtonText: 'Cancelar', buttonsStyling: false, customClass: { confirmButton: 'btn-hr btn-primary-hr', cancelButton: 'btn-hr btn-outline-hr' } }).then(result => { if (result.isConfirmed) form.submit(); });
        }));

        const pinInput = document.getElementById('pin');
        const pinToggle = document.getElementById('pin-visibility-toggle');
        pinToggle?.addEventListener('click', function () {
            const showPin = pinInput.type === 'password';
            pinInput.type = showPin ? 'text' : 'password';
            pinToggle.setAttribute('aria-pressed', String(showPin));
            pinToggle.setAttribute('aria-label', showPin ? 'Ocultar PIN' : 'Mostrar PIN');
            pinToggle.innerHTML = `<i class="{{ config('constantes.tipo_iconos') }} ${showPin ? 'fa-eye-slash' : 'fa-eye'}" aria-hidden="true"></i>`;
        });

        document.querySelectorAll('[data-confirm-regenerate-password]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                Swal.fire({
                    icon: 'question',
                    title: '¿Regenerar contraseña?',
                    text: '¿Quieres reenviar al correo del usuario un link para que genere nuevamente su contraseña?',
                    showCancelButton: true,
                    confirmButtonText: 'Sí, enviar link',
                    cancelButtonText: 'Cancelar',
                    buttonsStyling: false,
                    reverseButtons: true,
                    customClass: { confirmButton: 'btn-hr btn-primary-hr', cancelButton: 'btn-hr btn-outline-hr' }
                }).then(function (result) {
                    if (result.isConfirmed) form.submit();
                });
            });
        });

        document.querySelectorAll('[data-confirm-resend-pin]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                Swal.fire({
                    icon: 'question',
                    title: '¿Reenviar PIN?',
                    text: `Se enviará el PIN del checador al correo ${form.dataset.recipientEmail}.`,
                    showCancelButton: true,
                    confirmButtonText: 'Sí, reenviar PIN',
                    cancelButtonText: 'Cancelar',
                    buttonsStyling: false,
                    reverseButtons: true,
                    customClass: { confirmButton: 'btn-hr btn-primary-hr', cancelButton: 'btn-hr btn-outline-hr' }
                }).then(function (result) {
                    if (result.isConfirmed) form.submit();
                });
            });
        });

        const $company = window.jQuery('#empresa_id');
        const $center = window.jQuery('#centro_id');
        const $department = window.jQuery('#departamento_id');
        const $position = window.jQuery('#puesto_id');
        const centerOptions = {!! $centerOptionsJson !!};
        const departmentOptions = {!! $departmentOptionsJson !!};
        const positionOptions = {!! $positionOptionsJson !!};
        const scheduleOptions = {!! $scheduleOptionsJson !!};

        function fillCompanySelect($select, rows, placeholder, companyId, preserveValue) {
            const oldValue = preserveValue ? $select.val() : '';
            $select.empty().append(new Option(placeholder, ''));
            rows.filter(row => String(row.empresa_id) === String(companyId)).forEach(row => {
                const label = row.entrada ? `${row.nombre} · ${row.entrada}–${row.salida}${row.dia_siguiente ? ' (día siguiente)' : ''}` : row.nombre;
                $select.append(new Option(label, row.id));
            });
            const stillExists = $select.find('option').toArray().some(option => option.value === String(oldValue));
            $select.val(stillExists ? oldValue : '').trigger('change.select2');
        }

        function refreshCompanyOptions(preserveValue) {
            const companyId = $company.val();
            fillCompanySelect($center, centerOptions, 'Selecciona un centro de trabajo', companyId, preserveValue);
            fillCompanySelect($department, departmentOptions, 'Selecciona un departamento', companyId, preserveValue);
            fillCompanySelect($position, positionOptions, 'Selecciona un puesto', companyId, preserveValue);
            window.jQuery('.schedule-select').each(function () {
                fillCompanySelect(window.jQuery(this), scheduleOptions, 'Selecciona un horario', companyId, preserveValue);
            });
        }

        refreshCompanyOptions(true);
        $company.on('change', function () { refreshCompanyOptions(false); });

        window.jQuery('.working-day-check').on('change', function () {
            const $card = window.jQuery(this).closest('[data-day-card]');
            const $schedule = $card.find('.personal-day-schedule');
            const $select = $card.find('.schedule-select');
            const $modality = $card.find('[name^="modalidades["]');
            const $holidayWork = $card.find('[name^="trabaja_festivos["]');
            const selected = this.checked;
            $card.toggleClass('is-selected', selected);
            $schedule.prop('hidden', !selected);
            $select.prop('required', selected);
            $modality.prop('disabled', !selected);
            $holidayWork.prop('disabled', !selected);
            if (!selected) $select.val('').trigger('change.select2');
        });

        document.getElementById('foto')?.addEventListener('change', function () {
            const file = this.files?.[0];
            if (!file) return;
            const preview = document.getElementById('foto-preview');
            let image = document.getElementById('foto-preview-image');
            if (!image) {
                image = document.createElement('img');
                image.id = 'foto-preview-image';
                image.alt = 'Vista previa de la foto de perfil';
                preview.appendChild(image);
            }
            image.src = URL.createObjectURL(file);
        });
    });
</script>
@endsection
