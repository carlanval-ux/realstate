<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Resumen» (dashboard): what only that person can do: say what came of an appointment and with what terms it goes on, and
 * answer whoever asks for a person. The rest goes by itself; without GoHighLevel's agent, answering is theirs too.
 */
final class CaptureTask extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CaptureAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), CaptureAccess::SALES, CaptureAccess::OPERATE) && self::query()->exists();
    }

    /** @return Builder<Opportunity> */
    public static function query(): Builder
    {
        $team = Filament::getTenant()?->getKey();
        $agent = $team !== null && Settings::forTeam($team)->get('ia_ghl');

        return Opportunity::query()->where('team_id', $team)->where('responsable_id', auth()->id())
            ->where(fn (Builder $q) => $q->where('estado', 'cita_pendiente')
                ->orWhere(fn (Builder $q) => $q->whereIn('estado', ['conversacion', 'cualificado'])->when($agent, fn (Builder $q) => $q->where('analisis->humano', true)))
                ->orWhere(fn (Builder $q) => $q->ourTurn()));
    }

    public function table(Table $table): Table
    {
        return $table->stackedOnMobile()
            ->query(fn (): Builder => self::query()->with('lead'))
            ->heading(__('captacion.tarea.titulo'))->description(__('captacion.tarea.ayuda'))
            ->defaultSort('estado_en')->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->columns([
                TextColumn::make('estado')->label(__('captacion.campos.estado'))->badge()->formatStateUsing(fn (string $state): string => __('captacion.estados.'.$state))->color(FunnelPage::color(...))->description(fn (Opportunity $record): string => Event::why($record->motivo))->wrap(),
                TextColumn::make('inmueble')->label(__('captacion.campos.inmueble'))->state(fn (Opportunity $record): string => $record->lead?->titulo ?? $record->reference())->weight(FontWeight::Medium)->limit(80)->wrap()->description(fn (Opportunity $record): ?string => $record->town()),
                TextColumn::make('estado_en')->label(__('captacion.campos.desde_cuando'))->since()->sortable(),
            ])
            ->recordActions([Action::make('abrir')->label(__('captacion.abrir'))->icon('heroicon-m-arrow-right')->url(fn (Opportunity $record): string => OpportunityPage::getUrl(['oportunidad' => $record->getKey()]))]);
    }
}
