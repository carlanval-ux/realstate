{{-- Which time everything below looks at. It goes once, above it. Needs $period; the screen uses PicksPeriod. --}}
@php
    $custom = \App\Casafari\Period::CUSTOM;
    $today = now('Europe/Madrid')->toDateString();
@endphp
<div class="cap-period" role="group" aria-label="{{ __('casafari.periodo.titulo') }}">
    <div class="cap-seg">
        @foreach ([...\App\Casafari\Period::PRESETS, $custom] as $key)
            <button type="button" wire:click="elegirPeriodo('{{ $key }}')" aria-pressed="{{ $period->preset === $key ? 'true' : 'false' }}">{{ __('casafari.periodo.elegir.'.$key) }}</button>
        @endforeach
    </div>
    @if ($period->preset === $custom)
        <label>{{ __('casafari.periodo.desde') }} <input type="date" wire:model.live.debounce.600ms="desde" max="{{ $today }}"></label>
        <label>{{ __('casafari.periodo.hasta') }} <input type="date" wire:model.live.debounce.600ms="hasta" max="{{ $today }}"></label>
    @endif
    <small aria-live="polite">{{ __('casafari.periodo.rango', ['desde' => $period->from->format('d/m/Y'), 'hasta' => $period->to->format('d/m/Y')]) }} · {{ __('casafari.periodo.por.'.$period->step) }}</small>
</div>
