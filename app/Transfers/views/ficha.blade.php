@use('App\Filament\Transfers\Figures')
@use('App\Filament\Transfers\QuoteResource')
{{-- Over the file of a transfer: what the business is sold for with the quote that counts, and what its new price would change. --}}
<div class="tra">
    @include('traspasos::estilos')
    @if ($venta !== null)
        <p class="tra-fila">
            <span>{{ __('traspasos.resumen.venta') }} <span class="tra-soft">{{ __('traspasos.resumen.venta_iva') }}</span></span>
            <span><strong>{{ Figures::euros($venta) }}</strong> <a href="{{ QuoteResource::getUrl('edit', ['record' => $vigente]) }}">{{ $vigente->referencia }}</a></span>
        </p>
    @endif
    @if ($propuesta !== null)
        @include('traspasos::recalculo')
    @endif
</div>
