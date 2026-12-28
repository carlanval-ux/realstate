{{-- One search for the board, the list and the appointments; and what is being filtered, in words, with the way back. --}}
@include('captacion::estilos')
<div class="cap cap-buscador" role="search">
    <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass" wire:target="buscar">
        <x-filament::input type="search" wire:model.live.debounce.500ms="buscar" maxlength="100" autocomplete="off" :placeholder="__('captacion.embudo.buscar')" :aria-label="__('captacion.embudo.buscar')" />
    </x-filament::input.wrapper>
    <div class="cap-period" aria-live="polite">
        @if ($total !== null)
            <strong>{{ $total === 0 ? __('captacion.embudo.nadie') : trans_choice('captacion.embudo.encontrados', $total, ['n' => $total]) }}</strong>
            @foreach ($filtros as $filtro)
                <span class="cap-tag">{{ $filtro }}</span>
            @endforeach
            <button type="button" class="cap-mini" wire:click="limpiar">{{ __('captacion.embudo.quitar') }}</button>
        @endif
    </div>
</div>
