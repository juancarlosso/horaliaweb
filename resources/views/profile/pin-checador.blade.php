<div class="col-sm-6">
    <dt class="text-muted">PIN del checador</dt>
    <dd class="mb-2">
        @if($pinConfigurado)
            <div class="d-flex align-items-center gap-2">
                <span id="perfil-pin-valor" aria-live="polite">Configurado (protegido)</span>
                <button class="btn-hr btn-outline-hr btn-sm-hr" type="button" id="perfil-pin-ojito"
                    data-url="{{ route('profile.pin-checador') }}" aria-controls="perfil-pin-valor"
                    aria-pressed="false" aria-label="Mostrar PIN" title="Mostrar PIN">
                    <i class="{{ config('constantes.tipo_iconos') }} fa-eye" aria-hidden="true"></i>
                </button>
            </div>
            <small id="perfil-pin-error" class="text-danger" role="status"></small>
        @else
            No configurado
        @endif
    </dd>
</div>

@if($pinConfigurado)
    @push('scripts')
        <script>
            (() => {
                const boton = document.getElementById('perfil-pin-ojito');
                const valor = document.getElementById('perfil-pin-valor');
                const error = document.getElementById('perfil-pin-error');
                const icono = boton.querySelector('i');
                const protegido = valor.textContent;

                const actualizar = (mostrar, texto) => {
                    const etiqueta = mostrar ? 'Ocultar PIN' : 'Mostrar PIN';
                    valor.textContent = texto;
                    boton.setAttribute('aria-label', etiqueta);
                    boton.setAttribute('aria-pressed', String(mostrar));
                    boton.title = etiqueta;
                    icono.classList.toggle('fa-eye', !mostrar);
                    icono.classList.toggle('fa-eye-slash', mostrar);
                };

                boton.addEventListener('click', async () => {
                    error.textContent = '';
                    if (boton.getAttribute('aria-pressed') === 'true') {
                        actualizar(false, protegido);
                        return;
                    }

                    boton.disabled = true;
                    try {
                        const respuesta = await fetch(boton.dataset.url, {
                            headers: { Accept: 'application/json' },
                            cache: 'no-store',
                        });
                        if (!respuesta.ok) throw new Error();
                        const { pin } = await respuesta.json();
                        actualizar(true, pin);
                    } catch {
                        error.textContent = 'No pudimos mostrar el PIN. Inténtalo de nuevo.';
                    } finally {
                        boton.disabled = false;
                    }
                });
            })();
        </script>
    @endpush
@endif
