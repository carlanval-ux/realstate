@use('App\Filament\Transfers\TariffResource')
{{-- How a version of the fee schedule stands and, in a draft, what keeps it from being approved. --}}
@php $estado = TariffResource::state($tarifa); @endphp
<div class="tra">
    @include('traspasos::estilos')
    <p>
        <span class="tra-tag {{ $estado === 'vigente' ? 'tra-tag--aceptado' : '' }}">{{ __('traspasos.estados_tarifa.'.$estado) }}</span>
        {{ __('traspasos.estados_tarifa_ayuda.'.$estado) }}
        @if ($tarifa->aprobado_at !== null)
            <span class="tra-soft">{{ __('traspasos.tarifa.aprobada_por', ['quien' => $tarifa->aprobadoPor?->name ?? '—', 'cuando' => $tarifa->aprobado_at->timezone('Europe/Madrid')->format('d/m/Y H:i'), 'desde' => $tarifa->vigente_desde?->format('d/m/Y') ?? '—']) }}</span>
        @endif
    </p>
    @if ($problemas !== [])
        <div class="tra-aviso tra-aviso--ojo">
            <strong>{{ __('traspasos.tarifa.problemas') }}</strong>
            <ul>
                @foreach ($problemas as $problema)
                    <li>{{ $problema }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
