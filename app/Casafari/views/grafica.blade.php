{{-- The chart and, for whoever cannot or does not want to look at it, the same figures. Needs $titulo, $period, $valores and, to compare, $antes. --}}
@php
    $data = ['titulo' => $titulo, 'etiquetas' => $period->labels(), 'valores' => $valores, 'antes' => $antes ?? [], 'alto' => $alto ?? '230px'];
    $number = fn ($n): string => number_format((float) $n, is_float($n) ? 2 : 0, ',', '.');
@endphp
<div class="cap-chart">
    @livewire('clarto-grafica', $data, key('grafica-'.md5((string) json_encode($data))))
    @if (array_sum($data['valores']) + array_sum($data['antes']) != 0)
        <details class="cap-more">
            <summary>{{ __('casafari.periodo.tabla') }}<span class="fi-sr-only">: {{ $titulo }}</span></summary>
            <div class="cap-scroll cap-scroll--alto" tabindex="0" role="region" aria-label="{{ $titulo }}">
                <table class="cap-table">
                    <thead><tr><th scope="col">{{ __('casafari.periodo.desde') }}</th><th scope="col" class="n">{{ __('casafari.periodo.actual') }}</th>@if ($data['antes'] !== [])<th scope="col" class="n">{{ __('casafari.periodo.anterior') }}</th>@endif</tr></thead>
                    <tbody>
                        @foreach ($data['etiquetas'] as $i => $label)
                            <tr><th scope="row">{{ $label }}</th><td class="n">{{ $number($data['valores'][$i]) }}</td>@if ($data['antes'] !== [])<td class="n">{{ $number($data['antes'][$i] ?? 0) }}</td>@endif</tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</div>
