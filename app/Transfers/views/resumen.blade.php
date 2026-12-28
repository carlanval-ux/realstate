@php
    /** @see App\Filament\Transfers\QuoteForm::summary() */
    $total = $resultado === null ? null : App\Filament\Transfers\Figures::euros($resultado['total']);
    $avisos = array_filter([$aviso, $falta, $aprobacion ? __('traspasos.resumen.pide_aprobacion') : null]);
@endphp
{{-- The wrapper is as tall as the form beside it: that is what lets the column inside stay in view. --}}
<div style="height: 100%">
    @include('traspasos::estilos')

    <p class="tra-sr" role="status" aria-live="polite" aria-atomic="true">
        {{ $total === null ? '' : __('traspasos.resumen.total').': '.$total.'.' }} {{ implode(' ', $avisos) }}
    </p>

    <aside class="tra-lado" aria-label="{{ __('traspasos.resumen.titulo') }}">
        <div class="tra tra-box">
            <h3>{{ __('traspasos.resumen.titulo') }}</h3>
            @include('traspasos::desglose')
        </div>
    </aside>

    <div class="tra-barra">
        <details wire:ignore.self>
            <summary>
                <span>{{ __('traspasos.resumen.total') }}<br><strong>{{ $total ?? '—' }}</strong></span>
                @if ($avisos !== [])
                    <span class="tra-tag tra-tag--caducado">{{ __('traspasos.resumen.hay_avisos') }}</span>
                @endif
                <span><span class="tra-mas">{{ __('traspasos.resumen.ver') }}</span><span class="tra-menos">{{ __('traspasos.resumen.ocultar') }}</span></span>
            </summary>
            <div class="tra" tabindex="0" role="region" aria-label="{{ __('traspasos.resumen.titulo') }}">
                @include('traspasos::desglose')
            </div>
        </details>
    </div>
</div>
