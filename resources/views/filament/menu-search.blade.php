{{-- «Buscar en el menú» at the top of the sidebar (render hook SIDEBAR_NAV_START, ClartoServiceProvider). Filters the
     panel's own menu entries, those inside groups too (App\Filament\PanelScreens: only what this person can open), without
     accents or capitals and with simple synonyms; Enter opens the highlighted one. --}}
@php($screens = \App\Filament\PanelScreens::forCurrentUser())
<div
    class="cl-navsearch"
    x-data="{
        screens: @js($screens),
        q: '',
        active: 0,
        // Same rule as App\Processes\Assistant\Text::terms(): accent-free prefixes, «firmas» → «firma».
        words() {
            return this.q.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().split(/[^\p{L}\p{N}]+/u).filter(w => w !== '')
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
    x-bind:class="q.trim() !== '' && 'cl-navsearch--on'"
>
    <style>
        .cl-navsearch { padding: 0 0 .5rem; }
        .fi-sidebar-nav:has(.cl-navsearch--on) .fi-sidebar-nav-groups { display: none; }
        .cl-navsearch__btn { display: flex; align-items: center; justify-content: center; width: 2.5rem; height: 2.5rem; margin: 0 auto; border-radius: .5rem; color: var(--gray-500); }
        .cl-navsearch__btn:hover { background: var(--gray-100); color: var(--gray-700); }
        .dark .cl-navsearch__btn:hover { background: rgb(255 255 255 / .05); color: var(--gray-200); }
        .cl-navsearch__btn svg, .cl-navsearch__field svg { width: 1.25rem; height: 1.25rem; }
        .cl-navsearch__field { position: relative; display: flex; align-items: center; }
        .cl-navsearch__field svg { position: absolute; left: .65rem; color: var(--gray-400); pointer-events: none; }
        .cl-navsearch__field input { width: 100%; padding: .55rem 2.25rem .55rem 2.25rem; border-radius: .5rem; border: 1px solid var(--gray-300);
            background: #fff; color: var(--gray-950); font-size: 1rem; line-height: 1.25rem; }
        .cl-navsearch__field input:focus { outline: 2px solid var(--primary-500); outline-offset: -1px; border-color: transparent; }
        .dark .cl-navsearch__field input { background: rgb(255 255 255 / .05); border-color: var(--gray-700); color: #fff; }
        .cl-navsearch__field input::-webkit-search-cancel-button { display: none; }
        .cl-navsearch__clear { position: absolute; right: .35rem; padding: .3rem .45rem; border-radius: .4rem; color: var(--gray-500); font-size: .9rem; }
        .cl-navsearch__list { margin-top: .5rem; display: flex; flex-direction: column; gap: .125rem; }
        .cl-navsearch__list a { display: block; padding: .5rem .75rem; border-radius: .5rem; text-decoration: none; color: var(--gray-700); font-size: .875rem; font-weight: 500; }
        .dark .cl-navsearch__list a { color: var(--gray-200); }
        .cl-navsearch__list a small { display: block; font-weight: 400; color: var(--gray-500); font-size: .75rem; }
        .cl-navsearch__list a[aria-selected=true], .cl-navsearch__list a:hover { background: var(--gray-100); color: var(--primary-600); }
        .dark .cl-navsearch__list a[aria-selected=true], .dark .cl-navsearch__list a:hover { background: rgb(255 255 255 / .05); color: var(--primary-400); }
        .cl-navsearch__none { margin-top: .5rem; padding: 0 .75rem; font-size: .875rem; color: var(--gray-500); }
    </style>

    {{-- Menu folded on a computer: only the magnifier, which unfolds it and puts the cursor in the field. --}}
    <button type="button" class="cl-navsearch__btn" x-show="! $store.sidebar.isOpen" x-cloak x-on:click="expand()" aria-label="{{ __('Search the menu') }}" title="{{ __('Search the menu') }}">
        <x-filament::icon icon="heroicon-o-magnifying-glass" />
    </button>

    <div x-show="$store.sidebar.isOpen">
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
