@include('captacion::estilos')
<div class="cap">
    <section>
        <h3>{{ __('captacion.mensajes.asi_se_lee') }}</h3>
        <div class="cap-msg">{{ $sample }}</div>
        <small>{{ __('captacion.mensajes.datos_inventados') }}</small>
    </section>
    @if ($versions->isNotEmpty())
        <section>
            <h3>{{ __('captacion.mensajes.versiones') }}</h3>
            <ul class="cap-list">
                @foreach ($versions as $version)
                    <li><strong>v{{ $version->version }}</strong> · {{ __('captacion.mensajes.estados.'.$version->estado) }} <small>· {{ $version->created_at->timezone('Europe/Madrid')->format('d/m/Y H:i') }}@if ($version->aprobadoPor) · {{ __('captacion.mensajes.aprobado_por', ['nombre' => $version->aprobadoPor->name]) }}@endif</small>
                        <p style="white-space: pre-wrap; margin: .25rem 0 0">{{ $version->cuerpo }}</p></li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
