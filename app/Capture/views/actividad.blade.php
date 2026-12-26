@php
    use App\Capture\Models\Event;
    use App\Filament\Capture\OpportunityPage;
    $name = fn (?string $s): ?string => $s === null ? null : (trans()->has('captacion.estados.'.$s) ? __('captacion.estados.'.$s) : (trans()->has('captacion.etapas.'.$s) ? __('captacion.etapas.'.$s) : $s));
@endphp
@if ($events->isEmpty())
    <p class="cap-soft">{{ __('captacion.resumen.sin_actividad') }}</p>
@else
    <ul class="cap-list">
        @foreach ($events as $event)
            <li>
                <strong>{{ __('captacion.eventos.'.$event->tipo) }}</strong>@if ($event->de || $event->a): {{ implode(' → ', array_filter([$name($event->de), $name($event->a)])) }}@endif
                @if ($event->motivo) <span>· {{ Event::why($event->motivo) }}</span> @endif
                <br><small>{{ $event->created_at->timezone('Europe/Madrid')->format('d/m/Y H:i') }} · {{ $event->user?->name ?? __('captacion.campos.automatico') }} · v{{ $event->config_version }}@if (($withOwner ?? false) && $event->opportunity) · <a href="{{ OpportunityPage::getUrl(['oportunidad' => $event->opportunity_id]) }}">{{ $event->opportunity->reference() }}</a>@endif</small>
            </li>
        @endforeach
    </ul>
@endif
