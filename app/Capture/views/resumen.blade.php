@php
    use App\Capture\Models\Event;
    use App\Filament\Capture\OpportunityPage;
    $t = fn (string $key): string => __('captacion.resumen.'.$key);
    $most = max(1, ...array_column($funnel, 1));
@endphp
@include('captacion::estilos')
<div class="cap">
    <div class="cap-cards">
        @foreach ($cards as [$label, $value, $note])
            <div class="cap-box cap-card"><span>{{ $label }}</span><strong>{{ $value }}</strong><small>{{ $note }}</small></div>
        @endforeach
    </div>

    <div class="cap-two">
        <section class="cap-box">
            <h3>{{ $t('embudo') }}</h3>
            <div class="cap-bars">
                @foreach ($funnel as [$label, $now, $month])
                    <div class="cap-bar"><span>{{ $label }}</span><i style="width: {{ round(100 * $now / $most, 1) }}%" aria-hidden="true"></i><b>{{ $now }}</b></div>
                @endforeach
            </div>
        </section>
        <section class="cap-box">
            <h3>{{ $t('estado') }}</h3>
            <ul class="cap-list">
                @foreach ($parts as [$label, $state, $text])
                    <li><span class="cap-dot cap-dot--{{ $state }}">{{ $label }}</span><br><small>{{ $text }}</small></li>
                @endforeach
            </ul>
        </section>
    </div>

    @if ($details)
        <div class="cap-two">
            <section class="cap-box">
                <h3>{{ $t('proximas_citas') }}</h3>
                @include('captacion::citas', ['withOwner' => true])
            </section>
            <section class="cap-box">
                <h3>{{ $t('incidencias') }}</h3>
                @if ($errors->isEmpty())
                    <p class="cap-soft">{{ $t('sin_incidencias') }}</p>
                @else
                    <ul class="cap-list">
                        @foreach ($errors as $event)
                            <li>{{ Event::why($event->motivo) }}<br><small>{{ $event->created_at->timezone('Europe/Madrid')->format('d/m H:i') }} @if ($event->opportunity) · <a href="{{ OpportunityPage::getUrl(['oportunidad' => $event->opportunity_id]) }}">{{ $event->opportunity->reference() }}</a>@endif</small></li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
        <section class="cap-box">
            <h3>{{ $t('actividad') }}</h3>
            @include('captacion::actividad', ['withOwner' => true])
        </section>
    @endif
</div>
