@php
    use App\Casafari\Spending;
    $t = fn (string $key, array $r = []): string => __('casafari.consumo.'.$key, $r);
    $left = $balance['quedan'] ?? null;
@endphp
@include('captacion::estilos')
<div class="cap">
    <div class="cap-cards" style="--mitad: 2; --fila: 4">
        <div class="cap-box cap-card">
            <span>{{ $t('quedan') }}</span>
            <strong>{{ $left === null ? '—' : number_format($left, 0, ',', '.') }}</strong>
            <small>{{ $balance === null ? __($configured ? 'casafari.consumo.sin_respuesta' : 'casafari.sin_clave.titulo') : $t('plan', ['plan' => $balance['plan']]) }}</small>
            @if ($until)<small>{{ $t('hasta', ['fecha' => $until->format('d/m/Y')]) }}</small>@endif
            @if (filled($balance['parada'] ?? null))<small>{{ $t('parada', ['motivo' => $balance['parada']]) }}</small>@endif
        </div>
        @foreach (Spending::PERIODS as $period)
            @php
                $spent = Spending::spent($period);
                $mark = Spending::threshold($period);
            @endphp
            <div class="cap-box cap-card">
                <span>{{ $t('periodos.'.$period) }}</span>
                <strong>{{ Spending::euros($spent) }}</strong>
                <small>{{ $t('tokens', ['n' => number_format($spent, 0, ',', '.')]) }}</small>
                @if ($mark > 0)
                    <div class="cap-meter {{ $spent >= $mark ? 'cap-meter--ojo' : '' }}" aria-hidden="true"><i style="width: {{ min(100, (int) round($spent / $mark * 100)) }}%"></i></div>
                    <small>{{ $t('aviso_en', ['euros' => Spending::euros($mark)]) }}</small>
                @endif
                @if ($period === 'mensual' && Spending::limit() > 0)<small>{{ $t('tope', ['euros' => Spending::euros(Spending::limit())]) }}</small>@endif
            </div>
        @endforeach
    </div>
</div>
