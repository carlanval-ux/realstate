@php
    use App\Capture\Models\Event;
    use App\Filament\Capture\OpportunityPage;
@endphp
@include('captacion::estilos')
<div class="cap">
    <div class="cap-board" role="region" aria-label="{{ __('captacion.embudo.tablero') }}" tabindex="0">
        @foreach ($columns as $column)
            <section class="cap-col" wire:key="col-{{ $column['estado'] }}">
                <h3><span>{{ __('captacion.estados.'.$column['estado']) }}</span><span>{{ $column['total'] }}</span></h3>
                @foreach ($column['tarjetas'] as $on)
                    <article class="cap-box" wire:key="op-{{ $on->id }}">
                        <a href="{{ OpportunityPage::getUrl(['oportunidad' => $on->id]) }}">{{ $on->reference() }}</a>
                        <span>{{ str($on->lead?->titulo ?? $on->person() ?? '')->limit(60) }}</span>
                        <small>{{ implode(' · ', array_filter([$on->town(), $on->lead?->precio !== null ? number_format($on->lead->precio, 0, ',', '.').' €' : null])) }}</small>
                        <span>@if ($on->perfil)<span class="cap-tag">{{ __('captacion.perfiles.'.$on->perfil) }}</span>@endif @if ($on->prueba)<span class="cap-tag">{{ __('captacion.embudo.de_prueba') }}</span>@endif @if ($on->revision)<span class="cap-tag cap-tag--ojo">{{ __('captacion.embudo.por_revisar') }}</span>@endif</span>
                        @if ($on->estado === 'clasificado')<small>{{ Event::why($on->motivo) }}</small>@endif
                        <small>{{ $on->responsable?->name ?? __('captacion.embudo.sin_responsable') }}</small>
                        @if (array_diff(\App\Capture\Funnel::options($on), ['baja']) !== [])
                            <div><button type="button" class="cap-btn" wire:click="mountAction('mover', { id: {{ $on->id }} })" aria-label="{{ __('captacion.acciones.mover') }} {{ $on->reference() }}">{{ __('captacion.acciones.mover') }}</button></div>
                        @endif
                    </article>
                @endforeach
                @if ($column['total'] > $column['tarjetas']->count())
                    <p class="cap-soft">{{ __('captacion.embudo.mas', ['n' => $column['total'] - $column['tarjetas']->count()]) }}</p>
                @endif
            </section>
        @endforeach
    </div>
</div>
