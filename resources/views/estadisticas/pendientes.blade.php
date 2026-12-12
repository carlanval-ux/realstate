<x-filament-widgets::widget>
    <x-filament::section :heading="__('estadisticas.pendientes.titulo')" :description="__('estadisticas.pendientes.ayuda')" collapsible collapsed>
        <ul class="space-y-3 text-sm">
            @foreach ($pending as $key)
                <li>
                    <p class="font-medium text-gray-950 dark:text-white">{{ __('estadisticas.pendientes.kpi.'.$key.'.titulo') }}</p>
                    <p class="text-gray-600 dark:text-gray-400"><span class="font-medium">{{ __('estadisticas.pendientes.falta') }}</span> {{ __('estadisticas.pendientes.kpi.'.$key.'.falta') }}</p>
                    <p class="text-gray-600 dark:text-gray-400"><span class="font-medium">{{ __('estadisticas.pendientes.como') }}</span> {{ __('estadisticas.pendientes.kpi.'.$key.'.como') }}</p>
                </li>
            @endforeach
        </ul>
    </x-filament::section>
</x-filament-widgets::widget>
