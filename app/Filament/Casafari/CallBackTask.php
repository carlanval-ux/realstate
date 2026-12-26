<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Acquisition\NurturePlan;
use App\Casafari\DailyReport;
use App\Casafari\Models\Lead;
use App\Filament\Intelligence\StudyReport;
use App\Intelligence\IntelligenceAccess;
use Filament\Actions\Action;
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

        return $table->stackedOnMobile()
            ->query(fn (): Builder => self::query()->with('zone'))
            ->heading($t('volver_tarea'))->description($t('volver_tarea_ayuda'))
            ->defaultSort('volver_en')->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->columns([
                TextColumn::make('volver_en')->label($t('volver_en'))->date('d/m/Y')->sortable()->description(fn (Lead $record): string => self::states()[$record->estado] ?? $record->estado),
                TextColumn::make('titulo')->label($t('anuncio'))->wrap()->limit(90)->placeholder($t('ver'))->url(fn (Lead $record): string => (string) $record->url, true)
                    ->description(fn (Lead $record): string => DailyReport::facts($record)),
                TextColumn::make('ciudad')->label($t('ciudad'))->state(fn (Lead $record): ?string => $record->place())->description(fn (Lead $record): ?string => $record->lugar ?: null)->placeholder($t('sin_localidad'))->searchable(['ciudad', 'lugar'])->sortable()->wrap(),
                TextColumn::make('precio')->label($t('precio'))->formatStateUsing(fn ($state): string => StudyReport::euros($state))->placeholder('—')->sortable(),
                TextColumn::make('visto_en')->label($t('visto'))->date('d/m/Y')->sortable(),
                TextColumn::make('telefono')->label($t('telefono'))->placeholder($t('sin_telefono'))
                    ->url(fn (Lead $record): ?string => ($n = preg_replace('/[^\d+]/', '', (string) $record->telefono)) ? 'tel:'.$n : null)
                    ->description(fn (Lead $record): ?string => $record->nombre),
                TextColumn::make('nota')->label($t('nota'))->wrap()->limit(120)->placeholder('—'),
            ])
            ->filters(self::leadFilters())->filtersFormColumns(2)->deferFilters(false)
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label($t('filtros')))
            ->recordActions([self::logCall()])->toolbarActions(array_slice(self::manyAtOnce(), 0, 2));
    }
}
