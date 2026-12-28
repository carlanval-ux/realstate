@use('App\Filament\Transfers\Figures')
@use('Illuminate\Support\Carbon')
@use('Illuminate\Support\Facades\Lang')
{{-- What has been done to a quote or to a transfer, by whom and when; the latest first. The words come from the first of $textos that has them. --}}
@php
    $llama = function (string $que) use ($textos): string {
        $archivo = array_find($textos, fn (string $archivo): bool => Lang::has($archivo.'.historial.'.$que));

        return $archivo === null ? $que : __($archivo.'.historial.'.$que);
    };
@endphp
<div class="tra">
    @include('traspasos::estilos')
    <ol class="tra-lista">
        @forelse (array_reverse($lineas ?? []) as $linea)
            <li>
                <strong>{{ $llama($linea['que']) }}</strong>
                @if (isset($linea['datos']['total_cents']))
                    · {{ Figures::euros($linea['datos']['total_cents']) }}
                @endif
                @if (isset($linea['datos']['estado']))
                    · {{ __('traspasos_ficha.estados.'.$linea['datos']['estado']) }}
                @endif
                <br><span class="tra-soft">{{ Carbon::parse($linea['at'])->timezone('Europe/Madrid')->format('d/m/Y H:i') }} · {{ $linea['nombre'] ?? '—' }}</span>
                @if (($linea['datos']['cambios'] ?? []) !== [])
                    <br>{{ implode(', ', array_map(fn (string $campo): string => __('traspasos_ficha.campos.'.$campo), $linea['datos']['cambios'])) }}
                @endif
                @foreach (array_filter([$linea['datos']['motivo'] ?? null, $linea['datos']['nota'] ?? null, $linea['datos']['desde'] ?? null, $linea['datos']['por'] ?? null], filled(...)) as $detalle)
                    <br>{{ $detalle }}
                @endforeach
            </li>
        @empty
            <li>{{ __('traspasos.historial.vacio') }}</li>
        @endforelse
    </ol>
</div>
