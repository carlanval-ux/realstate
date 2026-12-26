@include('captacion::estilos')
<div class="cap">
    @include('casafari::periodo')
    @include('casafari::tarjetas', ['tarjetas' => $cards, 'pone' => 'medida', 'elegida' => $measure])
    @include('casafari::grafica', $chart)
    <div class="cap-two">
        @foreach ($cuts as $title => $rows)
            <section class="cap-box"><h3>{{ $title }}</h3>@include('casafari::barras', ['filas' => $rows])</section>
        @endforeach
    </div>
</div>
