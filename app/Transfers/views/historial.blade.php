@use('App\Filament\Transfers\Figures')
@use('Illuminate\Support\Carbon')
@use('Illuminate\Support\Facades\Lang')
{{-- What has been done to a quote, by whom and when; the latest first. --}}
<div class="tra">
    @include('traspasos::estilos')
    <ol class="tra-lista">
        @forelse (array_reverse($quote->historial ?? []) as $linea)
            <li>
                <strong>{{ Lang::has('traspasos.historial.'.$linea['que']) ? __('traspasos.historial.'.$linea['que']) : $linea['que'] }}</strong>
                @if (isset($linea['datos']['total_cents']))
                    · {{ Figures::euros($linea['datos']['total_cents']) }}
                @endif
                <br><span class="tra-soft">{{ Carbon::parse($linea['at'])->timezone('Europe/Madrid')->format('d/m/Y H:i') }} · {{ $linea['nombre'] ?? '—' }}</span>
                @foreach (array_filter([$linea['datos']['motivo'] ?? null, $linea['datos']['nota'] ?? null, $linea['datos']['desde'] ?? null, $linea['datos']['por'] ?? null], filled(...)) as $detalle)
                    <br>{{ $detalle }}
                @endforeach
            </li>
        @empty
            <li>{{ __('traspasos.historial.vacio') }}</li>
        @endforelse
    </ol>
</div>
