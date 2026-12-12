{{-- Google Places (API New), only with GOOGLE_PLACES_KEY (config services.google_places.key; referrer-restricted to the
     panel's host): suggestions under the address fields marked data-places='{"cp":…,"ine":…,"city":…,"country":…}'.
     The place chosen fills street and number, postcode and the municipality, which goes through the INE's list ($municipios,
     same answer as /alta/{codigo}/municipios) like a typed one. Panel (Livewire) and /alta (plain form) alike. Google gets
     the origin only (referrerPolicy strict-origin: /alta's «no-referrer» would hide what the key is restricted to). --}}
<script @isset($nonce) nonce="{{ $nonce }}" @endisset>
(function () {
    var key = @json($key), towns = @json($municipios), lang = (document.documentElement.lang || 'es').slice(0, 2), token = null, timer, picks = {};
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
    function list(input) {
        var id = 'places-' + (input.id || input.name).replace(/\W/g, '-'), d = document.getElementById(id);
        if (!d) { d = document.createElement('datalist'); d.id = id; document.body.appendChild(d); }
        input.setAttribute('list', id);
        input.setAttribute('autocomplete', 'off');
        return d;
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
            var set = setter(input), cp = part(place, 'postal_code'), town = part(place, 'locality') || part(place, 'administrative_area_level_3');
            input.value = [part(place, 'route'), part(place, 'street_number')].filter(Boolean).join(', ');
            input.dispatchEvent(new Event('input', { bubbles: true }));
            if (map.cp && cp) { set(map.cp, cp); }
            if (!town || !/^\d{5}$/.test(cp)) { return; }
            fetch(towns + (towns.indexOf('?') < 0 ? '?' : '&') + 'q=' + encodeURIComponent(town) + '&cp=' + cp, { headers: { Accept: 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (answer) {
                    var m = (answer.municipios || [])[0];
                    if (m && map.city) { set(map.city, m.nombre); }
                    if (m && map.ine) { set(map.ine, m.ine); }
                });
        }).catch(function () {});
    }
    document.addEventListener('input', function (e) {
        var input = e.target;
        if (!e.isTrusted || !input.matches || !input.matches('input[data-places]')) { return; }
        var map = JSON.parse(input.getAttribute('data-places')), country = map.country && field(input, map.country), dl;
        if (country && country.value && country.value !== 'ES') { return; }
        dl = list(input);
        clearTimeout(timer);
        if (picks[input.value]) { choose(input, map, picks[input.value]); return; }
        if (input.value.trim().length < 4) { return; }
        timer = setTimeout(function () {
            token = token || (window.crypto && crypto.randomUUID ? crypto.randomUUID() : String(Date.now()));
            google('places:autocomplete', { input: input.value, sessionToken: token, languageCode: lang, includedRegionCodes: ['es'] }).then(function (answer) {
                dl.textContent = '';
                (answer.suggestions || []).forEach(function (s) {
                    if (!s.placePrediction) { return; }
                    var o = document.createElement('option');
                    o.value = s.placePrediction.text.text;
                    picks[o.value] = s.placePrediction.placeId;
                    dl.appendChild(o);
                });
            }).catch(function () {});
        }, 300);
    });
})();
</script>
