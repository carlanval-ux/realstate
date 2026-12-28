@use('App\Filament\Transfers\Figures')
@use('App\Filament\Transfers\QuoteForm')
@use('App\Filament\Transfers\QuoteResource')
{{-- Two to four quotes side by side. --}}
<div class="tra">
    @include('traspasos::estilos')

    @if (! $cuadra)
        <p class="tra-aviso tra-aviso--ojo">{{ __('traspasos.comparar.cuantos', ['min' => $min, 'max' => $max]) }}</p>
    @else
        @php
            $filas = [
                'estado' => fn ($q) => __('traspasos.estados.'.QuoteResource::state($q)),
                'servicio' => fn ($q) => QuoteForm::services($q),
                'precio' => fn ($q) => ($q->resultado['precio'] ?? 0) > 0 ? Figures::euros($q->resultado['precio']) : '—',
                'honorarios' => fn ($q) => Figures::euros($q->resultado['servicio']['base'] ?? null),
                'revision' => fn ($q) => Figures::euros($q->resultado['revision']['base'] ?? null),
                'base' => fn ($q) => Figures::euros($q->resultado['base'] ?? null),
                'iva' => fn ($q) => Figures::euros($q->resultado['iva'] ?? null),
                'total' => fn ($q) => Figures::euros($q->resultado['total'] ?? null),
            ];
        @endphp
        <div class="tra-scroll" tabindex="0" role="region" aria-label="{{ __('traspasos.comparar.titulo') }}">
            <table class="tra-tabla">
                <thead>
                    <tr>
                        <td></td>
                        @foreach ($quotes as $quote)
                            <th scope="col" class="n" style="white-space: normal"><a href="{{ QuoteResource::getUrl('edit', ['record' => $quote]) }}">{{ $quote->referencia }}</a>@if (filled($quote->titulo))<br><span class="tra-soft">{{ $quote->titulo }}</span>@endif</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($filas as $fila => $valor)
                        <tr>
                            <th scope="row">{{ __('traspasos.comparar.'.$fila) }}</th>
                            @foreach ($quotes as $quote)
                                <td class="n">@if ($fila === 'total')<strong>{{ $valor($quote) }}</strong>@else{{ $valor($quote) }}@endif</td>
                            @endforeach
                        </tr>
                    @endforeach
                    <tr>
                        <th scope="row">{{ __('traspasos.resumen.quien_paga') }}</th>
                        @foreach ($quotes as $quote)
                            @php $nombres = QuoteForm::payerNames($quote); @endphp
                            <td class="n" style="white-space: normal">
                                @foreach ($quote->payers as $pagador)
                                    <div>{{ $nombres[$pagador->clave] }}<br><strong>{{ Figures::euros($pagador->total_cents) }}</strong></div>
                                @endforeach
                            </td>
                        @endforeach
                    </tr>
                </tbody>
            </table>
        </div>
    @endif
</div>
