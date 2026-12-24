{{-- The top of the side menu (render hook SIDEBAR_NAV_START, ClartoServiceProvider): «Buscar en el menú» and this person's
     favourites. The search filters the panel's own entries (App\Filament\PanelScreens: only what this person can open),
     without accents or capitals and with simple synonyms; Enter opens the highlighted one.
     It also runs the menu: one group open at a time, the group of the current screen open on arrival, the arrow keys, and
     what each person chose (App\Filament\MenuPreferences) on any device. Sizes and zones: filament/sidebar.blade.php. --}}
@php
    $all = collect(\App\Filament\PanelScreens::forCurrentUser());
    $screens = $all->map(fn (array $s): array => \Illuminate\Support\Arr::only($s, ['label', 'group', 'url', 'terms', 'group_terms']))->all();
    $mine = \App\Filament\MenuPreferences::of(auth()->user());
    $here = $all->last(fn (array $s): bool => $s['active']);
    // Those saved plus this one, the only one that can be added from here.
    $favourites = $all->filter(fn (array $s): bool => $s['key'] === ($here['key'] ?? null) || in_array($s['key'], $mine['favoritos'], true));
    $groups = $all->pluck('group')->filter()->unique()->values()->all();
    $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp
<div
    class="cl-nav"
    x-data="{
        screens: @js($screens),
        groups: @js($groups),
        favourites: @js(array_values($mine['favoritos'])),
        here: @js($here['key'] ?? null),
        q: '',
        active: 0,
        init() {
            const groups = this.groups, bar = this.$store.sidebar, nav = this.$root.closest('nav');
            bar.toggleCollapsedGroup = function (group) {
                const closed = this.collapsedGroups.includes(group), others = this.collapsedGroups.filter(g => g !== group);
                if (! closed) {
                    this.collapsedGroups = [...others, group];
                } else {
                    this.collapsedGroups = groups.includes(group) ? [...others.filter(g => ! groups.includes(g)), ...groups.filter(g => g !== group)] : others;
                }
            };
            this.$watch('$store.sidebar.isOpenDesktop', open => bar.isMobile || this.save({ plegado: ! open }));
            nav.addEventListener('keydown', e => {
                const step = { ArrowDown: 1, ArrowUp: -1 }[e.key];
                if (! step || e.target.closest('.cl-navsearch__field, .fi-dropdown-panel')) return;
                const stops = [...nav.querySelectorAll('a[href], button')].filter(el => el.offsetParent !== null && ! el.closest('.fi-dropdown-panel'));
                e.preventDefault();
                stops[stops.indexOf(e.target) + step]?.focus();
            });
        },
        save(what) {
            fetch(@js(route('clarto.menu', absolute: false)), {
                method: 'POST', keepalive: true, credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '' },
                body: JSON.stringify(what),
            }).catch(() => {});
        },
        toggle(screen) {
            const others = this.favourites.filter(f => f !== screen);
            this.favourites = others.length < this.favourites.length ? others : [...others, screen].slice(-@js(\App\Filament\MenuPreferences::MAX_FAVOURITES));
            this.save({ favoritos: this.favourites });
        },
        // Same rule as App\Processes\Assistant\Text::terms(): accent-free prefixes, «firmas» → «firma».
        words() {
            return this.q.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().split(/[^\p{L}\p{N}]+/u).filter(w => w !== '')
                .map(w => w.length > 5 ? w.slice(0, Math.max(5, w.length - 2)) : w);
        },
        get results() {
            const words = this.words();
            if (words.length === 0) return [];
            const has = (text, w) => (' ' + text).includes(' ' + w);
            return this.screens
                .filter(s => words.every(w => has(s.terms, w) || has(s.group_terms, w)))
                .sort((a, b) => (words.every(w => has(b.terms, w)) ? 1 : 0) - (words.every(w => has(a.terms, w)) ? 1 : 0));
        },
        go() {
            const screen = this.results[this.active];
            if (screen) window.location.href = screen.url;
        },
        move(step) {
            this.active = Math.max(0, Math.min(this.results.length - 1, this.active + step));
            this.$nextTick(() => this.$refs.list?.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }));
        },
        expand() {
            $store.sidebar.open();
            this.$nextTick(() => this.$refs.input.focus());
        },
    }"
>
    {{-- Before Alpine reads the browser's memory, so nothing jumps: the group of this screen open, the others closed. --}}
    <script @if (filled($nonce)) nonce="{{ $nonce }}" @endif>
        if (! window.Alpine?.store('sidebar')) {
            const groups = @js($groups), key = 'filament:sidebar:collapsed_groups', saved = JSON.parse(localStorage.getItem(key)) ?? [];
            const open = groups.filter(g => ! saved.includes(g)), stay = @js($here['group'] ?? null) ?? (open.length === 1 ? open[0] : null);
            localStorage.setItem(key, JSON.stringify([...saved.filter(g => ! groups.includes(g)), ...groups.filter(g => g !== stay)]));
            const folded = @js($mine['plegado']);
            if (folded !== null && matchMedia('(min-width: 64rem)').matches) {
                ['filament:sidebar:open', 'filament:sidebar:desktop_open'].forEach(k => localStorage.setItem(k, JSON.stringify(! folded)));
            }
        }
    </script>
    <style>
        .cl-navsearch { position: sticky; top: 0; z-index: 2; padding: .5rem 0 .25rem; background: var(--cl-bar); }
        .cl-nav { display: contents; }
        .fi-sidebar-nav:has(.cl-navsearch--on) :is(.fi-sidebar-nav-groups, .cl-favs) { display: none; }
        .cl-navsearch__btn { display: flex; align-items: center; justify-content: center; width: 2.5rem; height: 2.25rem; margin: 0 auto; border-radius: .5rem; color: var(--gray-500); }
        .cl-navsearch__btn:hover { background: var(--gray-100); color: var(--gray-700); }
        .dark .cl-navsearch__btn:hover { background: rgb(255 255 255 / .05); color: var(--gray-200); }
        .cl-navsearch__btn svg, .cl-navsearch__field svg { width: 1.125rem; height: 1.125rem; }
        .cl-navsearch__row { display: flex; align-items: center; gap: .25rem; }
        .cl-navsearch__field { position: relative; display: flex; align-items: center; flex: 1; min-width: 0; }
        .cl-navsearch__field svg { position: absolute; left: .6rem; color: var(--gray-400); pointer-events: none; }
        .cl-navsearch__field input { width: 100%; height: 2.25rem; padding: 0 2rem 0 2.1rem; border-radius: .5rem; border: 1px solid var(--gray-300);
            background: #fff; color: var(--gray-950); font-size: 1rem; line-height: 1.25rem; }
        @media (min-width: 64rem) { .cl-navsearch__field input { font-size: .8125rem; } }
        .cl-navsearch__field input:focus { outline: 2px solid var(--primary-500); outline-offset: -1px; border-color: transparent; }
        .dark .cl-navsearch__field input { background: rgb(255 255 255 / .05); border-color: var(--gray-700); color: #fff; }
        .cl-navsearch__field input::-webkit-search-cancel-button { display: none; }
        .cl-navsearch__clear { position: absolute; right: .3rem; padding: .3rem .45rem; border-radius: .4rem; color: var(--gray-500); font-size: .9rem; }
        .cl-navsearch__list { margin-top: .5rem; display: flex; flex-direction: column; gap: .125rem; }
        .cl-navsearch__list a { display: block; padding: .375rem .5rem; border-radius: .5rem; text-decoration: none; color: var(--gray-700); font-size: .8125rem; font-weight: 500; }
        .dark .cl-navsearch__list a { color: var(--gray-200); }
        .cl-navsearch__list a small { display: block; font-weight: 400; color: var(--gray-500); font-size: .75rem; }
        .cl-navsearch__list a[aria-selected=true], .cl-navsearch__list a:hover { background: var(--gray-100); color: var(--primary-600); }
        .dark .cl-navsearch__list a[aria-selected=true], .dark .cl-navsearch__list a:hover { background: rgb(255 255 255 / .05); color: var(--primary-400); }
        .cl-navsearch__none { margin-top: .5rem; padding: 0 .5rem; font-size: .8125rem; color: var(--gray-500); }

        .cl-star { display: flex; align-items: center; justify-content: center; flex: none; width: 2.25rem; height: 2.25rem; border-radius: .5rem; color: var(--gray-500); }
        .cl-star:hover { background: var(--gray-100); color: var(--gray-700); }
        .dark .cl-star:hover { background: rgb(255 255 255 / .05); color: var(--gray-200); }
        .cl-star svg { width: 1.125rem; height: 1.125rem; }
        .cl-star[aria-pressed=true] { color: var(--primary-600); }
        .dark .cl-star[aria-pressed=true] { color: var(--primary-400); }
        .cl-star[aria-pressed=true] svg { fill: currentColor; }

        .cl-favs { margin-bottom: .25rem; }
        .cl-favs__title { padding: .125rem .5rem; font-size: .6875rem; line-height: 1rem; font-weight: 600; color: var(--gray-500); }
        .dark .cl-favs__title { color: var(--gray-400); }
        .cl-favs li { display: flex; align-items: center; border-radius: .5rem; }
        .cl-favs li:hover, .cl-favs li:focus-within { background: var(--gray-100); }
        .dark .cl-favs li:hover, .dark .cl-favs li:focus-within { background: rgb(255 255 255 / .05); }
        .cl-favs a { display: flex; align-items: center; gap: .5rem; flex: 1; min-width: 0; min-height: var(--cl-subrow); padding: 0 .5rem; border-radius: .5rem; font-size: var(--cl-text); font-weight: 500; color: var(--gray-700); }
        .dark .cl-favs a { color: var(--gray-200); }
        .cl-favs a svg { flex: none; width: var(--cl-icon); height: var(--cl-icon); color: var(--gray-500); }
        .cl-favs a span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cl-favs button { flex: none; width: 1.75rem; height: 1.75rem; border-radius: .4rem; color: var(--gray-500); font-size: .8rem; }
        @media (hover: hover) { .cl-favs li:not(:hover):not(:focus-within) button { opacity: 0; } }
        .fi-sidebar:not(.fi-sidebar-open) .cl-favs { padding-bottom: .25rem; border-bottom: 1px solid var(--gray-300); }
        .dark .fi-sidebar:not(.fi-sidebar-open) .cl-favs { border-color: rgb(255 255 255 / .15); }
        .fi-sidebar:not(.fi-sidebar-open) .cl-favs li { justify-content: center; }
        .fi-sidebar:not(.fi-sidebar-open) .cl-favs a { flex: none; width: 2.5rem; min-height: var(--cl-row); justify-content: center; padding: 0; }
    </style>

    <div class="cl-navsearch" x-bind:class="q.trim() !== '' && 'cl-navsearch--on'">
        {{-- Menu folded on a computer: only the magnifier, which unfolds it and puts the cursor in the field. --}}
        <button type="button" class="cl-navsearch__btn" x-show="! $store.sidebar.isOpen" x-cloak x-on:click="expand()" aria-label="{{ __('Search the menu') }}" title="{{ __('Search the menu') }}">
            <x-filament::icon icon="heroicon-o-magnifying-glass" />
        </button>

        <div x-show="$store.sidebar.isOpen">
            <div class="cl-navsearch__row">
                <div class="cl-navsearch__field">
                    <x-filament::icon icon="heroicon-o-magnifying-glass" />
                    <input
                        x-ref="input"
                        x-model="q"
                        x-on:input="active = 0"
                        x-on:keydown.enter.prevent="go()"
                        x-on:keydown.down.prevent="move(1)"
                        x-on:keydown.up.prevent="move(-1)"
                        x-on:keydown.escape.stop="q = ''"
                        type="search"
                        enterkeyhint="go"
                        autocomplete="off"
                        placeholder="{{ __('Search the menu') }}"
                        aria-label="{{ __('Search the menu') }}"
                        role="combobox"
                        aria-controls="cl-navsearch-list"
                        x-bind:aria-expanded="results.length > 0"
                    />
                    <button type="button" class="cl-navsearch__clear" x-show="q !== ''" x-cloak x-on:click="q = ''; $refs.input.focus()" aria-label="{{ __('Clear') }}">✕</button>
                </div>
                @if ($here !== null)
                    <button type="button" class="cl-star" x-on:click="toggle(here)" x-bind:aria-pressed="favourites.includes(here)"
                        x-bind:title="favourites.includes(here) ? @js(__('navegacion.favorito_quitar')) : @js(__('navegacion.favorito_poner'))"
                        aria-label="{{ __('navegacion.favorito_poner') }}">
                        <x-filament::icon icon="heroicon-o-star" />
                    </button>
                @endif
            </div>

            <div id="cl-navsearch-list" class="cl-navsearch__list" role="listbox" x-ref="list" x-show="results.length" x-cloak>
                <template x-for="(screen, index) in results" :key="screen.url">
                    <a :href="screen.url" role="option" :aria-selected="index === active" x-on:mouseenter="active = index">
                        <span x-text="screen.label"></span>
                        <small x-show="screen.group" x-text="screen.group"></small>
                    </a>
                </template>
            </div>
            <p class="cl-navsearch__none" x-show="q.trim() !== '' && results.length === 0" x-cloak>{{ __('Nothing in the menu matches.') }}</p>
        </div>
    </div>

    <div class="cl-favs" x-show="favourites.length" x-cloak>
        <p class="cl-favs__title" id="cl-favs-title" x-show="$store.sidebar.isOpen">{{ __('navegacion.favoritos') }}</p>
        <ul aria-labelledby="cl-favs-title">
            @foreach ($favourites as $screen)
                <li x-show="favourites.includes(@js($screen['key']))">
                    <a href="{{ $screen['url'] }}" title="{{ $screen['label'] }}" @if ($screen['active']) aria-current="page" @endif>
                        <x-filament::icon :icon="$screen['icon'] ?? 'heroicon-o-star'" />
                        <span x-show="$store.sidebar.isOpen">{{ $screen['label'] }}</span>
                    </a>
                    <button type="button" x-show="$store.sidebar.isOpen" x-on:click="toggle(@js($screen['key']))" aria-label="{{ __('navegacion.favorito_quitar_de', ['pantalla' => $screen['label']]) }}">✕</button>
                </li>
            @endforeach
        </ul>
    </div>
</div>
