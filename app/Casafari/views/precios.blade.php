@php
    $t = fn (string $key): string => __('casafari.consumo.'.$key);
    $left = $balance['quedan'] ?? null;
    $phase = $balance === null ? null : ($balance['gratis'] ? 'gratis' : ($left !== null && $left < 10 ? 'aparte' : 'plan'));
@endphp
@include('captacion::estilos')
<div class="cap">
    <section>
        <h3>{{ $t('cuando_titulo') }}</h3>
        <div class="cap-cards" style="grid-template-columns: repeat(auto-fit, minmax(min(13rem, 100%), 1fr))">
            @foreach (['gratis', 'plan', 'aparte'] as $step)
                <div class="cap-box cap-card" @if ($phase === $step) aria-current="step" style="border-color: var(--primary-600); box-shadow: inset 0 0 0 1px var(--primary-600)" @endif>
                    <span style="font-weight: 600">{{ $t("cuando.{$step}.titulo") }}{{ $phase === $step ? ' · '.$t('ahora') : '' }}</span>
                    <small>{{ $t("cuando.{$step}.texto") }}</small>
                </div>
            @endforeach
        </div>
    </section>
    <section>
        <h3>{{ $t('precios_titulo') }}</h3>
        <table class="cap-table">
            <tbody>
                @foreach ($prices as $kind => $price)
                    <tr><th scope="row">{{ $t('precios.'.$kind) }}</th><td class="n">{{ $price }}</td></tr>
                @endforeach
            </tbody>
        </table>
        <p class="cap-soft" style="margin-top: .5rem">{{ $t('precios_nota') }}</p>
    </section>
</div>
