<form method="POST" enctype="multipart/form-data" class="row g-2 align-items-start my-2"
      action="{{ route('empresas.documentos.store', $empresaDocumentos) }}" data-carga-institucional>
    @csrf
    <div class="col-md-5">
        <label class="form-label-hr" for="tipo-institucional-nuevo">Tipo de documento *</label>
        <select class="hr-input select2" id="tipo-institucional-nuevo" name="tipo" required>
            <option value="">Selecciona un documento</option>
            @foreach($catalogo as $categoria => $tipos)
                <optgroup label="{{ $categoria }}">
                    @foreach($tipos as $tipo => $etiqueta)
                        <option value="{{ $tipo }}" @selected(old('tipo') === $tipo)>{{ $etiqueta }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
    </div>
    <div class="col-md-5">
        <label class="form-label-hr" for="archivo-institucional-nuevo">Archivo PDF *</label>
        <input class="hr-input" id="archivo-institucional-nuevo" type="file" name="archivo" accept=".pdf,application/pdf" required>
    </div>
    <div class="col-md-2 pt-md-4">
        <button class="btn-hr btn-primary-hr" type="submit">
            <i class="{{ config('constantes.tipo_iconos') }} fa-spinner fa-spin" aria-hidden="true" hidden></i>
            <span>Cargar documento</span>
        </button>
    </div>
</form>
