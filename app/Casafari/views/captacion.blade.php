{{-- «Captación automática › Resumen»: figures, coverage map (Leaflet from the panel's build, as in the map field of
     «Inteligencia») and the same coverage in words next to it, for whoever cannot use the map. --}}
@php
    $t = fn (string $key, array $r = []): string => __('casafari_captacion.resumen.'.$key, $r);
    $entry = rescue(fn () => json_decode((string) file_get_contents(public_path('build/manifest.json')), true)['resources/js/app.js'] ?? null, null, false);
    $js = $entry ? asset('build/'.$entry['file']) : null;
    $css = $entry && ! empty($entry['css']) ? asset('build/'.$entry['css'][0]) : null;
@endphp
<div class="cf-cap">
    <style>
        .cf-cap { display: grid; gap: 1rem; font-size: .875rem; }
        .cf-cap-cards { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fit, minmax(8.75rem, 1fr)); }
        .cf-cap-card { border: 1px solid rgba(128,128,128,.3); border-radius: .75rem; padding: .6rem .75rem; display: grid; gap: .15rem; align-content: start; }
        .cf-cap-card strong { font-size: 1.1rem; line-height: 1.3; }
        .cf-cap small { opacity: .8; }
        .cf-cap-two { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr); }
        @media (min-width: 64rem) { .cf-cap-two { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); } }
        .cf-cap-map { height: 18rem; border: 1px solid rgba(128,128,128,.3); border-radius: .75rem; overflow: hidden; isolation: isolate; }
        .cf-cap-key { display: flex; flex-wrap: wrap; gap: .35rem 1rem; margin-top: .5rem; }
        .cf-cap-key i { display: inline-block; width: .8rem; height: .8rem; border-radius: .2rem; border: 1px solid; margin-inline-end: .35rem; vertical-align: -.1rem; }
        .cf-cap-list { width: 100%; border-collapse: collapse; }
        .cf-cap-list th, .cf-cap-list td { padding: .4rem .25rem; border-bottom: 1px solid rgba(128,128,128,.25); text-align: start; vertical-align: top; }
        .cf-cap-list td:not(:first-child), .cf-cap-list th:not(:first-child) { text-align: end; white-space: nowrap; }
    </style>

    <div class="cf-cap-cards">
        @foreach ($cards as [$label, $value, $note])
            <div class="cf-cap-card"><span>{{ $label }}</span><strong>{{ $value }}</strong><small>{{ $note }}</small></div>
        @endforeach
    </div>

    <div class="cf-cap-two">
        <div x-data="{
                ready: true,
                load() {
                    if (window.L) { return Promise.resolve() }
                    if (! {{ $js ? 'true' : 'false' }}) { return Promise.reject() }
                    if (! document.getElementById('clarto-leaflet')) {
                        @if ($css) const link = document.createElement('link'); link.rel = 'stylesheet'; link.href = '{{ $css }}'; document.head.appendChild(link); @endif
                        const script = document.createElement('script'); script.type = 'module'; script.id = 'clarto-leaflet'; script.src = '{{ $js }}'; document.head.appendChild(script);
                    }
                    return new Promise((resolve, reject) => { let n = 0; const wait = setInterval(() => { if (window.L) { clearInterval(wait); resolve() } else if (++n > 100) { clearInterval(wait); reject() } }, 50) });
                },
                async start() {
                    try {
                        const [shapes] = await Promise.all([fetch('{{ asset('casafari/municipios.json') }}').then((r) => r.json()), this.load()]);
                        const L = window.L, towns = @js($towns), looks = { auto: { color: '#0f766e', fillOpacity: .45 }, parada: { color: '#d97706', fillOpacity: .3 }, sin: { color: '#64748b', fillOpacity: .15 }, futura: { color: '#64748b', fillOpacity: .05, dashArray: '4 4' } };
                        const map = L.map(this.$refs.map, { scrollWheelZoom: false }).setView([39.55, -0.35], 10);
                        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 16, attribution: '&copy; OpenStreetMap · © IGN' }).addTo(map);
                        const all = L.featureGroup(Object.entries(towns).filter(([ine]) => shapes[ine]).map(([ine, town]) => {
                            const label = document.createElement('span');
                            label.textContent = town.texto;
                            return L.polygon(shapes[ine], { weight: 1.5, ...looks[town.estado] }).bindTooltip(label, { sticky: true });
                        })).addTo(map);
                        const frame = () => { map.invalidateSize(); if (map.getSize().x && all.getLayers().length) { map.fitBounds(all.getBounds(), { padding: [8, 8] }) } };
                        frame();
                        let width = map.getSize().x;
                        new ResizeObserver(() => { if (this.$refs.map.clientWidth !== width) { width = this.$refs.map.clientWidth; frame() } }).observe(this.$refs.map);
                    } catch (e) { this.ready = false }
                },
            }" x-init="start()">
            <div wire:ignore x-ref="map" x-show="ready" class="cf-cap-map" role="application" aria-label="{{ $t('mapa') }}"></div>
            <p x-show="! ready" x-cloak>{{ $t('sin_mapa') }}</p>
            <div class="cf-cap-key">
                @foreach (['auto' => '#0f766e', 'parada' => '#d97706', 'sin' => '#64748b', 'futura' => '#64748b'] as $state => $color)
                    <span><i style="color: {{ $color }}; background: {{ $color }}{{ ['auto' => '73', 'parada' => '4d', 'sin' => '26', 'futura' => '0d'][$state] }}; {{ $state === 'futura' ? 'border-style: dashed' : '' }}"></i>{{ $t('leyenda.'.$state) }}</span>
                @endforeach
            </div>
        </div>
        <div>
            <table class="cf-cap-list">
                <thead><tr><th scope="col">{{ $t('zona') }}</th><th scope="col">{{ $t('municipios') }}</th><th scope="col">{{ $t('anuncios_mes') }}</th></tr></thead>
                <tbody>
                    @foreach ($areas as $area)
                        <tr><td>{{ $area['nombre'] }}@if (! $area['activa']) <small>· {{ __('casafari_captacion.zonas.preparada') }}</small>@endif</td><td>{{ $area['cubiertos'] }} / {{ $area['total'] }}</td><td>{{ $area['anuncios'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <p style="margin-top:.75rem"><small>{{ $t('diferencia') }}</small></p>
        </div>
    </div>
</div>
