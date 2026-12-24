@use('App\Casafari\Spending')
@use('App\Casafari\Tools')
<x-filament-panels::page>
    <style>
        .cf-tools { display: grid; gap: 1.5rem; font-size: .875rem; }
        .cf-tools input[type=search] { width: 100%; max-width: 28rem; border: 1px solid rgba(128,128,128,.45); border-radius: .5rem; padding: .55rem .75rem; background: transparent; }
        .cf-family h2 { display: flex; align-items: center; gap: .5rem; font-size: 1rem; font-weight: 600; margin-bottom: .6rem; }
        .cf-family ul { display: grid; gap: .6rem; grid-template-columns: repeat(auto-fill, minmax(min(100%, 19rem), 1fr)); }
        .cf-tool { display: flex; flex-direction: column; gap: .3rem; height: 100%; width: 100%; text-align: start; border: 1px solid rgba(128,128,128,.3); border-radius: .75rem; padding: .85rem 1rem; }
        button.cf-tool:hover, button.cf-tool:focus-visible { border-color: #108474; box-shadow: inset 0 0 0 1px #108474; }
        .cf-tool strong { font-weight: 600; } .cf-tool span { opacity: .8; line-height: 1.4; } .cf-tool small { margin-top: auto; padding-top: .35rem; font-weight: 600; color: #0f766e; }
        .dark .cf-tool small { color: #5eead4; }
    </style>
    @php($may = self::mayRun())
    <div class="cf-tools" x-data="{ q: '', plain(t) { return t.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '') } }">
        <p>{{ __('casafari_api.ayuda') }}{{ $may ? '' : ' '.__('casafari_api.solo_administradores') }}</p>
        <input type="search" x-model="q" placeholder="{{ __('casafari_api.buscar') }}" aria-label="{{ __('casafari_api.buscar') }}">
        @foreach (Tools::FAMILIES as $family => [$icon, $tools])
            <section class="cf-family" x-show="! q || [...$el.querySelectorAll('li')].some(li => plain(li.textContent).includes(plain(q)))">
                <h2><x-filament::icon :icon="$icon" style="width:1.2rem;height:1.2rem" /> {{ __('casafari_api.familias.'.$family) }}</h2>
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
        <p style="opacity:.75">{{ __('casafari_api.no_disponibles') }}</p>
    </div>
</x-filament-panels::page>
