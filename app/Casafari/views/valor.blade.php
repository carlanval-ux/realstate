{{-- Part of an answer, whatever its shape: facts, tables and, inside them, more of the same. --}}
@use('App\Casafari\Answer')
@use('App\Filament\Casafari\ToolsPage')
@if (Answer::isTable($value))
    @php($table = Answer::table($value))
    @php($follow = $may ? array_map(fn (array $row): ?array => Answer::follow($tool, $row), $table['rows']) : [])
    <div class="cf-wide"><table>
        <thead><tr>
            @foreach ($table['columns'] as $column)<th>{{ Answer::label($column) }}</th>@endforeach
            @if (array_filter($follow))<th></th>@endif
        </tr></thead>
        <tbody>
            @foreach ($table['rows'] as $i => $row)
                <tr>
                    @foreach ($table['columns'] as $column)
                        <td>@if ($url = Answer::link($row[$column] ?? null))<a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ __('casafari_api.abrir') }}</a>@else{{ \Illuminate\Support\Str::limit(Answer::text($column, $row[$column] ?? null), 160) }}@endif</td>
                    @endforeach
                    @if (array_filter($follow))
                        <td>@if ($next = $follow[$i] ?? null)<a href="{{ ToolsPage::urlTo($next['h'], $next['datos']) }}">{{ __('casafari_api.ver_mas') }}</a>@endif</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table></div>
@elseif (is_array($value) && array_is_list($value))
    <p>{{ $value === [] ? '—' : implode(', ', array_map(fn ($v): string => is_scalar($v) ? Answer::text('', $v) : json_encode($v, JSON_UNESCAPED_UNICODE), $value)) }}</p>
@elseif (is_array($value))
    {{-- The mark of the next page is for CASAFARI, not for reading. --}}
    @php($facts = array_filter(\Illuminate\Support\Arr::except($value, ['next', 'next_cursor', 'cursor']), fn ($v): bool => is_scalar($v) && $v !== ''))
    @if ($facts !== [])
        <dl class="cf-facts">
            @foreach ($facts as $field => $fact)
                <div><dt>{{ Answer::label((string) $field) }}</dt><dd style="overflow-wrap:anywhere">@if ($url = Answer::link($fact))<a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ __('casafari_api.abrir') }}</a>@else{{ Answer::text((string) $field, $fact) }}@endif</dd></div>
            @endforeach
        </dl>
    @endif
    @foreach ($value as $field => $inner)
        @if (is_array($inner) && $inner !== [])
            @if ($depth === 0)<h2>{{ Answer::label((string) $field) }}</h2>@else<h3 style="font-weight:700;margin:.9rem 0 .35rem">{{ Answer::label((string) $field) }}</h3>@endif
            @if ($depth < 5)
                @include('casafari::valor', ['value' => $inner, 'depth' => $depth + 1])
            @endif
        @endif
    @endforeach
@endif
