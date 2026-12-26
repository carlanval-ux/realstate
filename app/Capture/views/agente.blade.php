@include('captacion::estilos')
<div class="cap">
    <ul class="cap-list">
        @foreach ($steps as [$label, $done])
            <li><span class="cap-dot cap-dot--{{ $done ? 'si' : 'no' }}">{{ $label }}</span> <small>· {{ __($done ? 'captacion.agente.hecho' : 'captacion.agente.pendiente') }}</small></li>
        @endforeach
    </ul>
    <p class="cap-soft">{{ __('captacion.agente.aviso') }}</p>
</div>
