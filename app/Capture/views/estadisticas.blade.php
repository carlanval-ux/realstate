@php
    $t = fn (string $key): string => __('captacion.estadisticas.'.$key);
@endphp
@include('captacion::estilos')
<div class="cap">
    @include('casafari::periodo')
    @include('casafari::tarjetas', ['tarjetas' => $cards, 'pone' => 'medida', 'elegida' => $measure])
    <div class="cap-two cap-two--wide">
        @include('casafari::grafica', $chart)
        <section class="cap-box">
            <h3>{{ $t('embudo') }}</h3>
            @include('casafari::barras', ['filas' => $funnel])
            <p class="cap-soft" style="margin: .6rem 0 0">{{ collect($aside)->map(fn ($row) => $row[0].': '.$row[1])->implode(' · ') }}</p>
        </section>
    </div>
    <section class="cap-box">
        <ul class="cap-list cap-list--ancha">
            @foreach ($rates as [$label, $rate, $note])
                <li>
                    <div class="cap-cabeza" style="margin-bottom: .2rem"><span>{{ $label }} <small>· {{ $note }}</small></span><strong>{{ \App\Capture\Metrics::percent($rate) }}</strong></div>
                    <div class="cap-meter" aria-hidden="true"><i style="width: {{ $rate ?? 0 }}%"></i></div>
                </li>
            @endforeach
            @foreach ($money as [$label, $value, $note])
                <li><div class="cap-cabeza" style="margin: 0"><span>{{ $label }}</span><strong>{{ $value }}</strong></div><small>{{ $note }}</small></li>
            @endforeach
        </ul>
    </section>
    <section class="cap-box">
        <div class="cap-seg" role="group" aria-label="{{ $t('repartir') }}" style="margin-bottom: .6rem">
            @foreach ($cuts as $key)
                <button type="button" wire:click="$set('corte', '{{ $key }}')" aria-pressed="{{ $cut === $key ? 'true' : 'false' }}">{{ $t('por.'.$key) }}</button>
            @endforeach
        </div>
        @if ($rows === [])
            <p class="cap-soft">{{ $t('sin_datos') }}</p>
        @else
            <div class="cap-scroll cap-scroll--alto" tabindex="0" role="region" aria-label="{{ $t('por.'.$cut) }}">
                <table class="cap-table">
                    <thead><tr><th scope="col">{{ __('captacion.campos.nombre') }}</th>@foreach (['elegibles' => 'ancho', 'contactados' => '', 'conversaciones' => 'ancho', 'citas' => '', 'captados' => '', 'tasa_citas' => 'ancho', 'conversion' => 'ancho'] as $column => $wide)<th scope="col" class="n {{ $wide }}">{{ $t('columnas.'.$column) }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr><th scope="row">{{ $row['nombre'] }}</th><td class="n ancho">{{ $row['elegibles'] }}</td><td class="n">{{ $row['contactados'] }}</td><td class="n ancho">{{ $row['conversaciones'] }}</td><td class="n">{{ $row['citas'] }}</td><td class="n">{{ $row['captados'] }}</td><td class="n ancho">{{ \App\Capture\Metrics::percent($row['tasa_citas']) }}</td><td class="n ancho">{{ \App\Capture\Metrics::percent($row['conversion']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
    <details class="cap-more"><summary>{{ $t('como') }}</summary><p class="cap-soft">{{ $t('como_se_cuenta') }}</p></details>
</div>
