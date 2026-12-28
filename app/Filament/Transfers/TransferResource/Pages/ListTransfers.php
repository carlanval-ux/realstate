<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\Pages;

use App\Filament\Transfers\InTransfers;
use App\Filament\Transfers\TransferResource;
use App\Transfers\Indicators;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;

final class ListTransfers extends ListRecords
{
    use InTransfers;

    protected static string $resource = TransferResource::class;

    public function getSubheading(): string
    {
        return __('traspasos_ficha.ayudas.lista');
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        return [
            'todos' => Tab::make(__('traspasos_ficha.lista.todos')),
            'disponibles' => Tab::make(__('traspasos_ficha.lista.disponibles'))->modifyQueryUsing(fn (Builder $query): Builder => $query->where('estado', 'disponible')),
            'interesados' => Tab::make(__('traspasos_ficha.lista.interesados'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotIn('estado', ['cerrado', 'descartado'])->whereHas('people', fn (Builder $people): Builder => $people->whereIn('rol', ['comprador', 'interesado']))),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            // Worked out when it is opened: the list does not wait for it.
            Action::make('indicadores')->label(__('traspasos_indicadores.titulo'))->icon('heroicon-m-chart-bar')->color('gray')->modalWidth('3xl')
                ->modalSubmitAction(false)->modalCancelActionLabel(__('traspasos.acciones.cerrar'))
                ->schema([
                    Select::make('periodo')->label(__('traspasos_indicadores.periodo'))->default('anio')->live()->selectablePlaceholder(false)
                        ->options(array_combine(Indicators::PERIODS, array_map(fn (string $period): string => __('traspasos_indicadores.periodos.'.$period), Indicators::PERIODS))),
                    Html::make(function (Get $get): View {
                        abort_unless(TransferResource::canViewAny(), 403);
                        $period = in_array($get('periodo'), Indicators::PERIODS, true) ? $get('periodo') : 'anio';

                        return view('traspasos::indicadores', ['periodo' => $period, 'cifras' => Indicators::of(self::team(), self::person(), $period)]);
                    }),
                ]),
            CreateAction::make()->label(__('traspasos_ficha.acciones.nuevo'))->icon('heroicon-m-plus'),
        ];
    }
}
