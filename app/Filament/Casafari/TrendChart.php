<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use Filament\Widgets\ChartWidget;
use Livewire\Attributes\Locked;

/** One measure along a period and, dashed, the period before. Whoever puts it gives it the figures (casafari::grafica). */
final class TrendChart extends ChartWidget
{
    /** Both are told apart, and from the background, in light and in dark mode. */
    private const NOW = '#0f8a77';

    private const BEFORE = '#8b929c';

    protected static bool $isDiscovered = false;

    protected ?string $pollingInterval = null;

    #[Locked]
    public string $titulo = '';

    /** @var list<string> */
    #[Locked]
    public array $etiquetas = [];

    /** @var list<int|float> */
    #[Locked]
    public array $valores = [];

    /** @var list<int|float> */
    #[Locked]
    public array $antes = [];

    #[Locked]
    public string $alto = '230px';

    public function getHeading(): string
    {
        return $this->titulo;
    }

    protected function getMaxHeight(): string
    {
        return $this->alto;
    }

    protected function getType(): string
    {
        return 'bar';
    }

    public function getEmptyStateHeading(): string
    {
        return __('casafari.periodo.vacio');
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        if (array_sum($this->valores) + array_sum($this->antes) == 0) {
            return [];
        }

        return ['labels' => $this->etiquetas, 'datasets' => [
            ['label' => __('casafari.periodo.actual'), 'data' => $this->valores, 'backgroundColor' => self::NOW, 'borderColor' => self::NOW, 'borderWidth' => 0, 'borderRadius' => 4, 'maxBarThickness' => 24, 'order' => 2],
            ...($this->antes === [] ? [] : [['type' => 'line', 'label' => __('casafari.periodo.anterior'), 'data' => $this->antes, 'borderColor' => self::BEFORE, 'backgroundColor' => 'transparent', 'fill' => false, 'borderWidth' => 2, 'borderDash' => [5, 4], 'pointRadius' => 0, 'pointHitRadius' => 12, 'tension' => 0, 'order' => 1]]),
        ]];
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        $whole = array_filter([...$this->valores, ...$this->antes], is_float(...)) === [];

        return [
            'locale' => str_replace('_', '-', app()->getLocale()), 'interaction' => ['mode' => 'index', 'intersect' => false],
            'plugins' => ['legend' => ['display' => $this->antes !== [], 'position' => 'bottom']],
            'scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['maxTicksLimit' => 6, ...($whole ? ['precision' => 0] : [])]], 'x' => ['grid' => ['display' => false], 'ticks' => ['maxRotation' => 0, 'autoSkipPadding' => 12]]],
        ];
    }
}
