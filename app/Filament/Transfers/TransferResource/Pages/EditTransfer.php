<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\Pages;

use App\Filament\Transfers\InTransfers;
use App\Filament\Transfers\TransferForm;
use App\Filament\Transfers\TransferResource;
use App\Transfers\Models\Transfer;
use App\Transfers\TransferAccess;
use App\Transfers\Transfers;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/** The file of a business: its data in the first tab, and in the others its people, documents, signatures and quotes. */
final class EditTransfer extends EditRecord
{
    use InTransfers;

    protected static string $resource = TransferResource::class;

    /** Transfer::changes() of what is on screen: what somebody else has changed since is not written over. */
    #[Locked]
    public ?int $seen = null;

    public function getTitle(): string
    {
        return $this->transfer()->nombre;
    }

    public function getSubheading(): string
    {
        return $this->transfer()->referencia.' · '.__('traspasos_ficha.estados.'.$this->transfer()->estado);
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): string
    {
        return __('traspasos_ficha.pestanas.ficha');
    }

    /** The whole record would travel to the browser, and in it what this person may not see. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->seen = $this->transfer()->changes();

        return TransferForm::fromTransfer($this->transfer());
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        self::orSay(fn (): Transfer => Transfers::save(self::team(), self::person(), TransferForm::toSave($data), $this->transfer()));
        $this->seen = $this->transfer()->refresh()->changes();

        return $this->transfer();
    }

    protected function getSavedNotificationTitle(): string
    {
        return __('traspasos_ficha.hecho.guardar');
    }

    protected function getHeaderActions(): array
    {
        return [
            TransferResource::repriceAction(fn (): Transfer => $this->transfer(), fn () => $this->save(shouldRedirect: false, shouldSendSavedNotification: false)),
            Action::make('historial')->label(__('traspasos.acciones.historial'))->icon('heroicon-m-clock')->color('gray')->modalSubmitAction(false)->modalCancelActionLabel(__('traspasos.acciones.cerrar'))
                ->modalContent(fn (): View => view('traspasos::historial', ['lineas' => $this->history(),
                    'textos' => ['traspasos_ficha', 'traspasos_participantes', 'traspasos_documentacion', 'traspasos_firma', 'traspasos_arras', 'traspasos_cobros', 'traspasos_revision', 'traspasos_servicios']])),
        ];
    }

    /**
     * What has been done to it. Of what is billed and collected, whoever may not see it reads that it happened and nothing else.
     *
     * @return list<array<string, mixed>>
     */
    private function history(): array
    {
        $all = self::may(TransferAccess::BILLING);

        return array_map(fn (array $line): array => $all || ! str_starts_with($line['que'], 'cobro_') ? $line : [...$line, 'datos' => []], $this->transfer()->historial ?? []);
    }

    private function transfer(): Transfer
    {
        $record = $this->getRecord();
        assert($record instanceof Transfer);
        $record->read = $this->seen;

        return $record;
    }
}
