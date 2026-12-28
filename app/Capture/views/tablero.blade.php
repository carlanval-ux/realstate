{{-- The states in the five steps they make up, and a sixth for who is out when looking for someone: all of them fit, and choosing one shows it whole. --}}
@php
    use App\Capture\Funnel;
    use App\Capture\Models\Event;
    use App\Filament\Capture\OpportunityPage;
    $open = $fase !== '' ? $fase : (collect($phases)->first(fn ($phase) => $phase['total'] > 0)['clave'] ?? $phases[0]['clave']);
@endphp
@include('captacion::estilos')
<div class="cap" style="--fases: {{ count($phases) }}">
    <div class="cap-cards cap-pasos" role="group" aria-label="{{ __('captacion.embudo.tablero') }}">
        @foreach ($phases as $phase)
            <button type="button" class="cap-box cap-card" wire:key="fase-{{ $phase['clave'] }}" wire:click="$set('fase', '{{ $fase === $phase['clave'] ? '' : $phase['clave'] }}')" aria-pressed="{{ $fase === $phase['clave'] ? 'true' : 'false' }}">
                <span>{{ __('captacion.embudo.fases.'.$phase['clave']) }}</span>
                <strong>{{ $phase['total'] }}</strong>
                <small>{{ collect($phase['estados'])->map(fn ($n, $state) => __('captacion.estados.'.$state).' '.$n)->implode(' · ') }}</small>
            </button>
        @endforeach
    </div>
    <div class="cap-cols cap-cols--{{ $fase === '' ? 'todas' : 'una' }}">
        @foreach ($phases as $phase)
            @continue($fase !== '' && $fase !== $phase['clave'])
            <section class="cap-col {{ $open === $phase['clave'] ? 'cap-col--abierta' : '' }}" wire:key="col-{{ $phase['clave'] }}">
                <h3>{{ __('captacion.embudo.fases.'.$phase['clave']) }}</h3>
                <div tabindex="0" role="region" aria-label="{{ __('captacion.embudo.fases.'.$phase['clave']) }}">
                    @forelse ($phase['tarjetas'] as $on)
                        <article class="cap-box" wire:key="op-{{ $on->id }}">
                            <div><a href="{{ OpportunityPage::getUrl(['oportunidad' => $on->id]) }}">{{ $on->reference() }}</a><span class="cap-tag @if ($on->revision) cap-tag--ojo @endif">{{ $on->revision ? __('captacion.embudo.por_revisar') : __('captacion.estados.'.$on->estado) }}</span></div>
                            <span>{{ str($on->lead?->titulo ?? $on->person() ?? '')->limit(48) }}</span>
                            @if ($on->lead?->titulo !== null && $on->person() !== null)<small>{{ str($on->person())->limit(40) }}</small>@endif
                            <small>{{ implode(' · ', array_filter([$on->town(), $on->lead?->precio !== null ? number_format($on->lead->precio, 0, ',', '.').' €' : null, $on->perfil ? __('captacion.perfiles.'.$on->perfil) : null, $on->prueba ? __('captacion.embudo.de_prueba') : null])) }}</small>
                            @if ($on->estado === 'clasificado')<small>{{ Event::why($on->motivo) }}</small>@endif
                            <div>
                                <small>{{ $on->responsable?->name ?? __('captacion.embudo.sin_responsable') }}</small>
                                @if (array_diff(Funnel::options($on), ['baja']) !== [])
                                    <button type="button" class="cap-mini" wire:click="mountAction('mover', { id: {{ $on->id }} })" aria-label="{{ __('captacion.acciones.mover') }} {{ $on->reference() }}">{{ __('captacion.acciones.mover') }}</button>
                                @endif
                            </div>
                        </article>
                    @empty
                        <p class="cap-soft">{{ __('captacion.resumen.nada') }}</p>
                    @endforelse
                    @if ($phase['total'] > $phase['tarjetas']->count())
                        <p class="cap-soft">{{ __('captacion.embudo.mas', ['n' => $phase['total'] - $phase['tarjetas']->count()]) }}</p>
                    @endif
                </div>
            </section>
        @endforeach
    </div>
</div>
