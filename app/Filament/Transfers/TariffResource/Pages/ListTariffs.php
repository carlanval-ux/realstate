<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TariffResource\Pages;

use App\Filament\Transfers\InTransfers;
use App\Filament\Transfers\TariffResource;
use App\Transfers\PrivateSetup;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

final class ListTariffs extends ListRecords
{
    use InTransfers;

    protected static string $resource = TariffResource::class;

    public function getSubheading(): string
    {
        return __('traspasos.ayudas.tarifas');
    }

    protected function getHeaderActions(): array
    {
        return [
            TariffResource::newVersionAction(),
            Action::make('cargar')->label(__('traspasos.acciones.cargar'))->modalSubmitActionLabel(__('traspasos.acciones.cargar'))->icon('heroicon-m-arrow-up-tray')->color('gray')
                ->visible(fn (): bool => TariffResource::mayChange())
                ->modalDescription(__('traspasos.ayudas.cargar'))
                ->schema([
                    // Never stored: it is read and forgotten.
                    FileUpload::make('archivo')->label(__('traspasos.campos.archivo'))->storeFiles(false)->acceptedFileTypes(['application/json', 'text/plain'])->maxSize(12 * 1024)->required(),
                ])
                ->action(function (array $data): void {
                    $file = $data['archivo'];
                    abort_unless($file instanceof TemporaryUploadedFile, 422);
                    try {
                        $loaded = self::orSay(fn (): array => PrivateSetup::load(self::team(), (string) $file->get(), self::person()));
                    } finally {
                        $file->delete();
                    }
                    Notification::make()->success()->title(__('traspasos.hecho.cargar'))
                        ->body(__('traspasos.hecho.cargar_'.($loaded['tarifa'] === null ? 'igual' : 'tarifa')).' '.trans_choice('traspasos.hecho.cargar_plantillas', $loaded['plantillas']))->persistent()->send();
                }),
        ];
    }
}
