{{-- Map of «Inteligencia» (#191): the centre and radius of a market, the polygon drawn vertex by vertex, or the point of a
     comparable. Leaflet comes from the panel's own build (resources/js/app.js sets window.L), loaded on first use;
     OpenStreetMap tiles as in the package's property map. Without the build the map is hidden and the coordinates
     fields next to it still work. State: <path>.lat, <path>.lng and, for a market, <path>.radio_m and <path>.poligono. --}}
@php
    $path = $getStatePath();
    $point = ($mode ?? 'zona') === 'punto';
    $scopePath = $point ? null : preg_replace('/\.zona$/', '.ambito', $path);
    $entry = rescue(fn () => json_decode((string) file_get_contents(public_path('build/manifest.json')), true)['resources/js/app.js'] ?? null, null, false);
    $js = $entry ? asset('build/'.$entry['file']) : null;
    $css = $entry && ! empty($entry['css']) ? asset('build/'.$entry['css'][0]) : null;
    $t = fn (string $key): string => __('inteligencia_pantallas.mapa.'.$key);
@endphp
<div class="space-y-2"
    x-data="{
        map: null, layers: [], ready: false,
        lat: $wire.$entangle('{{ $path }}.lat'),
        lng: $wire.$entangle('{{ $path }}.lng'),
        @if (! $point)
        radio: $wire.$entangle('{{ $path }}.radio_m'),
        poligono: $wire.$entangle('{{ $path }}.poligono'),
        ambito: $wire.$entangle('{{ $scopePath }}'),
        @else
        radio: null, poligono: [], ambito: 'punto',
        @endif
        get visible() { return ['radio', 'poligono', 'punto'].includes(this.ambito) },
        load() {
            if (window.L) { return Promise.resolve() }
            if (! {{ $js ? 'true' : 'false' }}) { return Promise.reject() }
            if (! document.getElementById('clarto-leaflet')) {
                @if ($css) const link = document.createElement('link'); link.rel = 'stylesheet'; link.href = '{{ $css }}'; document.head.appendChild(link); @endif
                const script = document.createElement('script'); script.type = 'module'; script.id = 'clarto-leaflet'; script.src = '{{ $js }}'; document.head.appendChild(script);
            }
            return new Promise((resolve, reject) => { let n = 0; const wait = setInterval(() => { if (window.L) { clearInterval(wait); resolve() } else if (++n > 100) { clearInterval(wait); reject() } }, 50) });
        },
        start() {
            if (this.map || ! this.visible) { return }
            this.load().then(() => {
                const L = window.L, has = this.lat !== null && this.lat !== '' && this.lat !== undefined;
                this.map = L.map(this.$refs.canvas).setView(has ? [Number(this.lat), Number(this.lng)] : [39.4699, -0.3763], has ? 16 : 12);
                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(this.map);
                this.map.on('click', (e) => this.click(e.latlng));
                this.ready = true;
                this.draw(true);
                {{-- A map in a hidden tab measures 0 px and cannot be framed: frame it when it gets a size. --}}
                new ResizeObserver(() => { const before = this.map.getSize().x; this.map.invalidateSize(); if (! before && this.map.getSize().x) { this.draw(true) } }).observe(this.$refs.canvas);
            }).catch(() => { this.ready = false });
        },
        click(p) {
            const r = (n) => Math.round(n * 1e6) / 1e6;
            if (this.ambito === 'poligono') { this.poligono = [...(Array.isArray(this.poligono) ? this.poligono : []), [r(p.lat), r(p.lng)]] }
            else { this.lat = r(p.lat); this.lng = r(p.lng) }
        },
        undo() { this.poligono = (this.poligono || []).slice(0, -1) },
        clear() { this.poligono = [] },
        draw(fit) {
            if (! this.map) { return }
            fit = fit && this.map.getSize().x > 0;
            const L = window.L;
            this.layers.forEach((l) => l.remove()); this.layers = [];
            const has = this.lat !== null && this.lat !== '' && this.lat !== undefined;
            if (this.ambito === 'poligono' && (this.poligono || []).length) {
                const shape = L.polygon(this.poligono, { color: '#ea580c' }).addTo(this.map);
                this.layers.push(shape, ...this.poligono.map((v) => L.circleMarker(v, { radius: 4, color: '#ea580c' }).addTo(this.map)));
                if (fit && this.poligono.length > 2) { this.map.fitBounds(shape.getBounds(), { padding: [20, 20] }) }
            } else if (has) {
                const c = [Number(this.lat), Number(this.lng)];
                this.layers.push(L.circleMarker(c, { radius: 7, color: '#ea580c', fillOpacity: 0.9 }).addTo(this.map));
                if (this.ambito === 'punto' && (fit || this.map.getZoom() < 15 || ! this.map.getBounds().contains(c))) { this.map.setView(c, Math.max(this.map.getZoom(), 16)) }
                if (this.ambito === 'radio') {
                    const circle = L.circle(c, { radius: Number(this.radio) || {{ \App\Intelligence\Studies\MarketArea::DEFAULT_RADIUS }}, color: '#ea580c', fillOpacity: 0.08 }).addTo(this.map);
                    this.layers.push(circle);
                    if (fit) { this.map.fitBounds(circle.getBounds(), { padding: [20, 20] }) }
                }
            }
        },
    }"
    x-init="start(); ['lat', 'lng', 'radio', 'poligono'].forEach((k) => $watch(k, () => draw(false))); $watch('ambito', () => { start(); $nextTick(() => { map && map.invalidateSize(); draw(true) }) })"
>
    <div x-show="visible" x-cloak>
        <div wire:ignore x-ref="canvas" class="w-full overflow-hidden rounded-lg border border-gray-200 dark:border-white/10" style="height: 20rem" role="application" aria-label="{{ $t('etiqueta') }}"></div>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400" x-show="ready" x-text="ambito === 'poligono' ? @js($t('ayuda_poligono')) : (ambito === 'radio' ? @js($t('ayuda_radio')) : @js($t('ayuda_punto')))"></p>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400" x-show="! ready">{{ $t('sin_mapa') }}</p>
        <div class="mt-2 flex gap-2" x-show="ready && ambito === 'poligono'">
            <x-filament::button size="sm" color="gray" x-on:click="undo()" icon="heroicon-m-arrow-uturn-left">{{ $t('deshacer') }}</x-filament::button>
            <x-filament::button size="sm" color="gray" x-on:click="clear()" icon="heroicon-m-trash">{{ $t('borrar') }}</x-filament::button>
            <span class="self-center text-sm text-gray-500" x-text="(poligono || []).length + ' ' + @js($t('vertices'))"></span>
        </div>
    </div>
</div>
