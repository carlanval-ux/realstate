@php($sections = $this->manual())
<x-filament-panels::page>
    <style>
        .cl-manual { display: grid; gap: 1.5rem 2rem; grid-template-columns: minmax(0, 1fr); }
        .cl-manual__side { display: flex; flex-direction: column; gap: 1rem; }
        @media (min-width: 1024px) {
            .cl-manual { grid-template-columns: 15rem minmax(0, 1fr); }
            /* mobile: normal flow, else it sits over the text */
            .cl-manual__side { position: sticky; top: 5rem; align-self: start; max-height: calc(100vh - 6rem); overflow-y: auto; }
            .cl-manual__toc > summary { display: none; }
        }
        .cl-manual__toc > summary { cursor: pointer; font-weight: 600; font-size: .9rem; }
        .cl-manual__toc nav { display: flex; flex-direction: column; gap: .35rem; font-size: .875rem; margin-top: .5rem; }
        .cl-manual__toc a { color: var(--gray-500); text-decoration: none; }
        .cl-manual__toc a:hover { color: var(--primary-600); }
        .cl-manual__hits { font-size: .8rem; color: var(--gray-500); }
        .cl-manual__body { max-width: 52rem; line-height: 1.65; font-size: .95rem; }
        .cl-manual__body h2 { font-size: 1.25rem; font-weight: 600; margin: 2.25rem 0 .75rem; scroll-margin-top: 5rem; }
        .cl-manual__body h3 { font-size: 1.05rem; font-weight: 600; margin: 1.5rem 0 .5rem; scroll-margin-top: 5rem; }
        .cl-manual__body section:first-child h2 { margin-top: 0; }
        .cl-manual__body p, .cl-manual__body ul, .cl-manual__body ol, .cl-manual__body table { margin: .6rem 0; }
        .cl-manual__body ul { list-style: disc; padding-left: 1.4rem; }
        .cl-manual__body ol { list-style: decimal; padding-left: 1.4rem; }
        .cl-manual__body li { margin: .25rem 0; }
        .cl-manual__body table { width: 100%; border-collapse: collapse; font-size: .9rem; display: block; overflow-x: auto; }
        .cl-manual__body th, .cl-manual__body td { border: 1px solid var(--gray-200); padding: .45rem .6rem; text-align: left; }
        .dark .cl-manual__body th, .dark .cl-manual__body td { border-color: var(--gray-700); }
        .cl-manual__body code { font-size: .85em; }
        .cl-manual__body a { color: var(--primary-600); text-decoration: underline; }
        .cl-manual__go { margin-top: -.25rem !important; font-size: .85rem; }
        .cl-manual__go a { text-decoration: none; font-weight: 600; }
        .cl-manual__toc a.is-current { color: var(--primary-600); font-weight: 600; }
        .cl-manual__node { display: flex; flex-direction: column; gap: .3rem; }
        .cl-manual__caret { display: inline-block; width: .9rem; transition: transform .15s; }
        .cl-manual__caret.is-open { transform: rotate(90deg); }
        .cl-manual__children { display: flex; flex-direction: column; gap: .3rem; padding-left: 1.1rem; border-left: 1px solid var(--gray-200); margin-left: .3rem; }
        .dark .cl-manual__children { border-color: var(--gray-700); }
        .cl-manual__pager { display: flex; justify-content: space-between; gap: 1rem; margin-top: 2.5rem; padding-top: 1rem; border-top: 1px solid var(--gray-200); }
        .cl-manual__pager button { color: var(--primary-600); font-weight: 600; font-size: .9rem; }
        ::highlight(cl-manual) { background-color: #fde68a; color: #111827; }
    </style>

    {{--
        One section per page, chosen with the index tree («##» with its «###» underneath) or a link «#anchor» (chat, global
        search): the section holding that anchor opens and scrolls there. While searching (accent-insensitive, every word
        must appear) every matching section shows, with the words highlighted, as before.
    --}}
    <div
        class="cl-manual"
        x-data="{
            q: new URLSearchParams(location.search).get('buscar') ?? '',
            hits: null,
            current: '',
            order: @js(collect($sections)->filter(fn ($s) => $s['title'] !== '')->map(fn ($s) => 'apartado-'.$s['id'])->values()),
            searching: false,
            fold: (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase(),
            go(hash) {
                const target = hash ? document.getElementById(decodeURIComponent(hash)) : null;
                const section = target?.closest('[data-manual-section]');
                this.current = section && section.id !== 'inicio' ? section.id : this.order[0];
                this.filter();
                this.$nextTick(() => (section && target !== section ? target : this.$root).scrollIntoView());
            },
            step(delta) {
                const next = this.order[this.order.indexOf(this.current) + delta];
                if (next) location.hash = next.replace(/^apartado-/, '');
            },
            filter() {
                const terms = this.fold(this.q).split(/[^\p{L}\p{N}]+/u).filter((t) => t.length > 1);
                this.searching = terms.length > 0;
                let hits = 0;
                this.$root.querySelectorAll('[data-manual-section]').forEach((section) => {
                    section.dataset.text ??= this.fold(section.textContent);
                    const show = terms.every((t) => section.dataset.text.includes(t));
                    // Not searching: the current section, and the introduction above the first one.
                    section.hidden = this.searching ? ! show : section.id !== this.current && ! (section.id === 'inicio' && this.current === this.order[0]);
                    hits += show && section.id !== 'inicio' ? 1 : 0;
                    const link = this.$root.querySelector(`[data-toc='${section.id}']`);
                    if (link) link.hidden = this.searching && ! show;
                });
                this.hits = terms.length ? hits : null;
                this.highlight(terms);
            },
            highlight(terms) {
                if (! window.CSS?.highlights) return;
                CSS.highlights.delete('cl-manual');
                if (! terms.length) return;
                const ranges = [];
                this.$root.querySelectorAll('[data-manual-section]:not([hidden])').forEach((section) => {
                    const walker = document.createTreeWalker(section, NodeFilter.SHOW_TEXT);
                    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                        const text = this.fold(node.data);
                        if (text.length !== node.data.length) continue;
                        terms.forEach((t) => {
                            for (let i = text.indexOf(t); i > -1; i = text.indexOf(t, i + t.length)) {
                                const range = new Range();
                                range.setStart(node, i);
                                range.setEnd(node, i + t.length);
                                ranges.push(range);
                            }
                        });
                    }
                });
                CSS.highlights.set('cl-manual', new Highlight(...ranges));
            },
        }"
        x-init="
            go(location.hash.slice(1));
            $watch('q', () => filter());
        "
        x-on:hashchange.window="go(location.hash.slice(1))"
    >
        <div class="cl-manual__side">
            <div>
                <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input type="search" x-model.debounce.250ms="q" :placeholder="__('Search the manual')" :aria-label="__('Search the manual')" />
                </x-filament::input.wrapper>
                <p class="cl-manual__hits" x-show="hits !== null" x-cloak x-text="hits === 0 ? @js(__('No section mentions these words.')) : @js(__('Sections found:')) + ' ' + hits"></p>
            </div>

            <details class="cl-manual__toc" x-init="$el.open = window.matchMedia('(min-width: 1024px)').matches">
                <summary>{{ __('Contents') }}</summary>
                <nav aria-label="{{ __('Contents') }}">
                    @foreach ($sections as $section)
                        @if ($section['title'] !== '')
                            <div data-toc="apartado-{{ $section['id'] }}" class="cl-manual__node">
                                <a href="#{{ $section['id'] }}" :class="current === 'apartado-{{ $section['id'] }}' && ! searching && 'is-current'"
                                   :aria-current="current === 'apartado-{{ $section['id'] }}' && ! searching ? 'page' : null">
                                    @if ($section['children'] !== [])<span class="cl-manual__caret" :class="current === 'apartado-{{ $section['id'] }}' && 'is-open'" aria-hidden="true">▸</span>@endif{{ $section['title'] }}
                                </a>
                                @if ($section['children'] !== [])
                                    <div class="cl-manual__children" x-show="current === 'apartado-{{ $section['id'] }}' && ! searching" x-cloak>
                                        @foreach ($section['children'] as $child)
                                            <a href="#{{ $child['id'] }}">{{ $child['title'] }}</a>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endif
                    @endforeach
                </nav>
            </details>
        </div>

        <article class="cl-manual__body">
            @foreach ($sections as $section)
                <section id="{{ $section['title'] === '' ? 'inicio' : 'apartado-'.$section['id'] }}" data-manual-section>{!! $section['html'] !!}</section>
            @endforeach
            <nav class="cl-manual__pager" x-show="! searching" x-cloak>
                <button type="button" x-show="order.indexOf(current) > 0" x-on:click="step(-1)">← {{ __('Previous section') }}</button>
                <button type="button" style="margin-left: auto" x-show="order.indexOf(current) < order.length - 1" x-on:click="step(1)">{{ __('Next section') }} →</button>
            </nav>
        </article>
    </div>
</x-filament-panels::page>
