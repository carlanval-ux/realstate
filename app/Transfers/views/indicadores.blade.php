@use('App\Filament\Transfers\Figures')
@use('App\Transfers\Charges')
{{-- How the transfers go (App\Transfers\Indicators). What cannot be worked out is said, not shown as a zero. --}}
@php
    $texto = fn (string $clave, array $datos = []): string => __('traspasos_indicadores.'.$clave, $datos);
    $dias = fn (?int $dias): string => $dias === null ? '—' : trans_choice('traspasos_indicadores.dias', $dias, ['dias' => $dias]);
@endphp
<div class="tra">
    @include('traspasos::estilos')
    <section class="tra-box tra" aria-labelledby="ind-ahora">
        <h3 id="ind-ahora">{{ $texto('ahora') }}</h3>
        <dl class="tra-lineas">
            @foreach ($cifras['estados'] as $estado => $cuantos)
                <div><dt>{{ __('traspasos_ficha.estados.'.$estado) }}</dt><dd>{{ $cuantos }}</dd></div>
            @endforeach
        </dl>
    </section>

    <section class="tra-box tra" aria-labelledby="ind-periodo">
        <h3 id="ind-periodo">{{ $texto('en_periodo', ['periodo' => $texto('periodos.'.$periodo)]) }}</h3>
        @if ($cifras['periodo']['generados'] === 0 && $cifras['periodo']['cerrados'] === 0)
            <p class="tra-soft">{{ $texto('sin_datos') }}</p>
        @else
            <dl class="tra-lineas">
                @foreach (['generados', 'aceptados', 'sin_respuesta', 'rechazados'] as $dato)
                    <div @class(['tra-sub' => $dato !== 'generados'])><dt>{{ $texto('datos.'.$dato) }}</dt><dd>{{ $cifras['periodo'][$dato] }}</dd></div>
                @endforeach
                <div class="tra-suma"><dt>{{ $texto('datos.aceptacion') }}</dt><dd>{{ $cifras['periodo']['aceptacion'] === null ? '—' : $cifras['periodo']['aceptacion'].' %' }}</dd></div>
                <div><dt>{{ $texto('datos.cerrados') }}</dt><dd>{{ $cifras['periodo']['cerrados'] }}</dd></div>
                <div><dt>{{ $texto('datos.dias') }}</dt><dd>{{ $dias($cifras['periodo']['dias']) }}</dd></div>
            </dl>
            <p class="tra-soft">{{ $texto('ayudas.versiones') }}</p>
        @endif
    </section>

    @if ($cifras['personas'] !== null && $cifras['personas'] !== [])
        <section class="tra-box tra" aria-labelledby="ind-personas">
            <h3 id="ind-personas">{{ $texto('personas') }}</h3>
            <div class="tra-scroll" tabindex="0" role="region" aria-labelledby="ind-personas">
                <table class="tra-tabla">
                    <thead><tr>
                        <th scope="col">{{ $texto('datos.nombre') }}</th>
                        @foreach (['en_curso', 'generados', 'aceptados', 'aceptacion', 'cerrados', 'dias'] as $dato)
                            <th scope="col" class="n">{{ $texto('columnas.'.$dato) }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($cifras['personas'] as $persona)
                            <tr>
                                <th scope="row">{{ $persona['nombre'] ?? $texto('nadie') }}</th>
                                @foreach (['en_curso', 'generados', 'aceptados'] as $dato)
                                    <td class="n">{{ $persona[$dato] }}</td>
                                @endforeach
                                <td class="n">{{ $persona['aceptacion'] === null ? '—' : $persona['aceptacion'].' %' }}</td>
                                <td class="n">{{ $persona['cerrados'] }}</td>
                                <td class="n">{{ $dias($persona['dias']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($cifras['dinero'] !== null)
        <section class="tra-box tra" aria-labelledby="ind-dinero">
            <h3 id="ind-dinero">{{ $texto('dinero') }}</h3>
            <dl class="tra-lineas">
                @foreach (Charges::SUMS as $suma)
                    <div @class(['tra-suma' => $suma === 'pendiente'])><dt>{{ __('traspasos_cobros.resumen.'.$suma) }}</dt><dd>{{ Figures::euros($cifras['dinero'][$suma]) }}</dd></div>
                @endforeach
            </dl>
            <p class="tra-soft">{{ $texto('ayudas.dinero') }}</p>
        </section>
    @endif
</div>
