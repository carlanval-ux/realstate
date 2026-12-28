@use('App\Filament\Transfers\Figures')
{{-- The body of the summary: what it costs, why and who pays it. The bracket and the formula come only for whoever may see them. --}}
@if ($aviso !== null)
    <p class="tra-aviso {{ $grave ? 'tra-aviso--mal' : 'tra-aviso--ojo' }}">
        @if ($sin_tarifa)
            <strong>{{ __('traspasos.vacio.sin_tarifa') }}</strong><br>
        @endif
        {{ $aviso }}
        @if ($tarifas !== null)
            <a href="{{ $tarifas }}">{{ __('traspasos.acciones.ir_a_tarifas') }}</a>
        @endif
    </p>
@endif

@if ($resultado !== null)
    @php
        $partes = array_filter(['servicio' => $resultado['servicio'], 'revision' => $resultado['revision']]);
        $formula = $resultado['servicio']['formula'] ?? null;
        $venta = App\Transfers\Fees\Calculator::salePrice($resultado);
    @endphp
    <dl class="tra-lineas">
        @if ($resultado['precio'] > 0)
            <div><dt>{{ __('traspasos.resumen.precio') }}</dt><dd>{{ Figures::euros($resultado['precio']) }}</dd></div>
            @if ($resultado['excluido'] > 0)
                <div class="tra-sub tra-soft"><dt>{{ __('traspasos.resumen.excluido') }}</dt><dd>{{ Figures::euros(-$resultado['excluido']) }}</dd></div>
            @endif
        @endif
        @foreach ($partes as $parte => $detalle)
            <div><dt>{{ $parte === 'servicio' ? __('traspasos.modalidades_cortas.'.$detalle['modalidad']) : $detalle['nombre'] }}</dt><dd>{{ Figures::euros($detalle['bruto']) }}</dd></div>
            @foreach ($detalle['suplementos'] as $linea)
                <div class="tra-sub tra-soft"><dt>{{ $linea['nombre'] }}</dt><dd>{{ Figures::euros($linea['importe']) }}</dd></div>
            @endforeach
            @foreach ($detalle['ajustes'] as $linea)
                <div class="tra-sub tra-soft"><dt>{{ $linea['concepto'] }}</dt><dd>{{ Figures::euros($linea['importe']) }}</dd></div>
            @endforeach
        @endforeach
        <div class="tra-suma"><dt>{{ __('traspasos.resumen.base') }}</dt><dd>{{ Figures::euros($resultado['base']) }}</dd></div>
        <div><dt>{{ __('traspasos.resumen.iva', ['tipo' => $resultado['iva_porcentaje']]) }}</dt><dd>{{ Figures::euros($resultado['iva']) }}</dd></div>
    </dl>
    <p class="tra-total"><span>{{ __('traspasos.resumen.total') }}</span> <strong>{{ Figures::euros($resultado['total']) }}</strong></p>

    @if ($venta !== null)
        <p class="tra-fila"><span>{{ __('traspasos.resumen.venta') }} <span class="tra-soft">{{ __('traspasos.resumen.venta_iva') }}</span></span> <strong>{{ Figures::euros($venta) }}</strong></p>
    @endif

    @if ($formula !== null)
        <p class="tra-soft">
            {{ __('traspasos.resumen.tramo', ['n' => $resultado['servicio']['tramo']]) }}
            {{ implode(' + ', array_filter([
                $formula['fijo'] === null ? null : Figures::euros($formula['fijo']),
                $formula['porcentaje'] === null ? null : __('traspasos.resumen.formula_'.$formula['sobre'], ['porcentaje' => Figures::shownPercent($formula['porcentaje']), 'limite' => Figures::euros($formula['limite'])]),
            ])) }}{{ $formula['minimo'] === null ? '' : ' '.__('traspasos.resumen.formula_minimo', ['minimo' => Figures::euros($formula['minimo'])]) }}
        </p>
    @endif

    @if ($resultado['pagadores'] !== [])
        <h4>{{ __('traspasos.resumen.quien_paga') }}</h4>
        <ul class="tra-pagadores">
            @foreach ($resultado['pagadores'] as $pagador)
                <li>
                    <div class="tra-fila"><span>{{ $nombres[$pagador['clave']] ?? __('traspasos.partes.'.$pagador['rol']) }}</span> <strong>{{ Figures::euros($pagador['total']) }}</strong></div>
                    <div class="tra-soft">
                        {{ __('traspasos.resumen.base_iva', ['base' => Figures::euros($pagador['base']), 'iva' => Figures::euros($pagador['iva'])]) }}
                        @if ($pagador['revision'] > 0 && $pagador['servicio'] > 0)
                            <br>{{ __('traspasos.resumen.de_ello', ['servicio' => Figures::euros($pagador['servicio']), 'revision' => Figures::euros($pagador['revision'])]) }}
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
@endif

@if ($falta !== null)
    <p class="tra-aviso tra-aviso--ojo">{{ $falta }}</p>
@endif
@if ($aprobacion)
    <p class="tra-aviso tra-aviso--ojo">{{ __('traspasos.resumen.pide_aprobacion') }}</p>
@endif
