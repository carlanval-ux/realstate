<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TariffResource\Pages;

use App\Filament\Transfers\InTransfers;
use App\Filament\Transfers\TariffForm;
use App\Filament\Transfers\TariffResource;
use App\Transfers\Models\Tariff;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** One version: a draft is filled in and approved here; an approved one is only read. */
final class EditTariff extends EditRecord
{
    use InTransfers;

    protected static string $resource = TariffResource::class;

    public function getTitle(): string
    {
        return __('traspasos.tarifa.titulo', ['version' => $this->tariff()->version]);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return TariffForm::fromValues($this->tariff()->valores);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(TariffResource::editable($this->tariff()->refresh()), 403);
        self::orSay(fn (): bool => $this->tariff()->update(['valores' => TariffForm::toValues($data)]));

        return $record;
    }

    protected function getSavedNotificationTitle(): string
    {
        return __('traspasos.hecho.guardar_tarifa');
    }

    protected function getFormActions(): array
    {
        return TariffResource::editable($this->tariff()) ? parent::getFormActions() : [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('aprobar')->label(__('traspasos.acciones.aprobar_tarifa'))->modalSubmitActionLabel(__('traspasos.acciones.aprobar_tarifa'))->icon('heroicon-m-check-badge')
                ->visible(fn (): bool => TariffResource::editable($this->tariff()))
                ->modalDescription(__('traspasos.ayudas.aprobar_tarifa'))
                // What is approved is what is on the screen, not what was saved some time ago.
                ->mountUsing(function (?Schema $schema): void {
                    $this->handleRecordUpdate($this->tariff(), $this->form->getState());
                    $schema?->fill(['desde' => $this->tariff()->vigente_desde?->toDateString() ?? now('Europe/Madrid')->toDateString()]);
                })
                ->schema([DatePicker::make('desde')->label(__('traspasos.tarifa.vigente_desde'))->format('Y-m-d')->required()])
                ->action(function (array $data): void {
                    abort_unless(TariffResource::editable($this->tariff()->refresh()), 403);
                    self::orSay(fn () => $this->tariff()->approve(self::person(), Carbon::parse($data['desde'])));
                    self::done('aprobar_tarifa');
                    $this->redirect(TariffResource::getUrl('edit', ['record' => $this->tariff()]));
                }),
            TariffResource::newVersionAction($this->tariff()),
            TariffResource::differencesAction(),
        ];
    }

    private function tariff(): Tariff
    {
        $record = $this->getRecord();
        assert($record instanceof Tariff);

        return $record;
    }
}
