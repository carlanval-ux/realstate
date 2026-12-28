<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\InTransferFile;
use App\Filament\Transfers\QuoteResource;
use App\Transfers\Models\Quote;
use App\Transfers\Quotes;
use App\Transfers\TransferAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The quotes of the transfer: those this person may open, a new one with what the file knows, or one that was already made. */
final class QuotesRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'quotes';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => TransferAccess::limit($query, auth()->user(), self::team())->with('user'))
            ->defaultSort('id', 'desc')
            ->stackedOnMobile()
            ->recordUrl(fn (Quote $record): string => QuoteResource::getUrl('edit', ['record' => $record]))
            ->columns(QuoteResource::columns())
            ->headerActions([
                Action::make('nuevo')->label(__('traspasos.acciones.calcular'))->icon('heroicon-m-calculator')
                    ->url(fn (): string => QuoteResource::getUrl('create', ['traspaso' => $this->transfer()->getKey()])),
                Action::make('vincular')->label(__('traspasos_ficha.acciones.vincular'))->modalSubmitActionLabel(__('traspasos_ficha.acciones.vincular'))->icon('heroicon-m-link')->color('gray')
                    ->modalDescription(__('traspasos_ficha.ayudas.vincular'))
                    ->schema([
                        Select::make('quote_id')->label(__('traspasos.pantallas.presupuestos'))->required()->searchable()
                            ->options(fn (): array => $this->loose())->getSearchResultsUsing($this->loose(...))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => ($quote = QuoteResource::getEloquentQuery()->whereKey($value)->first()) === null ? null : self::name($quote)),
                    ])
                    ->action(function (array $data): void {
                        $quote = QuoteResource::getEloquentQuery()->findOrFail($data['quote_id']);
                        self::orSay(fn (): Quote => Quotes::attach($quote, $this->transfer(), self::person()));
                        self::done('vincular', 'traspasos_ficha');
                    }),
            ])
            ->emptyStateIcon('heroicon-o-calculator')
            ->emptyStateHeading(__('traspasos.vacio.presupuestos'))
            ->emptyStateDescription(__('traspasos_ficha.vacio.presupuestos_ayuda'));
    }

    /** @return array<int, string> the latest quotes this person carries that are of no transfer yet */
    private function loose(?string $search = null): array
    {
        return QuoteResource::getEloquentQuery()->whereNull('transfer_id')
            ->when(filled($search), fn (Builder $query): Builder => $query->where(fn (Builder $query): Builder => $query->where('referencia', 'like', '%'.$search.'%')->orWhere('titulo', 'like', '%'.$search.'%')))
            ->latest('id')->limit(30)->get()->mapWithKeys(fn (Quote $quote): array => [$quote->getKey() => self::name($quote)])->all();
    }

    private static function name(Quote $quote): string
    {
        return implode(' · ', array_filter([$quote->referencia, $quote->titulo ?? $quote->negocio['nombre'] ?? null]));
    }
}
