{{-- Google Places (API New), only with a key (config services.google_places.key: «Proveedores de servicios → Google Places»,
     else GOOGLE_PLACES_KEY; referrer-restricted to the panel's host): suggestions under the address fields marked
     data-places='{"cp":…,"ine":…,"city":…,"country":…}' (/alta) or data-places="cp=…;ine=…" (the panel: Filament
     escapes an attribute's quotes as \", see App\Filament\MunicipalityField::places). The place chosen fills street and
     number, postcode and the municipality, which goes through the INE's list ($municipios, same answer as
     /alta/{codigo}/municipios) like a typed one. line (true or 1): a one-line address (no postcode or town fields):
     «Street, number, postcode Municipality (INE)». Panel (Livewire) and /alta (plain form) alike.

     The suggestions are our own list under the field (a <datalist> showed only an arrow, and nothing on phones): a
     combobox (arrows, Enter, Esc, click or tap) with «Google Maps» under it, as Google's attribution rules ask when
     Places data is shown without a map. Styles go through element.style, which /alta's CSP (style nonce) allows.
     Google gets the origin only (referrerPolicy strict-origin: /alta's «no-referrer» would hide what the key is
     restricted to). --}}
<script @isset($nonce) nonce="{{ $nonce }}" @endisset>
(function () {
    var key = @json($key), towns = @json($municipios), lang = (document.documentElement.lang || 'es').slice(0, 2), token = null, timer, seq = 0,
        box, listbox, owner = null, items = [], active = -1;
    function options(input) {
        var raw = input.getAttribute('data-places'), map = {};
        if (raw.charAt(0) === '{') { return JSON.parse(raw); }
        raw.split(';').forEach(function (pair) { var kv = pair.split('='); if (kv[0]) { map[kv[0]] = kv[1]; } });
        return map;
    }
    function root(input) { return input.form || input.closest('[wire\\:id]') || document; }
    function field(input, name) { return (input.form && input.form.elements[name]) || root(input).querySelector('[id$=".' + name + '"]'); }
    function setter(input) {
        var model = Array.prototype.find.call(input.attributes, function (a) { return a.name.indexOf('wire:model') === 0; }), host = input.closest('[wire\\:id]');
        if (model && host && window.Livewire) {
            var base = model.value.replace(/[^.]+$/, ''), wire = window.Livewire.find(host.getAttribute('wire:id'));
            return function (name, value) { wire.set(base + name, value); };
        }
        return function (name, value) { var el = field(input, name); if (el) { el.value = value; el.dispatchEvent(new Event('input', { bubbles: true })); } };
    }
    function google(path, body) {
        return fetch('https://places.googleapis.com/v1/' + path, body
            ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Goog-Api-Key': key }, body: JSON.stringify(body), referrerPolicy: 'strict-origin' }
            : { headers: { 'X-Goog-Api-Key': key, 'X-Goog-FieldMask': 'addressComponents' }, referrerPolicy: 'strict-origin' }).then(function (r) { return r.json(); });
    }
    function part(place, type, short) {
        var c = (place.addressComponents || []).find(function (c) { return (c.types || []).indexOf(type) >= 0; });
        return c ? (short ? c.shortText : c.longText) : '';
    }
    function choose(input, map, id) {
        google('places/' + encodeURIComponent(id) + '?languageCode=' + lang + '&sessionToken=' + token).then(function (place) {
            token = null;
            if (part(place, 'country', true) !== 'ES') { return; }
            var set = setter(input), cp = part(place, 'postal_code'), town = part(place, 'locality') || part(place, 'administrative_area_level_3'),
                street = [part(place, 'route'), part(place, 'street_number')].filter(Boolean).join(', ');
            function write(name) {
                input.value = map.line ? [street, [cp, name].filter(Boolean).join(' ')].filter(Boolean).join(', ') : street;
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
            write(town);
            if (map.cp && cp) { set(map.cp, cp); }
            if (!town || !/^\d{5}$/.test(cp)) { return; }
            fetch(towns + (towns.indexOf('?') < 0 ? '?' : '&') + 'q=' + encodeURIComponent(town) + '&cp=' + cp, { headers: { Accept: 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (answer) {
                    var m = (answer.municipios || [])[0];
                    if (m && map.line) { write(m.nombre); }
                    if (m && map.city) { set(map.city, m.nombre); }
                    if (m && map.ine) { set(map.ine, m.ine); }
                });
        }).catch(function () {});
    }

    // The list: fixed under the field (inside Filament's modals too), one per page, reused by every address field.
    function css(el, styles) { for (var k in styles) { el.style[k] = styles[k]; } return el; }
    function dark() { return document.documentElement.classList.contains('dark'); }
    function build() {
        if (box) { return; }
        box = css(document.createElement('div'), { position: 'fixed', zIndex: '2147483000', display: 'none', boxSizing: 'border-box', borderRadius: '0.5rem',
            boxShadow: '0 10px 25px rgba(0,0,0,.18)', overflow: 'hidden', fontFamily: 'inherit', fontSize: '0.9rem', lineHeight: '1.3', textAlign: 'left' });
        listbox = css(document.createElement('div'), { maxHeight: '16rem', overflowY: 'auto' });
        listbox.id = 'clarto-places-lista';
        listbox.setAttribute('role', 'listbox');
        var credit = css(document.createElement('div'), { padding: '0.3rem 0.75rem', fontSize: '0.75rem', textAlign: 'right', color: '#5f6368' });
        credit.textContent = 'Google Maps';
        box.appendChild(listbox);
        box.appendChild(credit);
        box.addEventListener('mousedown', function (e) { e.preventDefault(); });   // the field keeps the focus
        document.body.appendChild(box);
    }
    function place() {
        if (!owner || !owner.isConnected) { close(); return; }
        var r = owner.getBoundingClientRect(), below = window.innerHeight - r.bottom;
        css(box, { left: Math.max(4, r.left) + 'px', width: Math.max(r.width, 260) + 'px', top: below < 220 && r.top > below ? 'auto' : (r.bottom + 4) + 'px',
            bottom: below < 220 && r.top > below ? (window.innerHeight - r.top + 4) + 'px' : 'auto' });
    }
    function open() { return box && box.style.display !== 'none'; }
    function close() {
        if (box) { box.style.display = 'none'; }
        if (owner) { owner.setAttribute('aria-expanded', 'false'); owner.removeAttribute('aria-activedescendant'); }
        items = [];
        active = -1;
    }
    function mark(i) {
        active = i;
        items.forEach(function (it, j) {
            it.el.setAttribute('aria-selected', j === i ? 'true' : 'false');
            css(it.el, { background: j === i ? (dark() ? '#374151' : '#eef2ff') : 'transparent' });
        });
        if (i < 0) { owner.removeAttribute('aria-activedescendant'); return; }
        owner.setAttribute('aria-activedescendant', items[i].el.id);
        items[i].el.scrollIntoView({ block: 'nearest' });
    }
    function show(input, map, suggestions) {
        build();
        close();
        owner = input;
        listbox.textContent = '';
        var d = dark();
        css(box, { background: d ? '#1f2937' : '#fff', color: d ? '#f3f4f6' : '#111827', border: '1px solid ' + (d ? '#4b5563' : '#d1d5db') });
        suggestions.forEach(function (s, i) {
            var el = css(document.createElement('div'), { padding: '0.55rem 0.75rem', cursor: 'pointer' });
            el.id = 'clarto-places-opcion-' + i;
            el.setAttribute('role', 'option');
            el.setAttribute('aria-selected', 'false');
            el.textContent = s.text;
            el.addEventListener('mousemove', function () { if (active !== i) { mark(i); } });
            el.addEventListener('click', function () { pick(i); });
            listbox.appendChild(el);
            items.push({ el: el, id: s.id, text: s.text, map: map });
        });
        if (!items.length) { return; }
        input.setAttribute('aria-expanded', 'true');
        box.style.display = 'block';
        place();
    }
    function pick(i) {
        var it = items[i], input = owner;
        close();
        if (!it || !input) { return; }
        input.value = it.text;
        choose(input, it.map, it.id);
    }
    function combobox(input) {
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-controls', 'clarto-places-lista');
        input.setAttribute('autocomplete', 'off');
        if (!input.hasAttribute('aria-expanded')) { input.setAttribute('aria-expanded', 'false'); }
    }

    document.addEventListener('input', function (e) {
        var input = e.target;
        if (!e.isTrusted || !input.matches || !input.matches('input[data-places]')) { return; }
        var map = options(input), country = map.country && field(input, map.country), mine = ++seq;
        combobox(input);
        clearTimeout(timer);
        if ((country && country.value && country.value !== 'ES') || input.value.trim().length < 4) { close(); return; }
        timer = setTimeout(function () {
            token = token || (window.crypto && crypto.randomUUID ? crypto.randomUUID() : String(Date.now()));
            google('places:autocomplete', { input: input.value, sessionToken: token, languageCode: lang, includedRegionCodes: ['es'] }).then(function (answer) {
                if (mine !== seq || document.activeElement !== input) { return; }   // typed on, or left the field
                show(input, map, (answer.suggestions || []).filter(function (s) { return s.placePrediction; })
                    .map(function (s) { return { id: s.placePrediction.placeId, text: s.placePrediction.text.text }; }));
            }).catch(function () {});
        }, 300);
    });
    document.addEventListener('focusin', function (e) { if (e.target.matches && e.target.matches('input[data-places]')) { combobox(e.target); } });
    // Capture phase: Esc closes the list, not the Filament modal around it; Enter picks instead of submitting.
    document.addEventListener('keydown', function (e) {
        if (!open() || e.target !== owner || !items.length) { return; }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            mark(e.key === 'ArrowDown' ? (active + 1) % items.length : (active <= 0 ? items.length : active) - 1);
        } else if (e.key === 'Enter' && active >= 0) {
            pick(active);
        } else if (e.key === 'Escape') {
            close();
        } else {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
    }, true);
    document.addEventListener('focusout', function (e) { if (e.target === owner) { setTimeout(function () { if (document.activeElement !== owner) { close(); } }, 150); } });
    window.addEventListener('scroll', function () { if (open()) { place(); } }, true);
    window.addEventListener('resize', function () { if (open()) { place(); } });
})();
</script>
