<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Acquisition\NurturePlan;
use App\Casafari\DailyReport;
use App\Casafari\Models\Lead;
use App\Intelligence\IntelligenceAccess;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Resumen» (dashboard): the private sellers to call again today, or since a day that went by, for whoever handles them
 * (nobody: whoever gets the notices). Logging the call takes them away. Added by ClartoIntelligenceServiceProvider.
 */
final class CallBackTask extends TableWidget
{
    use LogsCalls;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return IntelligenceAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), IntelligenceAccess::RADAR) && self::query()->exists();
    }

    /** @return Builder<Lead> */
    public static function query(): Builder
    {
        $team = Filament::getTenant()?->getKey();

        return Lead::query()->where('team_id', $team)->whereIn('estado', Lead::OPEN)->whereDate('volver_en', '<=', NurturePlan::today()->toDateString())
            ->where(fn (Builder $q) => $q->where('asignado_id', auth()->id())
                ->when(DailyReport::recipients($team)->contains(auth()->id()), fn (Builder $q) => $q->orWhereNull('asignado_id')));
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('casafari.particulares.'.$key);

        return $table
            ->query(fn (): Builder => self::query())
            ->heading($t('volver_tarea'))->description($t('volver_tarea_ayuda'))
            ->defaultSort('volver_en')->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->columns([
                TextColumn::make('volver_en')->label($t('volver_en'))->date('d/m/Y'),
                TextColumn::make('titulo')->label($t('anuncio'))->wrap()->limit(90)->placeholder($t('ver'))->url(fn (Lead $record): string => (string) $record->url, true)
                    ->description(fn (Lead $record): string => DailyReport::facts($record)),
                TextColumn::make('telefono')->label($t('telefono'))->placeholder($t('sin_telefono'))
                    ->url(fn (Lead $record): ?string => ($n = preg_replace('/[^\d+]/', '', (string) $record->telefono)) ? 'tel:'.$n : null)
                    ->description(fn (Lead $record): ?string => $record->nombre),
                TextColumn::make('estado')->label($t('estado'))->badge()->color('warning')->formatStateUsing(fn (string $state): string => self::states()[$state] ?? $state),
                TextColumn::make('nota')->label($t('nota'))->wrap()->limit(120)->placeholder('—'),
            ])
            ->recordActions([self::logCall()]);
    }
}
