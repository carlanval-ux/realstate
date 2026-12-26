{{-- How much of each: a list of [label, amount and, if it is not written as it is, how]. --}}
@if ($filas === [])
    <p class="cap-soft">{{ __('casafari.periodo.vacio') }}</p>
@else
    <div class="cap-bars">
        @foreach ($filas as $row)
            <div class="cap-bar"><span>{{ $row[0] }}</span><i style="width: {{ $row[1] > 0 ? max(1, round(100 * $row[1] / max(array_column($filas, 1)), 1)) : 0 }}%" aria-hidden="true"></i><b>{{ $row[2] ?? $row[1] }}</b></div>
        @endforeach
    </div>
@endif
