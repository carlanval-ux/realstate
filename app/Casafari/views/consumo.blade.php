@php
    use App\Casafari\Spending;
    $left = $balance['quedan'] ?? null;
    $phase = $balance === null ? null : ($balance['gratis'] ? 'gratis' : ($left !== null && $left < 10 ? 'aparte' : 'plan'));
@endphp
<div class="cf-consumo">
    <style>
        .cf-consumo { display: grid; gap: 1.25rem; font-size: .875rem; }
        .cf-cards { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); }
        .cf-card { border: 1px solid rgba(128,128,128,.3); border-radius: .75rem; padding: 1rem; display: grid; gap: .35rem; align-content: start; }
        .cf-card strong { font-size: 1.5rem; line-height: 1.2; }
        .cf-card small, .cf-muted { opacity: .75; }
        .cf-bar { height: .4rem; border-radius: 1rem; background: rgba(128,128,128,.25); overflow: hidden; }
        .cf-bar span { display: block; height: 100%; background: #0f766e; }
        .cf-bar.cf-over span { background: #d97706; }
        .cf-phase[aria-current] { border-color: #0f766e; box-shadow: inset 0 0 0 1px #0f766e; }
        .cf-prices { width: 100%; border-collapse: collapse; }
        .cf-prices td { padding: .45rem .25rem; border-top: 1px solid rgba(128,128,128,.25); vertical-align: top; }
        .cf-prices td:last-child { text-align: end; white-space: nowrap; font-weight: 600; }
    </style>

    <div class="cf-cards">
        <div class="cf-card">
            <span>{{ __('casafari.consumo.quedan') }}</span>
            <strong>{{ $left === null ? '—' : number_format($left, 0, ',', '.') }}</strong>
            <small>{{ $balance === null ? __($configured ? 'casafari.consumo.sin_respuesta' : 'casafari.sin_clave.titulo') : __('casafari.consumo.plan', ['plan' => $balance['plan']]) }}</small>
            @if ($until)
                <small>{{ __('casafari.consumo.hasta', ['fecha' => $until->format('d/m/Y')]) }}</small>
            @endif
            @if (filled($balance['parada'] ?? null))
                <small>{{ __('casafari.consumo.parada', ['motivo' => $balance['parada']]) }}</small>
            @endif
        </div>
        @foreach (Spending::PERIODS as $period)
            @php
                $spent = Spending::spent($period);
                $mark = Spending::threshold($period);
            @endphp
            <div class="cf-card">
                <span>{{ __('casafari.consumo.periodos.'.$period) }}</span>
                <strong>{{ Spending::euros($spent) }}</strong>
                <small>{{ __('casafari.consumo.tokens', ['n' => number_format($spent, 0, ',', '.')]) }}</small>
                @if ($mark > 0)
                    <div class="cf-bar {{ $spent >= $mark ? 'cf-over' : '' }}"><span style="width: {{ min(100, (int) round($spent / $mark * 100)) }}%"></span></div>
                    <small>{{ __('casafari.consumo.aviso_en', ['euros' => Spending::euros($mark)]) }}</small>
                @endif
                @if ($period === 'mensual' && Spending::limit() > 0)
                    <small>{{ __('casafari.consumo.tope', ['euros' => Spending::euros(Spending::limit())]) }}</small>
                @endif
            </div>
        @endforeach
    </div>

    <section>
        <h3 style="font-weight:600;margin-bottom:.5rem">{{ __('casafari.consumo.cuando_titulo') }}</h3>
        <div class="cf-cards">
            @foreach (['gratis', 'plan', 'aparte'] as $step)
                <div class="cf-card cf-phase" @if ($phase === $step) aria-current="step" @endif>
                    <span style="font-weight:600">{{ __("casafari.consumo.cuando.{$step}.titulo") }}{{ $phase === $step ? ' · '.__('casafari.consumo.ahora') : '' }}</span>
                    <small>{{ __("casafari.consumo.cuando.{$step}.texto") }}</small>
                </div>
            @endforeach
        </div>
    </section>

    <section>
        <h3 style="font-weight:600;margin-bottom:.5rem">{{ __('casafari.consumo.precios_titulo') }}</h3>
        <table class="cf-prices">
            @foreach ($prices as $kind => $price)
                <tr><td>{{ __('casafari.consumo.precios.'.$kind) }}</td><td>{{ $price }}</td></tr>
            @endforeach
        </table>
        <p class="cf-muted" style="margin-top:.5rem">{{ __('casafari.consumo.precios_nota') }}</p>
    </section>
</div>
