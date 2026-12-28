@use('App\Filament\Transfers\Figures')
{{-- What would be written down if the operation ended like that (App\Transfers\Deposits::preview), or why it cannot be. Read again as it changes. --}}
<div class="tra" aria-live="polite">
    @include('traspasos::estilos')
    @if ($aviso !== null)
        <p class="tra-aviso tra-aviso--ojo">{{ $aviso }}</p>
    @else
        <dl class="tra-lineas tra-box">
            <div><dt>{{ __('traspasos_arras.cuentas.cobrado') }}</dt><dd>{{ Figures::euros($cuentas['cobrado'] ?? 0) }}</dd></div>
            @if ($cuentas['fijo'] !== null)
                <div class="tra-sub"><dt>{{ __('traspasos_arras.cuentas.fijo') }}</dt><dd>{{ Figures::euros($cuentas['fijo']) }}</dd></div>
                <div class="tra-sub"><dt>{{ __('traspasos_arras.cuentas.iva', ['iva' => Figures::shownPercent($cuentas['iva'])]) }}</dt><dd>{{ Figures::euros($cuentas['fijo_iva']) }}</dd></div>
                <div><dt>{{ __('traspasos_arras.cuentas.debido') }}</dt><dd>{{ Figures::euros($cuentas['fijo'] + $cuentas['fijo_iva']) }}</dd></div>
            @endif
            <div><dt>{{ __('traspasos_arras.cuentas.retenido') }}</dt><dd>{{ Figures::euros($cuentas['retenido']) }}</dd></div>
            <div class="tra-suma"><dt>{{ __('traspasos_arras.cuentas.devolucion') }}</dt><dd>{{ Figures::euros($cuentas['devolucion']) }}</dd></div>
            @if ($cuentas['pendiente'] > 0)
                <div class="tra-suma"><dt>{{ __('traspasos_arras.cuentas.pendiente') }}</dt><dd>{{ Figures::euros($cuentas['pendiente']) }}</dd></div>
            @endif
        </dl>
        @if ($hitos)
            <p class="tra-aviso tra-aviso--ojo">{{ __('traspasos_arras.avisos.hitos_marcados') }}</p>
        @endif
        <p class="tra-soft">{{ __('traspasos_arras.ayudas.estado', ['estado' => __('traspasos_ficha.estados.'.$estado)]) }}</p>
    @endif
</div>
