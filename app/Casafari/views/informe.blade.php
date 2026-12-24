@php
    use App\Filament\Intelligence\StudyReport;
    $report = $this->report();
    $d = $report->datos;
    $t = fn (string $key, array $r = []): string => __('casafari.hoja.'.$key, $r);
    $name = fn (string $group, mixed $value): string => ! is_scalar($value) || $value === '' ? '—' : (($s = __("casafari.{$group}.{$value}")) === "casafari.{$group}.{$value}" ? str_replace('_', ' ', (string) $value) : $s);
    $num = fn (mixed $v, string $unit = ''): string => is_numeric($v) && (float) $v > 0 ? number_format((float) $v, 0, ',', '.').$unit : '—';
    $date = fn (mixed $v): string => filled($v) ? (rescue(fn () => \Illuminate\Support\Carbon::parse((string) $v)->format('d/m/Y'), '—', false)) : '—';
    $link = fn (mixed $v): ?string => is_string($v) && preg_match('#^https?://#i', $v) ? $v : null;
    $rows = fn (mixed $v): array => array_values(array_filter(is_array($v) ? $v : [], 'is_array'));
    $home = $d['inmueble'] ?? null;
    $own = $d['propio'] ?? null;
    $value = $d['valoracion'] ?? null;
    $facts = array_filter(match (true) {
        is_array($home) => [
            $t('operacion') => $name('operaciones', $home['operation'] ?? null), $t('precio') => StudyReport::euros(data_get($home, 'price.amount')), $t('precio_m2') => $num(data_get($home, 'price.per_sqm'), ' €/m²'),
            $t('superficie') => $num($home['total_area_sqm'] ?? $home['living_area_sqm'] ?? null, ' m²'), $t('parcela') => $num($home['plot_area_sqm'] ?? null, ' m²'),
            $t('dormitorios') => $num($home['bedrooms'] ?? null), $t('banos') => $num($home['bathrooms'] ?? null), $t('ano') => is_numeric($home['construction_year'] ?? null) && $home['construction_year'] > 0 ? (string) $home['construction_year'] : '—',
            $t('energia') => (string) ($home['energy_rating'] ?? '—'), $t('conservacion') => $name('conservacion', $home['condition'] ?? null), $t('estado') => $name('situacion', $home['status'] ?? null),
            $t('desde') => $date($home['first_seen'] ?? null), $t('lugar') => (string) (($home['address'] ?? null) ?: data_get($home, 'location.name') ?: '—'),
        ],
        is_array($own) => [
            $t('referencia') => (string) ($own['referencia'] ?? '—'), $t('lugar') => (string) ($own['direccion'] ?? '—'), $t('precio') => StudyReport::euros($own['precio'] ?? null),
            $t('superficie') => $num($own['superficie_construida'] ?? $own['superficie_util'] ?? null, ' m²'), $t('dormitorios') => $num($own['dormitorios'] ?? null), $t('banos') => $num($own['banos'] ?? null),
        ],
        default => [],
    }, fn (string $v): bool => $v !== '—' && $v !== '');
@endphp
<x-filament-panels::page>
    <style>
        .cf-sheet { background: #fff; color: #1f2937; border-radius: .75rem; padding: 2rem; max-width: 60rem; margin-inline: auto; width: 100%; font-size: .9rem; line-height: 1.5; box-shadow: 0 1px 3px rgba(0,0,0,.2); }
        .cf-sheet h1 { font-size: 1.4rem; font-weight: 700; line-height: 1.25; }
        .cf-sheet h2 { font-size: 1.05rem; font-weight: 700; margin: 1.5rem 0 .5rem; padding-bottom: .25rem; border-bottom: 2px solid #f97316; }
        .cf-sheet a { color: #0f766e; text-decoration: underline; }
        .cf-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: .6rem 1rem; }
        .cf-facts dt { font-size: .75rem; color: #6b7280; } .cf-facts dd { font-weight: 600; margin: 0; }
        .cf-wide { overflow-x: auto; } .cf-sheet table { width: 100%; border-collapse: collapse; font-size: .82rem; }
        .cf-sheet th { text-align: start; color: #6b7280; font-weight: 600; padding: .35rem .5rem .35rem 0; } .cf-sheet td { padding: .35rem .5rem .35rem 0; border-top: 1px solid #e5e7eb; vertical-align: top; }
        .cf-three { display: grid; grid-template-columns: repeat(3, 1fr); gap: .75rem; } .cf-three > div { border: 1px solid #e5e7eb; border-radius: .5rem; padding: .75rem; } .cf-three strong { display: block; font-size: 1.25rem; }
        .cf-note { font-size: .78rem; color: #6b7280; margin-top: 1.5rem; border-top: 1px solid #e5e7eb; padding-top: .75rem; }
        @media (max-width: 640px) { .cf-sheet { padding: 1.1rem; } .cf-three { grid-template-columns: 1fr; } }
        @media print { @page { margin: 14mm; } body * { visibility: hidden; } .cf-sheet, .cf-sheet * { visibility: visible; } .cf-sheet { position: absolute; inset: 0 auto auto 0; box-shadow: none; padding: 0; max-width: none; } .cf-sheet tr, .cf-three { break-inside: avoid; } .cf-wide { overflow: visible; } }
    </style>
    <article class="cf-sheet">
        <header style="display:flex;justify-content:space-between;gap:1rem;align-items:flex-start;margin-bottom:1rem">
            <div>
                <p style="color:#6b7280">{{ __('casafari.informes.tipo_'.$report->tipo) }} · {{ $report->created_at?->timezone('Europe/Madrid')->format('d/m/Y') }}</p>
                <h1>{{ $report->titulo }}</h1>
            </div>
            <img src="{{ asset('brand/clarto-solutions.svg') }}" alt="CLARTO Solutions" style="height:2.75rem;width:auto">
        </header>

        @if ($facts !== [])
            <dl class="cf-facts">
                @foreach ($facts as $label => $fact)
                    <div><dt>{{ $label }}</dt><dd>{{ $fact }}</dd></div>
                @endforeach
            </dl>
        @endif
        @if ($url = $link($d['enlace'] ?? null))
            <p style="margin-top:.75rem"><a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $t('ver_anuncio') }}</a></p>
        @endif

        @if (is_array($value))
            <h2>{{ $t('valoracion') }}</h2>
            <div class="cf-three">
                @foreach (['fast_sell_price' => 'rapida', 'fair_market_price' => 'mercado', 'out_of_market_price' => 'alto'] as $key => $label)
                    <div><span>{{ $t($label) }}</span><strong>{{ StudyReport::euros($value['precios'][$key] ?? null) }}</strong>
                        <small>{{ $num($value['precios'][$key.'_per_sqm'] ?? null, ' €/m²') }}</small></div>
                @endforeach
            </div>
            @php($stats = $value['estadisticas'] ?? [])
            <p style="margin-top:.75rem">{{ $t('medias', ['precio' => StudyReport::euros($stats['average_price'] ?? null), 'm2' => $num($stats['average_price_per_sqm'] ?? null, ' €/m²'), 'dias' => $num($stats['average_time_on_the_market'] ?? null)]) }}</p>
            @if ($rows($value['comparables'] ?? null) !== [])
                <h2>{{ $t('comparables') }}</h2>
                <div class="cf-wide"><table>
                    <thead><tr><th>{{ $t('lugar') }}</th><th>{{ $t('distancia') }}</th><th>m²</th><th>{{ $t('dormitorios') }}</th><th>{{ $t('precio') }}</th><th>€/m²</th><th>{{ $t('dias') }}</th><th>{{ $t('estado') }}</th></tr></thead>
                    <tbody>
                        @foreach ($rows($value['comparables']) as $c)
                            <tr><td>@if ($u = $link($c['enlace'] ?? null))<a href="{{ $u }}" target="_blank" rel="noopener noreferrer">{{ $c['direccion'] ?: $t('ver') }}</a>@else{{ $c['direccion'] ?? '—' }}@endif</td>
                                <td>{{ is_numeric($c['distancia_km'] ?? null) ? $num($c['distancia_km'] * 1000, ' m') : '—' }}</td><td>{{ $num($c['superficie'] ?? null) }}</td><td>{{ $num($c['dormitorios'] ?? null) }}</td>
                                <td>{{ StudyReport::euros($c['precio'] ?? null) }}</td><td>{{ $num($c['precio_m2'] ?? null) }}</td><td>{{ $num($c['dias'] ?? null) }}</td><td>{{ $name('situacion', $c['estado'] ?? null) }}</td></tr>
                        @endforeach
                    </tbody>
                </table></div>
            @endif
        @elseif (filled($d['valoracion_motivo'] ?? null))
            <h2>{{ $t('valoracion') }}</h2><p>{{ $t('sin_valoracion', ['motivo' => $d['valoracion_motivo']]) }}</p>
        @endif

        @if (is_array($home))
            @if ($rows($home['anuncios'] ?? null) !== [])
                <h2>{{ $t('anuncios') }}</h2>
                <div class="cf-wide"><table>
                    <thead><tr><th>{{ $t('donde') }}</th><th>{{ $t('agencia') }}</th><th>{{ $t('precio') }}</th><th>{{ $t('desde') }}</th><th>{{ $t('estado') }}</th></tr></thead>
                    <tbody>
                        @foreach ($rows($home['anuncios']) as $a)
                            <tr><td>@if ($u = $link($a['enlace'] ?? null))<a href="{{ $u }}" target="_blank" rel="noopener noreferrer">{{ $a['fuente'] ?: $t('ver') }}</a>@else{{ $a['fuente'] ?? '—' }}@endif</td>
                                <td>{{ $a['agencia'] ?? '—' }}</td><td>{{ StudyReport::euros($a['precio'] ?? null) }}</td><td>{{ $date($a['desde'] ?? null) }}</td><td>{{ $name('situacion', $a['estado'] ?? null) }}</td></tr>
                        @endforeach
                    </tbody>
                </table></div>
            @endif
            @if ($rows($home['historial'] ?? null) !== [])
                <h2>{{ $t('historial') }}</h2>
                <div class="cf-wide"><table>
                    <thead><tr><th>{{ $t('fecha') }}</th><th>{{ $t('que') }}</th><th>{{ $t('antes') }}</th><th>{{ $t('despues') }}</th><th>{{ $t('donde') }}</th></tr></thead>
                    <tbody>
                        @foreach ($rows($home['historial']) as $h)
                            <tr><td>{{ $date($h['date'] ?? null) }}</td><td>{{ $name('eventos', ($h['action'] ?? null) ?: ($h['event'] ?? null)) }}</td>
                                @foreach (['old_value', 'new_value'] as $side)<td>{{ is_numeric($h[$side] ?? null) ? StudyReport::euros($h[$side]) : $name('situacion', $h[$side] ?? null) }}</td>@endforeach
                                <td>{{ is_scalar($h['source'] ?? null) ? $h['source'] : '—' }}</td></tr>
                        @endforeach
                    </tbody>
                </table></div>
            @endif
        @endif

        @if ($report->tipo === 'consulta')
            @include('casafari::valor', ['value' => $d['respuesta'] ?? [], 'depth' => 0, 'tool' => $d['h'] ?? '', 'may' => \App\Casafari\Casafari::mayRun(auth()->user(), $report->team_id)])
        @endif

        @if ($report->tipo === 'zona')
            @if ($rows($d['evolucion'] ?? null) !== [])
                @php($max = max(1, ...array_map(fn (array $p): float => (float) ($p['value'] ?? 0), $rows($d['evolucion']))))
                <h2>{{ $t('evolucion') }}</h2>
                <table><tbody>
                    @foreach ($rows($d['evolucion']) as $p)
                        <tr><td style="width:7rem">{{ rescue(fn () => \Illuminate\Support\Carbon::parse((string) $p['date_start'])->locale(app()->getLocale())->isoFormat('MMM YYYY'), '—', false) }}</td>
                            <td><span style="display:block;height:.7rem;border-radius:.2rem;background:#0f766e;print-color-adjust:exact;-webkit-print-color-adjust:exact;width:{{ (int) round((float) ($p['value'] ?? 0) / $max * 100) }}%"></span></td>
                            <td style="width:7rem;text-align:end;font-weight:600">{{ $num($p['value'] ?? null, ' €/m²') }}</td></tr>
                    @endforeach
                </tbody></table>
            @endif
            @foreach (['precios', 'tiempos'] as $part)
                @if ($rows($d[$part] ?? null) !== [])
                    <h2>{{ $t($part) }}</h2>
                    <div class="cf-wide"><table>
                        <thead><tr><th>{{ $t('tramo') }}</th>@if ($part === 'tiempos')<th>{{ $t('dias_media') }}</th>@endif<th>{{ $t('inmuebles') }}</th></tr></thead>
                        <tbody>
                            @foreach ($rows($d[$part]) as $p)
                                <tr @style(['font-weight:700' => $p['is_mean'] ?? false])><td>{{ StudyReport::euros($p['lower_bound'] ?? null) }} – {{ StudyReport::euros($p['upper_bound'] ?? null) }}{{ ($p['is_mean'] ?? false) ? ' · '.$t('media') : '' }}</td>
                                    @if ($part === 'tiempos')<td>{{ $num($p['days_on_market'] ?? null) }}</td>@endif<td>{{ $num($p['properties_count'] ?? null) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @endif
            @endforeach
            @foreach ((array) ($d['faltan'] ?? []) as $part => $reason)
                <p style="margin-top:.75rem">{{ $t('falta', ['parte' => $t($part), 'motivo' => $reason]) }}</p>
            @endforeach
        @endif

        <p class="cf-note">{{ $t('nota', ['fecha' => $report->created_at?->timezone('Europe/Madrid')->format('d/m/Y')]) }}</p>
    </article>
</x-filament-panels::page>
