@php
    use App\Capture\Models\Event;
    use App\Filament\Capture\OpportunityPage;
    $t = fn (string $key): string => __('captacion.resumen.'.$key);
@endphp
@include('captacion::estilos')
<div class="cap">
    <ul class="cap-chips" aria-label="{{ $t('estado') }}">
        @foreach ($parts as [$label, $state, $text])
            <li><span class="cap-dot cap-dot--{{ $state }}">{{ $label }}</span> <small>{{ $text }}</small></li>
        @endforeach
    </ul>
    @include('casafari::tarjetas', $details ? ['tarjetas' => $cards, 'pone' => 'panel', 'elegida' => $panel] : ['tarjetas' => $cards])
    <div class="cap-two {{ $details ? 'cap-two--wide' : '' }}">
        @if ($details)
            <section class="cap-box" aria-live="polite">
                <div class="cap-cabeza"><h3>{{ $title }}</h3>@if ($link)<a href="{{ $link }}">{{ $t('ver_todos') }}</a>@endif</div>
                <div class="cap-scroll--alto" tabindex="0" role="region" aria-label="{{ $title }}">
                    @if ($panel === 'citas')
                        @include('captacion::citas', ['appointments' => $rows, 'withOwner' => true])
                    @elseif ($panel === 'actividad')
                        @include('captacion::actividad', ['events' => $rows, 'withOwner' => true])
                    @elseif ($panel === 'incidencias' || $panel === 'mensajes')
                        @if ($rows->isEmpty())
                            <p class="cap-soft">{{ $t('nada') }}</p>
                        @else
                            <ul class="cap-list">
                                @foreach ($rows as $row)
                                    <li>{{ $panel === 'incidencias' ? Event::why($row->motivo) : __('captacion.etapas.'.$row->etapa).' · '.__('captacion.envios.'.$row->estado) }}<br><small>{{ ($row->enviado_en ?? $row->created_at)->copy()->timezone('Europe/Madrid')->format('d/m H:i') }} @if ($row->opportunity) · <a href="{{ OpportunityPage::getUrl(['oportunidad' => $row->opportunity_id]) }}">{{ $row->opportunity->reference() }}</a>@endif</small></li>
                                @endforeach
                            </ul>
                        @endif
                    @else
                        @include('captacion::lista', ['opportunities' => $rows])
                    @endif
                </div>
            </section>
        @endif
        <section class="cap-box">
            <h3>{{ $t('embudo') }}</h3>
            @include('casafari::barras', ['filas' => $funnel])
        </section>
    </div>
    @include('casafari::periodo')
    <section class="cap-box">
        <h3>{{ __('captacion.control.titulo') }}</h3>
        <div class="cap-scroll" tabindex="0" role="region" aria-label="{{ __('captacion.control.titulo') }}">
            <table class="cap-table">
                <thead><tr><th scope="col">{{ __('captacion.control.busqueda') }}</th>@foreach (array_slice(array_keys($control[0]), 1) as $column)<th scope="col" class="n">{{ __('captacion.control.columnas.'.$column) }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($control as $row)
                        <tr><th scope="row">@if ($loop->last)<strong>{{ $row['nombre'] }}</strong>@else{{ $row['nombre'] }}@endif</th>@foreach (array_slice($row, 1) as $column => $value)<td class="n">{{ $column === 'coste' ? \App\Capture\Metrics::euros($value) : $value }}</td>@endforeach</tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <details class="cap-more"><summary>{{ __('captacion.estadisticas.como') }}</summary><p class="cap-soft">{{ __('captacion.control.ayuda') }}</p></details>
    </section>
    <div class="cap-two">
        @foreach ($charts as $chart)
            @include('casafari::grafica', $chart)
        @endforeach
    </div>
</div>
