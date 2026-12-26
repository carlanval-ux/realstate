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
    <div class="cap-two">
        @foreach ($charts as $chart)
            @include('casafari::grafica', $chart)
        @endforeach
    </div>
</div>
