@include('captacion::estilos')
<div class="cap">
    <div class="cap-two">
        <section>
            <h3>{{ __('captacion.zonas.programadas') }}</h3>
            @if ($zones->isEmpty())
                <p class="cap-soft">{{ __('captacion.zonas.sin_busquedas') }}</p>
            @else
                <ul class="cap-list">
                    @foreach ($zones as $zone)
                        <li><span class="cap-dot cap-dot--{{ $zone['diaria'] ? 'si' : 'no' }}">{{ $zone['nombre'] }}</span><br><small>{{ $zone['diaria'] ? __('captacion.zonas.proxima', ['dias' => $zone['dias'], 'fecha' => $zone['proxima']]) : __('captacion.zonas.no_programada') }}</small></li>
                    @endforeach
                </ul>
            @endif
        </section>
        <section>
            <h3>{{ __('captacion.zonas.cobertura') }}</h3>
            <ul class="cap-list">
                @foreach ($areas as $area)
                    <li><span class="cap-dot cap-dot--{{ $area['activa'] ? 'si' : 'no' }}">{{ $area['nombre'] }}</span><br><small>{{ __('captacion.zonas.cubiertos', ['n' => $area['n'], 'total' => $area['total']]) }}@if (! $area['activa']) · {{ __('captacion.zonas.preparada') }}@endif</small></li>
                @endforeach
            </ul>
        </section>
    </div>
    @if ($link)<p><a href="{{ $link }}">{{ __('captacion.zonas.cambiar_busquedas') }}</a></p>@endif
</div>
