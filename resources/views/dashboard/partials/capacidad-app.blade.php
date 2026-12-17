@php
    $labelsCapacidad = [
        'normal' => 'Con margen',
        'cerca' => 'Cerca del límite',
        'limite' => 'Revisar parámetros',
        'sin-datos' => 'Sin tráfico medido',
    ];
    $minutoCapacidad = \App\Services\CapacidadApp::MINUTO;
    $horaCapacidad = \App\Services\CapacidadApp::HORA;
    $estadosCapacidad = array_column($capacidadApp ?? [], 'estado');
    $estadoGeneralCapacidad = collect(['limite', 'cerca', 'normal'])
        ->first(fn ($estado) => in_array($estado, $estadosCapacidad, true), 'sin-datos');
@endphp
<section class="admin-chart-card capacity-card" aria-labelledby="admin-capacity-title">
    <header class="admin-chart-heading">
        <div>
            <h2 id="admin-capacity-title">Capacidad del checador móvil</h2>
            <p>Hoy · Mayor uso de una sola sesión por operación (una IP en inicio de sesión). Amarillo desde {{ \App\Services\CapacidadApp::AVISO }}%; rojo al llegar al límite o recibir un 429 por capacidad.</p>
        </div>
        @if($capacidadApp !== null)
            <span class="capacity-state {{ $estadoGeneralCapacidad }}">{{ $labelsCapacidad[$estadoGeneralCapacidad] }}</span>
        @endif
    </header>
    @if($capacidadApp === null)
        <p class="m-3">Medición temporalmente no disponible.</p>
    @else
        <div class="table-responsive">
            <table class="table capacity-table">
                <thead><tr>
                    <th scope="col">Operación</th>
                    <th scope="col">Pico por minuto</th>
                    <th scope="col">Pico por hora</th>
                    <th scope="col">429 por capacidad</th>
                    <th scope="col">429 de protección</th>
                    <th scope="col">Estado</th>
                </tr></thead>
                <tbody>
                    @foreach($capacidadApp as $fila)
                        <tr>
                            <th scope="row">{{ $fila['nombre'] }}</th>
                            <td>{{ $fila['minuto'] === null ? '—' : $fila['minuto'].' / '.$minutoCapacidad }}</td>
                            <td>{{ $fila['hora'] === null ? '—' : $fila['hora'].' / '.$horaCapacidad }}</td>
                            <td>{{ number_format($fila['capacidad']) }}</td>
                            <td>{{ number_format($fila['proteccion']) }}</td>
                            <td><span class="capacity-state {{ $fila['estado'] }}">{{ $labelsCapacidad[$fila['estado']] }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="m-3 text-muted small">Los bloqueos de protección por intentos de PIN o inicio de sesión no cuentan como falta de capacidad. La medición empieza cuando se publica el indicador.</p>
    @endif
</section>
