{{-- Opportunities in a few words, each with its link. --}}
@php
    use App\Capture\Models\Event;
    use App\Filament\Capture\OpportunityPage;
@endphp
@if ($opportunities->isEmpty())
    <p class="cap-soft">{{ __('captacion.resumen.nada') }}</p>
@else
    <ul class="cap-list">
        @foreach ($opportunities as $on)
            <li>
                <a href="{{ OpportunityPage::getUrl(['oportunidad' => $on->getKey()]) }}">{{ $on->reference() }}</a> {{ str($on->lead?->titulo ?? $on->person() ?? '')->limit(70) }}
                <br><small>{{ implode(' · ', array_filter([$on->town(), $on->lead?->precio !== null ? number_format($on->lead->precio, 0, ',', '.').' €' : null, __('captacion.estados.'.$on->estado), Event::why($on->motivo)])) }}</small>
            </li>
        @endforeach
    </ul>
@endif
