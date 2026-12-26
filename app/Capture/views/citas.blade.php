@php
    use App\Capture\Models\Event;
    use App\Filament\Capture\OpportunityPage;
@endphp
@include('captacion::estilos')
<div class="cap">
    @if ($appointments->isEmpty())
        <p class="cap-soft">{{ __('captacion.citas.ninguna') }}</p>
    @else
        <ul class="cap-list">
            @foreach ($appointments as $appointment)
                <li wire:key="cita-{{ $appointment->id }}">
                    <strong>{{ $appointment->empieza_en->copy()->timezone('Europe/Madrid')->translatedFormat('l j M · H:i') }}</strong>
                    <span class="cap-tag">{{ __('captacion.modalidades.'.$appointment->modalidad) }}</span>
                    <span class="cap-tag @if (($appointment->estado === 'confirmada' && $appointment->termina_en->isPast()) || $appointment->guessed()) cap-tag--ojo @endif">{{ __('captacion.citas.estados.'.$appointment->estado) }}</span>
                    <br><small>{{ $appointment->user?->name ?? '—' }}@if ($withOwner ?? false) · <a href="{{ OpportunityPage::getUrl(['oportunidad' => $appointment->opportunity_id]) }}">{{ $appointment->opportunity->reference() }}</a> · {{ $appointment->opportunity->town() }}@endif @if ($appointment->motivo) · {{ Event::why($appointment->motivo) }}@endif</small>
                    @if ($appointment->enlace) <br><a href="{{ $appointment->enlace }}" target="_blank" rel="noopener noreferrer">{{ __('captacion.citas.entrar') }}</a>@endif
                    @if (($appointment->estado === 'confirmada' || $appointment->guessed()) && isset($this) && method_exists($this, 'cerrarCitaAction'))
                        <div><button type="button" class="cap-btn" wire:click="mountAction('cerrarCita', { cita: {{ $appointment->id }} })">{{ __('captacion.citas.resultado') }}</button></div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
