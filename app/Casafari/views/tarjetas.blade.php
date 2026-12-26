{{--
    A row of figures. With $pone (a property of the screen) the ones that have «clave» are buttons that choose what is seen
    below. Each one: etiqueta, valor and, when there are, clave, nota, cambio, serie (its shape along the period) and ojo
    (it asks for attention).
--}}
<div class="cap-cards" style="--mitad: {{ (int) ceil(count($tarjetas) / 2) }}; --fila: {{ count($tarjetas) > 6 ? (int) ceil(count($tarjetas) / 2) : count($tarjetas) }}">
    @foreach ($tarjetas as $card)
        @php
            $pick = isset($pone, $card['clave']);
            $line = $card['serie'] ?? [];
            $top = max([1e-9, ...$line]);
            $last = max(1, count($line) - 1);
        @endphp
        <{{ $pick ? 'button' : 'div' }} class="cap-box cap-card {{ ($card['ojo'] ?? false) ? 'cap-card--ojo' : '' }}" @if ($pick) type="button" wire:click="$set('{{ $pone }}', '{{ $card['clave'] }}')" aria-pressed="{{ ($elegida ?? null) === $card['clave'] ? 'true' : 'false' }}" @endif>
            <span>{{ $card['etiqueta'] }}</span>
            <strong>{{ $card['valor'] }}</strong>
            @if (count($line) > 1 && array_sum($line) > 0)
                <svg class="cap-spark" viewBox="0 0 100 20" preserveAspectRatio="none" aria-hidden="true"><polyline points="{{ collect($line)->map(fn ($n, $i) => round(100 * $i / $last, 1).','.round(19 - 18 * $n / $top, 1))->implode(' ') }}" /></svg>
            @endif
            @if (filled($card['cambio'] ?? null))<small>{{ $card['cambio'] }}</small>@endif
            @if (filled($card['nota'] ?? null))<small>{{ $card['nota'] }}</small>@endif
        </{{ $pick ? 'button' : 'div' }}>
    @endforeach
</div>
