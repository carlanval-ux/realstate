{{-- A contract to be read and changed where it is read (App\Filament\Documents\ContractEditor). Each paragraph is typed on by
     itself; what is not text (data, signatures) is a piece that cannot be typed over and keeps its field in data-raw. Only what
     has changed goes back, as the document writes it: «**bold**» and line breaks. --}}
@php($paper = $getPaper())
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @once
        <style>
            .cl-ed { border: 1px solid rgba(128,128,128,.35); border-radius: .75rem; overflow: hidden; }
            .cl-ed__barra { display: flex; flex-wrap: wrap; align-items: center; gap: .35rem; padding: .45rem .6rem; border-bottom: 1px solid rgba(128,128,128,.35); }
            .cl-ed__barra button { min-height: 2rem; padding: .2rem .6rem; border: 1px solid rgba(128,128,128,.45); border-radius: .45rem; font-size: .8125rem; line-height: 1.3; }
            .cl-ed__barra button:hover:not(:disabled) { background: rgba(128,128,128,.12); }
            .cl-ed__barra button:disabled { opacity: .45; }
            .cl-ed__barra button:focus-visible { outline: 2px solid var(--primary-600); outline-offset: 2px; }
            .cl-ed__cuenta { margin-inline-start: auto; font-size: .8125rem; }
            .cl-ed__hoja { max-height: 65vh; overflow: auto; overflow-wrap: anywhere; padding: 1.25rem clamp(.75rem, 4vw, 2.25rem); background: #fff; color: #1f2937; font-size: .9rem; line-height: 1.6; }
            .cl-ed__p { margin: 0 0 .55rem; padding: .1rem .35rem; border-inline-start: 3px solid transparent; border-radius: .25rem; white-space: pre-wrap; min-height: 1.6em; }
            .cl-ed__p[contenteditable='true']:hover { background: #f3f6f5; }
            .cl-ed__p[contenteditable='true']:focus { outline: 2px solid #108474; background: #fff; }
            .cl-ed__p[data-cambiado] { border-inline-start-color: #c2410c; background: #fff7ed; }
            .cl-ed__p[data-vacio]::before { content: attr(data-vacio); color: #6b7280; font-style: italic; }
            .cl-ed__p strong, .cl-ed__p b { font-weight: 700; }
            .cl-ed__titulo { margin-top: .9rem; color: #153739; font-size: 1.05rem; }
            .cl-ed__cabecera { color: #4b5563; font-size: .8rem; border-bottom: 1px dashed #d1d5db; }
            .cl-ed__punto { margin-inline-start: 1.1rem; }
            .cl-ed__punto::before { content: '• '; }
            .cl-ed__hoja table { width: 100%; border-collapse: collapse; margin: 0 0 .75rem; }
            .cl-ed__hoja td { border: 1px solid #d1d5db; padding: .3rem .4rem; vertical-align: top; }
            .cl-ed__hoja td .cl-ed__p { margin: 0; }
            .cl-ed__dato { background: #e3f1ef; border-radius: .2rem; padding: 0 .15rem; }
            .cl-ed__falta { background: #fef3c7; border-radius: .2rem; padding: 0 .3rem; }
            .cl-ed__si { background: #ede9fe; border-radius: .2rem; padding: 0 .3rem; font-size: .75rem; }
            .cl-ed__firma { border: 1px dashed #9ca3af; border-radius: .25rem; padding: 0 .4rem; color: #4b5563; font-size: .8rem; }
            .cl-ed__oculto { display: none; }
            .cl-ed__aviso { margin: 0 0 .5rem; padding: .5rem .85rem; border-radius: .5rem; border-inline-start: 4px solid var(--warning-600); background: rgba(128,128,128,.12); font-size: .875rem; }
        </style>
    @endonce
    @isset($paper['problema'])
        <p class="cl-ed__aviso">{{ $paper['problema'] }}</p>
    @else
        @if ($paper['anterior'] !== [])
            <details class="cl-ed__aviso">
                <summary>{{ __('plantillas.anterior') }}</summary>
                @foreach ($paper['anterior'] as $text)<p style="white-space: pre-wrap; margin: .5rem 0 0">{{ $text }}</p>@endforeach
            </details>
        @endif
        <div wire:key="{{ $getStatePath() }}.{{ $paper['clave'] }}" wire:ignore class="cl-ed"
            x-data="{
                estado: $wire.$entangle(@js($getStatePath())),
                n: 0, aqui: null, antes: new Map(),
                init() {
                    this.blocks().forEach(b => this.antes.set(b, b.dataset.html ?? b.innerHTML));
                    this.n = this.blocks('[data-cambiado]').length;
                },
                blocks(which = '') { return [...this.$refs.hoja.querySelectorAll(`[contenteditable='true']${which}`)] },
                isBold(node, block) {
                    for (let e = node.nodeType === 3 ? node.parentElement : node; e !== block; e = e.parentElement) {
                        const weight = e.style.fontWeight;
                        if (weight) return weight === 'bold' || Number(weight) >= 600;
                        if (['B', 'STRONG'].includes(e.nodeName)) return true;
                    }
                    return false;
                },
                read(block) {
                    let out = '', bold = false;
                    const put = (node, text) => {
                        const now = block.dataset.c === undefined && this.isBold(node, block);
                        if (now !== bold) { out += '**'; bold = now; }
                        out += text;
                    };
                    const walk = parent => parent.childNodes.forEach(node => {
                        if (node.nodeType === 3) {
                            if (node.data !== '') put(node, node.data);
                        } else if (node.dataset?.raw !== undefined) {
                            put(node, node.dataset.raw);
                            if ((node.dataset.raw.split('**').length - 1) % 2) bold = ! bold;
                        } else if (node.nodeName === 'BR') {
                            out += '\n';
                        } else {
                            if (['DIV', 'P'].includes(node.nodeName) && out !== '' && ! out.endsWith('\n')) out += '\n';
                            walk(node);
                        }
                    });
                    walk(block);
                    return out + (bold ? '**' : '');
                },
                changed(block) {
                    if (! block) return;
                    block.toggleAttribute('data-cambiado', this.read(block).trim() !== block.dataset.base.trim());
                    block.textContent.trim() === '' ? block.setAttribute('data-vacio', @js(__('plantillas.quitado'))) : block.removeAttribute('data-vacio');
                    this.save();
                },
                save() {
                    const all = { sha: @js($paper['sha']), parrafo: {}, cabecera: {} }, blocks = this.blocks('[data-cambiado]');
                    blocks.forEach(b => b.dataset.c === undefined ? all.parrafo[b.dataset.p] = this.read(b) : all.cabecera[b.dataset.c] = this.read(b));
                    this.n = blocks.length;
                    this.estado = this.n ? JSON.stringify(all) : null;
                },
                restore(blocks) {
                    blocks.forEach(b => { b.innerHTML = this.antes.get(b); b.removeAttribute('data-cambiado'); b.removeAttribute('data-vacio'); });
                    this.save();
                },
                paste(event) {
                    const header = event.target.closest('[data-c]');
                    (event.clipboardData.getData('text/plain').replaceAll('\r', '').trim()).split('\n').forEach((line, i) => {
                        if (i > 0) header ? document.execCommand('insertText', false, ' ') : document.execCommand('insertLineBreak');
                        if (line !== '') document.execCommand('insertText', false, line);
                    });
                },
            }">
            <div class="cl-ed__barra" role="toolbar" aria-label="{{ __('plantillas.herramientas') }}">
                <button type="button" x-on:mousedown.prevent x-on:click="document.execCommand('bold')" :disabled="! aqui"><strong>{{ __('plantillas.negrita') }}</strong></button>
                <button type="button" x-on:mousedown.prevent x-on:click="document.execCommand('undo')" :disabled="! aqui">{{ __('plantillas.deshacer') }}</button>
                <button type="button" x-on:mousedown.prevent x-on:click="document.execCommand('redo')" :disabled="! aqui">{{ __('plantillas.rehacer') }}</button>
                <button type="button" x-on:click="restore([aqui])" :disabled="! aqui">{{ __('plantillas.restaurar_parrafo') }}</button>
                <button type="button" x-on:click="confirm(@js(__('plantillas.restaurar_seguro'))) && restore(blocks('[data-cambiado]'))" :disabled="n === 0 && ! estado">{{ __('plantillas.restaurar') }}</button>
                <span class="cl-ed__cuenta" role="status" x-text="n === 0 ? @js(__('plantillas.sin_tocar')) : @js(__('plantillas.tocados')).replace(':n', n)"></span>
            </div>
            <div class="cl-ed__hoja" x-ref="hoja" lang="es" tabindex="0" role="region" aria-label="{{ $getLabel() }}"
                x-on:focusin="aqui = $event.target.closest('[data-base]') ?? aqui"
                x-on:input="changed($event.target.closest('[data-base]'))"
                x-on:keydown.enter.prevent="$event.target.closest('[data-c]') || document.execCommand('insertLineBreak')"
                x-on:beforeinput="/^format(?!Bold)/.test($event.inputType) && $event.preventDefault()"
                x-on:paste.prevent="paste($event)" x-on:drop.prevent>{!! $paper['html'] !!}</div>
        </div>
    @endisset
</x-dynamic-component>