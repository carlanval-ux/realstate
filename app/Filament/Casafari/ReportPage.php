<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Models\Report;
use App\Intelligence\IntelligenceAccess;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

/** One report on a clean sheet: «Imprimir o guardar en PDF» prints only the sheet. */
final class ReportPage extends Page
{
    use InCasafariMenu;

    protected static ?string $slug = 'inteligencia/casafari/informes/{informe}';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'casafari::informe';

    #[Locked]
    public int $informe = 0;

    public static function canAccess(): bool
    {
        return self::may(IntelligenceAccess::COMPARABLES);
    }

    public function mount(int|string $informe): void
    {
        $this->informe = (int) $informe;
        $this->report();
    }

    public function report(): Report
    {
        return Report::query()->where('team_id', Filament::getTenant()?->getKey())->with('user')->findOrFail($this->informe);
    }

    public function getTitle(): string
    {
        return __('casafari.informes.informe');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('volver')->label(__('casafari.informes.volver'))->color('gray')->url(fn (): string => ReportsPage::getUrl()),
            Action::make('imprimir')->label(__('casafari.informes.imprimir'))->icon('heroicon-m-printer')->alpineClickHandler('window.print()'),
        ];
    }
}
