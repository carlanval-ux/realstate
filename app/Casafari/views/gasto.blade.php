@include('captacion::estilos')
<div class="cap">
    @include('casafari::periodo')
    <div class="cap-two cap-two--wide">
        @include('casafari::grafica', $chart)
        <section class="cap-box">
            <div class="cap-cabeza"><h3>{{ __('casafari.consumo.en_que') }}</h3><strong>{{ $total }}</strong></div>
            <p class="cap-soft">{{ $change }}</p>
            @include('casafari::barras', ['filas' => $operations])
        </section>
    </div>
</div>
