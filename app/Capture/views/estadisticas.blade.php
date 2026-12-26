@php
    $t = fn (string $key): string => __('captacion.estadisticas.'.$key);
    $most = max(1, ...array_column($funnel, 1));
@endphp
@include('captacion::estilos')
<div class="cap">
    <div role="group" aria-label="{{ $t('periodo') }}" style="display: flex; flex-wrap: wrap; gap: .5rem">
        @foreach ($periods as $key => $label)
            <button type="button" class="cap-btn" wire:click="$set('periodo', '{{ $key }}')" aria-pressed="{{ $period === $key ? 'true' : 'false' }}" @if ($period === $key) style="border-color: var(--primary-600); box-shadow: inset 0 0 0 1px var(--primary-600)" @endif>{{ $label }}</button>
        @endforeach
    </div>
    <div class="cap-cards">
        @foreach ($cards as [$label, $value, $note])
            <div class="cap-box cap-card"><span>{{ $label }}</span><strong>{{ $value }}</strong><small>{{ $note }}</small></div>
        @endforeach
    </div>
    <section class="cap-box">
        <h3>{{ $t('embudo') }}</h3>
        <div class="cap-bars">
            @foreach ($funnel as [$label, $n])
                <div class="cap-bar"><span>{{ $label }}</span><i style="width: {{ round(100 * $n / $most, 1) }}%" aria-hidden="true"></i><b>{{ $n }}</b></div>
            @endforeach
        </div>
        <p class="cap-soft" style="margin: .75rem 0 0">{{ collect($aside)->map(fn ($row) => $row[0].': '.$row[1])->implode(' · ') }}</p>
    </section>
    @foreach ($tables as $title => $rows)
        <section class="cap-box">
            <h3>{{ $title }}</h3>
            @if ($rows === [])
                <p class="cap-soft">{{ $t('sin_datos') }}</p>
            @else
                <div class="cap-scroll" tabindex="0" role="region" aria-label="{{ $title }}">
                    <table class="cap-table">
                        <thead><tr><th scope="col">{{ __('captacion.campos.nombre') }}</th>@foreach (['elegibles', 'contactados', 'conversaciones', 'citas', 'captados', 'tasa_citas', 'conversion'] as $column)<th scope="col" class="n">{{ $t('columnas.'.$column) }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr><th scope="row" style="font-weight: 500">{{ $row['nombre'] }}</th><td class="n">{{ $row['elegibles'] }}</td><td class="n">{{ $row['contactados'] }}</td><td class="n">{{ $row['conversaciones'] }}</td><td class="n">{{ $row['citas'] }}</td><td class="n">{{ $row['captados'] }}</td><td class="n">{{ \App\Capture\Metrics::percent($row['tasa_citas']) }}</td><td class="n">{{ \App\Capture\Metrics::percent($row['conversion']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endforeach
    <p class="cap-soft">{{ $t('como_se_cuenta') }}</p>
</div>
