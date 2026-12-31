<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\DailyReport;
use App\Casafari\Models\Daily;
use App\Intelligence\IntelligenceAccess;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Resumen» (dashboard): the private sellers each morning brought, as a task shared by whoever is told. It goes away
 * for all of them when one marks it as done or nobody is left to call. Added by ClartoIntelligenceServiceProvider.
 */
final class PrivateSellersTask extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return IntelligenceAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), IntelligenceAccess::RADAR) && self::query()->exists();
    }

    /** @return Builder<Daily> */
    public static function query(): Builder
    {
        return Daily::query()->pending(Filament::getTenant()?->getKey())
            ->when(! DailyReport::recipients(Filament::getTenant()?->getKey())->contains(auth()->id()), fn (Builder $q) => $q->whereRaw('1 = 0'));
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('casafari.diario.'.$key);

        return $table->stackedOnMobile()
            ->query(fn (): Builder => self::query()->withCount(['leads as por_llamar' => fn (Builder $q) => $q->where('estado', 'nuevo')->inCoverage(Filament::getTenant()?->getKey())]))
            ->heading($t('tarea'))->description($t('tarea_ayuda'))
            ->defaultSort('id', 'desc')->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->columns([
                TextColumn::make('created_at')->label(__('casafari.consumo.fecha'))->date('d/m/Y', 'Europe/Madrid'),
                TextColumn::make('zonas')->label(__('casafari.zonas.lugar'))->state(fn (Daily $record): string => implode(', ', array_column($record->zonas, 0)))->wrap(),
                TextColumn::make('nuevos')->label($t('anuncios'))->numeric(),
                TextColumn::make('por_llamar')->label($t('por_llamar'))->numeric()->badge()->color('warning'),
            ])
            ->recordActions([
                Action::make('pdf')->label($t('abrir_pdf'))->icon('heroicon-m-document-text')->url(fn (Daily $record): string => DailyReport::url($record), true),
                Action::make('lista')->label($t('abrir_lista'))->icon('heroicon-m-phone')->color('gray')->url(fn (): string => PrivateSellersPage::getUrl(['filters' => ['estado' => ['values' => ['nuevo']]]])),
                Action::make('hecha')->label($t('hecha'))->icon('heroicon-m-check')->color('success')->requiresConfirmation()->modalDescription($t('hecha_ayuda'))
                    ->action(fn (Daily $record) => $record->forceFill(['hecha_en' => now()])->save()),
            ]);
    }
}
