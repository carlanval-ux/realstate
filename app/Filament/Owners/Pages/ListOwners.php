<?php

declare(strict_types=1);

namespace App\Filament\Owners\Pages;

use App\Acquisition\GhlHandoff;
use App\Filament\Owners\OwnerIntakeAction;
use App\Filament\Owners\OwnerResource;
use App\Filament\Pages\OwnerLinkingQueue;
use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use App\Owners\OwnerProfile;
use App\Signing\FormTemplate;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

final class ListOwners extends ListRecords
{
    protected static string $resource = OwnerResource::class;

    protected function getHeaderActions(): array
    {
        $pending = GhlHandoff::pendingForTeam(Filament::getTenant()?->getKey())->count();

        return [
            Action::make('pending_link')->label(__('propietarios.queue.title'))->icon('heroicon-o-link')
                ->color($pending > 0 ? 'warning' : 'gray')->badge($pending > 0 ? (string) $pending : null)
                ->url(OwnerLinkingQueue::getUrl()),
            $this->registrationLinkAction(),
            CreateAction::make(),
        ];
    }

    /** «Link de registro»: a short link (OwnerIntake, no owner yet) for a new owner to register themselves. */
    public function registrationLinkAction(): Action
    {
        return Action::make('registrationLink')->label(__('propietarios.formulario.registro'))->icon('heroicon-o-qr-code')->color('gray')
            ->visible(fn (): bool => OwnerProfile::canAccess())
            ->modalWidth('4xl')->modalIcon('heroicon-o-link')
            ->modalHeading(__('propietarios.formulario.registro'))->modalDescription(__('propietarios.formulario.registro_ayuda', ['days' => OwnerIntake::DAYS]))
            ->modalSubmitActionLabel(__('propietarios.formulario.registro_generar'))
            ->fillForm(['operation' => 'alquiler'])
            ->schema([ToggleButtons::make('operation')->label(__('propietarios.formulario.venta.operacion'))->inline()->live()->required()
                ->options(__('propietarios.formulario.venta.operaciones'))->helperText(__('propietarios.formulario.venta.operacion_ayuda')),
                // Who will fill it in is not known: the one of a natural person. A company's is told to the team (OwnerIntakes::sign).
                OwnerIntakeAction::contract(fn (): ?FormTemplate => OwnerIntakes::template())])
            ->action(function (array $data, Action $action): void {
                $teamId = Filament::getTenant()?->getKey() ?? auth()->user()?->current_team_id;
                abort_if($teamId === null, 403);
                $operation = (string) ($data['operation'] ?? 'alquiler');
                $template = $operation === 'alquiler' ? OwnerIntakes::template() : null;
                try {
                    $own = $template === null ? null : TemplateEditor::own($template, $data['contrato'] ?? null, (int) auth()->id());
                } catch (SigningFailed $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                    $action->halt();

                    return;
                }
                [$intake, $url] = OwnerIntake::issue(null, null, (int) auth()->id(), 'enlace', $teamId, operation: $operation);
                $intake->forceFill(['contract_text' => $own])->save();
                $this->replaceMountedAction('registrationLinkReady', ['url' => $url, 'expires' => $intake->expires_at->timezone('Europe/Madrid')->format('d/m/Y'), 'operation' => $intake->operation]);
            });
    }

    /** The link just created: copy it or share it on WhatsApp (wa.me, the team's own WhatsApp picks the contact). */
    public function registrationLinkReadyAction(): Action
    {
        return Action::make('registrationLinkReady')->modalHeading(__('propietarios.formulario.registro_listo'))
            ->modalDescription(fn (array $arguments): string => __('propietarios.formulario.registro_listo_ayuda', ['fecha' => $arguments['expires'] ?? '']))
            ->fillForm(fn (array $arguments): array => ['url' => $arguments['url'] ?? ''])
            ->schema([TextInput::make('url')->label(__('propietarios.formulario.registro_enlace'))->readOnly()->copyable(copyMessage: __('propietarios.formulario.registro_copiado'))])
            ->modalSubmitAction(false)->modalCancelActionLabel(__('propietarios.formulario.cerrar'))
            ->extraModalFooterActions(fn (Action $action): array => [
                Action::make('shareWhatsApp')->label(__('propietarios.formulario.registro_whatsapp'))->icon('heroicon-o-chat-bubble-left-right')->color('success')
                    ->url('https://wa.me/?text='.rawurlencode(__('propietarios.formulario.'.(($action->getArguments()['operation'] ?? null) === 'venta' ? 'venta.' : '').'registro_mensaje', ['url' => $action->getArguments()['url'] ?? ''])))
                    ->openUrlInNewTab(),
            ]);
    }
}
