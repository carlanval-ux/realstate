@php use App\Capture\Models\Event; @endphp
@include('captacion::estilos')
<div class="cap">
    @if ($missing !== [])
        <section class="cap-box">
            <h3>{{ __('captacion.campanas.falta_algo') }}</h3>
            <ul class="cap-list">@foreach ($missing as $line)<li>{{ $line }}</li>@endforeach</ul>
        </section>
    @endif
    <section class="cap-box">
        <h3>{{ __('captacion.campanas.ensayo') }}</h3>
        <p><strong>{{ __('captacion.campanas.ensayo_listos', ['n' => $counts['listos'], 'total' => $counts['total']]) }}</strong><br><small>{{ $next === null ? __('captacion.campanas.sin_horario') : __('captacion.campanas.primer_envio', ['fecha' => $next]) }}</small></p>
        @if ($counts['motivos'] !== [])
            <table class="cap-table">
                <thead><tr><th scope="col">{{ __('captacion.campanas.por_que_no') }}</th><th scope="col" class="n">{{ __('captacion.campanas.cuantos') }}</th></tr></thead>
                <tbody>@foreach ($counts['motivos'] as $why => $n)<tr><td>{{ Event::why($why) }}</td><td class="n">{{ $n }}</td></tr>@endforeach</tbody>
            </table>
        @endif
    </section>
    @foreach ($texts as $profile => $text)
        <section>
            <h3>{{ __('captacion.perfiles.'.$profile) }}</h3>
            <div class="cap-msg">{{ $text }}</div>
        </section>
    @endforeach
</div>
