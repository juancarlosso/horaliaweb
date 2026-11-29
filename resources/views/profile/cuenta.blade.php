<div class="card-hr mb-1rem">
    <div class="card-hd">
        <div>
            <h2 class="card-title-hr">Información del perfil</h2>
            <p class="card-subtitle-hr">Estos datos identifican tu cuenta en Horalia.</p>
        </div>
    </div>
    <div class="card-bd">
        <form method="POST" action="{{ route('profile.update') }}" enctype="multipart/form-data">
            @csrf
            @method('PUT')
            <div class="profile-photo-row">
                <div class="profile-photo" aria-hidden="true">
                    <span>{{ mb_strtoupper(mb_substr(trim($user->name), 0, 1)) }}</span>
                    <img src="{{ $avatarUrl }}" alt="" width="80" height="80" onerror="this.remove()">
                </div>
                <div class="profile-photo-actions">
                    <input class="profile-file-input" id="foto" name="foto" type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="foto-ayuda foto-seleccionada">
                    <label class="btn-hr btn-outline-hr btn-sm-hr profile-file-label" for="foto">
                        <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 16V4m0 0L8 8m4-4 4 4"/><path d="M5 14v5a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-5"/></svg>
                        Cambiar foto
                    </label>
                    <p id="foto-ayuda">JPG, PNG o WebP. Tamaño máximo: 5 MB.</p>
                    <span class="profile-file-name" id="foto-seleccionada" aria-live="polite"></span>
                    @error('foto') <span class="profile-error-text">{{ $message }}</span> @enderror
                </div>
            </div>

            <div class="profile-field">
                <label class="form-label-hr" for="name">Nombre <span class="text-danger" aria-hidden="true">*</span></label>
                <input class="hr-input @error('name') profile-input-error @enderror" id="name" name="name" type="text" value="{{ old('name', $user->name) }}" maxlength="255" required autocomplete="name">
                @error('name') <span class="profile-error-text">{{ $message }}</span> @enderror
            </div>

            <div class="flex-g2-wrap mt-1rem">
                <button class="btn-hr btn-primary-hr" type="submit">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"/><path d="M17 21v-8H7v8M7 3v5h9"/></svg>
                    Guardar cambios
                </button>
            </div>
        </form>
    </div>
</div>
@push('scripts')
<script>
    document.getElementById('foto')?.addEventListener('change', function () {
        document.getElementById('foto-seleccionada').textContent = this.files?.[0]?.name ?? '';
    });
</script>
@endpush
