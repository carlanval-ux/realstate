{{-- What changed from one version of the fee schedule to the next. --}}
<div class="tra">
    @include('traspasos::estilos')
    @if ($filas === [])
        <p>{{ __('traspasos.tarifa.iguales', ['antes' => $antes->version, 'ahora' => $ahora->version]) }}</p>
    @else
        <div class="tra-scroll" tabindex="0" role="region" aria-label="{{ __('traspasos.acciones.diferencias') }}">
            <table class="tra-tabla">
                <thead>
                    <tr>
                        <th scope="col">{{ __('traspasos.tarifa.donde') }}</th>
                        <th scope="col">v{{ $antes->version }}</th>
                        <th scope="col">v{{ $ahora->version }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($filas as $fila)
                        <tr>
                            <th scope="row">{{ $fila['donde'] }}</th>
                            <td>{{ $fila['antes'] ?? '—' }}</td>
                            <td><strong>{{ $fila['ahora'] ?? '—' }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
