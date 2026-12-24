@use('App\Casafari\Spending')
@use('App\Casafari\Tools')
<x-filament-panels::page>
    <style>
        .cf-tools { display: grid; gap: .75rem; font-size: .875rem; }
        .cf-top { display: flex; flex-wrap: wrap; gap: .75rem 1.5rem; align-items: center; }
        .cf-top p { flex: 1 1 24rem; }
        .cf-top input { flex: 0 1 20rem; min-width: min(100%, 16rem); border: 1px solid rgba(128,128,128,.45); border-radius: .5rem; padding: .55rem .75rem; background: transparent; }
        .cf-tools .fi-tabs { flex-wrap: wrap; margin-inline: 0; }
        .cf-family h2 { font-weight: 600; margin-bottom: .5rem; }
        .cf-family ul { display: grid; gap: .6rem; grid-template-columns: repeat(auto-fill, minmax(min(100%, 12.25rem), 1fr)); }
        .cf-tool { display: flex; flex-direction: column; gap: .25rem; height: 100%; width: 100%; text-align: start; border: 1px solid rgba(128,128,128,.3); border-radius: .75rem; padding: .6rem .8rem; }
        button.cf-tool:hover, button.cf-tool:focus-visible { border-color: #108474; box-shadow: inset 0 0 0 1px #108474; }
        .cf-tool strong { font-weight: 600; } .cf-tool span { opacity: .8; line-height: 1.35; font-size: .8125rem; } .cf-tool small { margin-top: auto; padding-top: .25rem; font-weight: 600; color: #0f766e; }
        .dark .cf-tool small { color: #5eead4; }
        .cf-tools details { opacity: .75; font-size: .8125rem; } .cf-tools summary { cursor: pointer; }
    </style>
    @php($may = self::mayRun())
    {{-- One tab for each family, so that nothing has to be scrolled; writing in the search looks in all of them. --}}
    <div class="cf-tools" x-data="{ q: '', tab: $persist('{{ array_key_first(Tools::FAMILIES) }}').as('casafari-consultas').using(sessionStorage), plain(t) { return t.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '') } }">
        <div class="cf-top">
            <p>{{ __('casafari_api.ayuda') }}{{ $may ? '' : ' '.__('casafari_api.solo_administradores') }}</p>
            <input type="search" x-model="q" placeholder="{{ __('casafari_api.buscar') }}" aria-label="{{ __('casafari_api.buscar') }}">
        </div>
        <x-filament::tabs :label="__('casafari_api.titulo')">
            @foreach (array_keys(Tools::FAMILIES) as $family)
                <x-filament::tabs.item alpine-active="! q && tab === '{{ $family }}'" x-on:click="tab = '{{ $family }}'; q = ''" x-bind:aria-current="! q && tab === '{{ $family }}'">
                    {{ __('casafari_api.familias.'.$family) }}
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>
        @foreach (Tools::FAMILIES as $family => $tools)
            <section class="cf-family" x-cloak x-show="q ? [...$el.querySelectorAll('li')].some(li => plain(li.textContent).includes(plain(q))) : tab === '{{ $family }}'">
                <h2 x-show="q">{{ __('casafari_api.familias.'.$family) }}</h2>
                <ul>
                    @foreach ($tools as $tool)
                        @php($tokens = Tools::get($tool)['tokens'])
                        <li x-show="! q || plain($el.textContent).includes(plain(q))">
                            <{{ $may ? 'button type=button' : 'div' }} class="cf-tool" @if ($may) wire:click="mountAction('consulta', { h: '{{ $tool }}' })" @endif>
                                <strong>{{ Tools::name($tool) }}</strong>
                                <span>{{ __('casafari_api.herramientas.'.$tool.'.1') }}</span>
                                <small>{{ $tokens > 0 ? Spending::price($tokens, $tokens) : __('casafari_api.gratis') }}</small>
                            </{{ $may ? 'button' : 'div' }}>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
        <details><summary>{{ __('casafari_api.no_disponibles_titulo') }}</summary>{{ __('casafari_api.no_disponibles') }}</details>
    </div>
</x-filament-panels::page>
