@use('App\Filament\Transfers\Figures')
@use('App\Filament\Transfers\QuoteResource')
{{-- What the price written in the file of a transfer would change in its quote (App\Transfers\Repricing): what is charged now, what it would be and the difference. --}}
@php
    $columnas = $propuesta['nuevo'] === null ? [] : array_filter([
        'actual' => $propuesta['actual'],
        ...($propuesta['contratado'] === null ? ['nuevo' => $propuesta['nuevo']] : ['contratado' => $propuesta['contratado'], 'tramo_nuevo' => $propuesta['nuevo']]),
    ]);
    $diferencia = fn (array $importes, string $iva): string => (($cents = $importes[$iva] - $propuesta['actual'][$iva]) > 0 ? '+' : '').Figures::euros($cents);
    $aviso = ['posible' => null, 'no' => $propuesta['aviso']][$propuesta['estado']] ?? __('traspasos_ficha.recalculo.'.$propuesta['estado']);
@endphp
<section class="tra tra-box" aria-label="{{ __('traspasos_ficha.recalculo.titulo.'.$propuesta['origen']) }}">
    @include('traspasos::estilos')
    <h3>{{ __('traspasos_ficha.recalculo.titulo.'.$propuesta['origen']) }}</h3>
    <p>
        {{ __('traspasos_ficha.recalculo.explica.'.$propuesta['origen'], ['precio' => Figures::shown($propuesta['precio'])."\u{A0}€"]) }}
        <a href="{{ QuoteResource::getUrl('edit', ['record' => $propuesta['quote']]) }}">{{ $propuesta['quote']->referencia }}</a>
    </p>
    @if (array_key_exists($propuesta['estado'], ['posible' => 1, 'tramo' => 1, 'no' => 1]) && $columnas !== [])
        <div class="tra-scroll" tabindex="0" role="region" aria-label="{{ __('traspasos_ficha.recalculo.honorarios') }}">
            <table class="tra-tabla">
                <thead>
                    <tr>
                        <th scope="col">{{ __('traspasos_ficha.recalculo.honorarios') }}</th>
                        <th scope="col" class="n">{{ __('traspasos_ficha.recalculo.sin_iva') }}</th>
                        <th scope="col" class="n">{{ __('traspasos_ficha.recalculo.con_iva') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($columnas as $nombre => $importes)
                        <tr>
                            <th scope="row">{{ __('traspasos_ficha.recalculo.filas.'.$nombre) }}</th>
                            @foreach (['sin_iva', 'con_iva'] as $iva)
                                <td class="n">{{ Figures::euros($importes[$iva]) }}</td>
                            @endforeach
                        </tr>
                        @if ($nombre !== 'actual')
                            <tr class="tra-soft">
                                <th scope="row">{{ __('traspasos_ficha.recalculo.filas.diferencia') }}</th>
                                @foreach (['sin_iva', 'con_iva'] as $iva)
                                    <td class="n">{{ $diferencia($importes, $iva) }}</td>
                                @endforeach
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <p @class(['tra-soft' => $aviso === null, 'tra-aviso tra-aviso--ojo' => $aviso !== null])>{{ $aviso ?? __('traspasos_ficha.recalculo.posible') }}</p>
</section>
