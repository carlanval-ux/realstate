<?php

declare(strict_types=1);

namespace App\Filament\Transfers\QuoteResource\Pages;

use App\Capture\Notices;
use App\Filament\Documents\ContractEditor;
use App\Filament\Transfers\InTransfers;
use App\Filament\Transfers\QuoteForm;
use App\Filament\Transfers\QuoteResource;
use App\Filament\Transfers\TransferResource;
use App\Filament\Transfers\TransferResource\RelationManagers\SignaturesRelationManager;
use App\Models\User;
use App\Signing\FormTemplate;
use App\Transfers\Documents;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use App\Transfers\Models\TransferSignature;
use App\Transfers\Quotes;
use App\Transfers\Signatures;
use App\Transfers\TransferAccess;
use App\Transfers\Transfers;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One quote: the calculator while it is a simulation and, once issued, what was offered with its papers and acceptances.
 * What an action does is checked again by App\Transfers\Quotes; here it is only not offered when it makes no sense.
 */
final class EditQuote extends EditRecord
{
    use InTransfers;

    protected static string $resource = QuoteResource::class;

    /** Quote::changes() of what is on screen: nothing is done to a quote that somebody else has changed since. */
    #[Locked]
    public ?int $seen = null;

    public function getTitle(): string
    {
        return $this->quote()->referencia;
    }

    public function getSubheading(): ?string
    {
        return $this->quote()->titulo;
    }

    /** The whole record would travel to the browser, and in it the formula: only what was typed goes. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->seen = $this->quote()->changes();

        return QuoteForm::fromQuote($this->quote());
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        self::orSay(fn (): Quote => Quotes::save(self::team(), self::person(), QuoteForm::toSave($data), $this->quote()));
        $this->seen = $this->quote()->refresh()->changes();

        return $this->quote();
    }

    protected function getSavedNotificationTitle(): string
    {
        return __('traspasos.hecho.guardar');
    }

    protected function getFormActions(): array
    {
        return $this->quote()->editable() ? parent::getFormActions() : [];
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label(__('traspasos.acciones.guardar'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->step('emitir', 'heroicon-m-document-check', fn (): Quote => Quotes::issue($this->quote(), self::person()))->color('primary')->requiresConfirmation()->modalDescription(__('traspasos.ayudas.emitir'))
                ->visible(fn (): bool => $this->quote()->editable()),
            $this->step('resolver', 'heroicon-m-shield-check', fn (array $data): Quote => $this->answered(Quotes::resolveApproval($this->quote(), self::person(), (bool) $data['si'], $data['nota'] ?? null)))
                ->modalDescription(fn (): ?string => $this->quote()->aprobacion['nota'] ?? null)
                ->schema([
                    ToggleButtons::make('si')->label(__('traspasos.campos.aprobar'))->boolean(__('traspasos.campos.si_aprobar'), __('traspasos.campos.no_aprobar'))->inline()->required(),
                    Textarea::make('nota')->label(__('traspasos.campos.nota'))->rows(2)->maxLength(1000),
                ])
                ->visible(fn (): bool => $this->quote()->editable() && $this->approval() === 'pendiente' && ! QuoteForm::lacksPermission($this->quote()->resultado)),
            $this->step('pedir', 'heroicon-m-hand-raised', fn (array $data): Quote => $this->asked(Quotes::requestApproval($this->quote(), self::person(), $data['nota'] ?? null)))
                ->schema([Textarea::make('nota')->label(__('traspasos.campos.nota'))->helperText(__('traspasos.ayudas.pedir'))->rows(2)->maxLength(1000)])
                ->visible(fn (): bool => $this->quote()->editable() && QuoteForm::lacksPermission($this->quote()->resultado) && ! in_array($this->approval(), ['pendiente', 'aprobada'], true)),
            $this->step('conflicto', 'heroicon-m-scale', fn (array $data): Quote => Quotes::checkConflict($this->quote(), self::person(), (bool) $data['sin_conflicto'], (string) $data['nota']))
                ->modalDescription(__('traspasos.ayudas.conflicto'))
                ->schema(QuoteForm::conflict())
                ->visible(fn (): bool => $this->quote()->editable() && Quotes::bothServices($this->quote())),
            TransferResource::repriceAction(fn (): ?Transfer => $this->quote()->transfer, fn () => $this->keep())->visible(fn (): bool => TransferResource::repriced($this->quote())),
            ActionGroup::make([
                QuoteResource::duplicateAction(fn () => $this->keep()),
                $this->step('revisar', 'heroicon-m-pencil-square', fn (array $data): Quote => Quotes::revise($this->quote(), self::person(), (string) $data['motivo']))
                    ->modalDescription(__('traspasos.ayudas.revisar'))->schema([QuoteForm::reason()])
                    ->visible(fn (): bool => in_array($this->quote()->estado, ['emitido', 'aceptado', 'rechazado'], true)),
                $this->step('reparto', 'heroicon-m-users', fn (array $data): Quote => Quotes::resplit($this->quote(), self::person(), QuoteForm::entrada($data)['reparto'], QuoteForm::clients($data), (string) $data['motivo']))
                    ->modalDescription(__('traspasos.ayudas.cambiar_reparto'))->modalWidth('3xl')->schema(QuoteForm::resplit())
                    ->mountUsing(function (?Schema $schema): void {
                        $schema?->fill($this->sharing());
                    })
                    ->visible(fn (): bool => $this->offered() && ! $this->quote()->expired() && $this->has('servicio') && $this->quote()->shared()),
                $this->step('rechazar', 'heroicon-m-x-circle', fn (array $data): Quote => Quotes::reject($this->quote(), self::person(), (string) $data['motivo']))->color('danger')
                    ->schema([QuoteForm::reason()])->visible(fn (): bool => $this->quote()->estado === 'emitido'),
                Action::make('ficha')->label(__('traspasos_ficha.acciones.crear_ficha'))->icon('heroicon-m-building-storefront')->color('gray')
                    ->action(function (): void {
                        $this->keep();
                        $transfer = self::orSay(fn (): Transfer => Transfers::fromQuote($this->quote(), self::person()));
                        self::done('crear_ficha', 'traspasos_ficha');
                        $this->redirect(TransferResource::getUrl('edit', ['record' => $transfer]));
                    })
                    ->visible(fn (): bool => $this->quote()->transfer_id === null),
                Action::make('historial')->label(__('traspasos.acciones.historial'))->icon('heroicon-m-clock')->color('gray')->modalSubmitAction(false)->modalCancelActionLabel(__('traspasos.acciones.cerrar'))
                    ->modalContent(fn (): View => view('traspasos::historial', ['lineas' => $this->quote()->historial, 'textos' => ['traspasos', 'traspasos_firma']])),
            ])->label(__('traspasos.acciones.mas'))->icon('heroicon-m-ellipsis-vertical')->color('gray')->button(),
        ];
    }

    /** One of those who pay says yes, from their row. */
    public function aceptarAction(): Action
    {
        return $this->step('aceptar', 'heroicon-m-check-circle', fn (array $data, array $arguments): Quote => Quotes::accept($this->payer($arguments), self::person(), $data['nota'] ?? null))->color('success')
            ->modalDescription(fn (array $arguments): string => __('traspasos.ayudas.aceptar', ['quien' => $this->name($arguments)]))
            ->schema([TextInput::make('nota')->label(__('traspasos.campos.aceptacion_nota'))->helperText(__('traspasos.ayudas.aceptacion_nota'))->maxLength(1000)])
            ->visible(fn (): bool => $this->quote()->estado === 'emitido' && ! $this->quote()->expired());
    }

    /**
     * What a paper asks for and nobody had written: tax number, address… It changes neither the price nor who pays: the
     * name and the contact are those of when it was issued.
     */
    public function datosAction(): Action
    {
        return $this->step('datos', 'heroicon-m-identification', fn (array $data, array $arguments): Quote => $this->complete($this->payer($arguments), $data))
            ->modalDescription(fn (array $arguments): string => $this->name($arguments))->modalWidth('3xl')
            ->schema(QuoteForm::client(details: true))
            ->mountUsing(function (?Schema $schema, array $arguments): void {
                $schema?->fill(QuoteForm::fromPayer($this->payer($arguments)));
            })
            ->visible(fn (): bool => $this->offered());
    }

    /** A paper of one payer, made now with what the quote had when it was issued. */
    public function documento(string $tipo, int $pagador): ?StreamedResponse
    {
        $payer = $this->payer(['pagador' => $pagador]);
        abort_unless(in_array($tipo, Documents::available($this->quote(), $payer), true), 404);
        try {
            $made = self::orSay(fn (): array => Documents::make($tipo, $payer));
        } catch (Halt) {
            return null;
        }

        return response()->streamDownload(function () use ($made): void {
            echo $made['pdf'];
        }, $made['nombre'], ['Content-Type' => 'application/pdf']);
    }

    /** Sends a paper of one payer to be signed. What each button is of travels in its arguments and is looked for again. */
    public function firmarAction(): Action
    {
        return $this->signing('firmar', 'heroicon-m-pencil', function (array $data, array $arguments): void {
            $signature = Signatures::send((string) ($arguments['tipo'] ?? ''), $this->payer($arguments), self::person());
            if ($signature->request->driver === 'simulado') {
                Notification::make()->warning()->title(__('traspasos_firma.ayudas.simulado'))->send();
            }
        })->requiresConfirmation()->modalDescription(fn (array $arguments): string => __('traspasos_firma.ayudas.firmar', ['quien' => $this->name($arguments)]));
    }

    /** Reads one of the papers that are signed and, if need be, changes its text for this client. */
    public function textoAction(): Action
    {
        $paper = fn (array $arguments): array => Documents::toRead((string) ($arguments['tipo'] ?? ''), $this->payer($arguments));

        return $this->signing('texto', 'heroicon-m-document-magnifying-glass', fn (array $data, array $arguments) => Signatures::write((string) ($arguments['tipo'] ?? ''), $this->payer($arguments), self::person(), $data['contrato'] ?? null))
            ->modalWidth('4xl')->modalDescription(fn (array $arguments): string => $this->name($arguments))->modalSubmitActionLabel(__('plantillas.guardar'))
            ->fillForm(fn (array $arguments): array => ['contrato' => ContractEditor::fromOwn(Documents::own((string) ($arguments['tipo'] ?? ''), $this->payer($arguments)))])
            ->schema(fn (array $arguments): array => [ContractEditor::make('contrato')->label(__('plantillas.documento'))->helperText(__('traspasos_firma.ayudas.texto'))
                ->contract(fn (): FormTemplate => $paper($arguments)[0], fn (): array => $paper($arguments)[1])]);
    }

    public function enlaceAction(): Action
    {
        return $this->signing('enlace', 'heroicon-m-paper-airplane', function (array $data, array $arguments): void {
            if (! Signatures::deliver($this->signature($arguments), self::person(), (string) $data['canal'])) {
                throw new Halt();
            }
        }, false)->modalDescription(__('traspasos_firma.ayudas.enlace'))
            ->schema([ToggleButtons::make('canal')->label(__('traspasos_firma.campos.canal'))->options(['whatsapp' => 'WhatsApp', 'email' => __('traspasos_firma.campos.correo')])->default('whatsapp')->inline()->required()]);
    }

    public function anularFirmaAction(): Action
    {
        return $this->signing('anularFirma', 'heroicon-m-x-circle', fn (array $data, array $arguments) => Signatures::cancel($this->signature($arguments), self::person()))->color('danger')
            ->requiresConfirmation()->modalDescription(__('traspasos_firma.ayudas.anularFirma'))
            // Also in one that was replaced or rejected, should its link still be alive.
            ->visible(fn (): bool => self::may(TransferAccess::SIGN));
    }

    public function papelAction(): Action
    {
        return $this->signing('papel', 'heroicon-m-arrow-up-tray', fn (array $data, array $arguments): TransferSignature => SignaturesRelationManager::file((string) ($arguments['tipo'] ?? ''), $this->payer($arguments), $data))
            ->modalDescription(fn (array $arguments): string => __('traspasos_firma.ayudas.papel', ['quien' => $this->name($arguments)]))->schema(fn (): array => SignaturesRelationManager::scan($this->quote()->emitido_at));
    }

    /** What has been kept of a signature: the signed document, its evidence or its scan. */
    public function firmado(int $firma, string $archivo): ?StreamedResponse
    {
        try {
            return self::orSay(fn (): StreamedResponse => Signatures::download($this->signature(['firma' => $firma]), self::person(), $archivo));
        } catch (Halt) {
            return null;
        }
    }

    /**
     * Something done to a signature, by whoever may. App\Transfers\Signatures asks for the permission again.
     *
     * @param  Closure(array<string, mixed>, array<string, mixed>): mixed  $work
     * @param  bool  $told  whether it is said here that it is done
     */
    private function signing(string $name, string $icon, Closure $work, bool $told = true): Action
    {
        return Action::make($name)->label(__('traspasos_firma.acciones.'.$name))->modalSubmitActionLabel(__('traspasos_firma.acciones.'.$name))->icon($icon)->color('gray')
            ->visible(fn (): bool => $this->offered() && self::may(TransferAccess::SIGN))
            ->action(function (array $data, array $arguments) use ($name, $work, $told): void {
                self::orSay(fn (): mixed => $work($data, $arguments));
                if ($told) {
                    self::done($name, 'traspasos_firma');
                }
                $this->redirect(QuoteResource::getUrl('edit', ['record' => $this->quote()]));
            });
    }

    /**
     * Only one of this quote.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function signature(array $arguments): TransferSignature
    {
        return TransferSignature::query()->where('quote_id', $this->quote()->getKey())->findOrFail($arguments['firma'] ?? 0);
    }

    /**
     * Something done to the quote, that then opens as it is left (it may be another one). What was being typed is kept
     * before asking anything, or it would be lost and what is issued would not be what is seen.
     *
     * @param  Closure(array<string, mixed>, array<string, mixed>): Quote  $work
     */
    private function step(string $name, string $icon, Closure $work): Action
    {
        return Action::make($name)->label(__('traspasos.acciones.'.$name))->modalSubmitActionLabel(__('traspasos.acciones.'.$name))->icon($icon)->color('gray')
            ->mountUsing(function (?Schema $schema = null): void {
                $this->keep();
                $schema?->fill();
            })
            ->action(function (array $data, array $arguments) use ($name, $work): void {
                $quote = self::orSay(fn (): Quote => $work($data, $arguments));
                self::done($name);
                $this->redirect(QuoteResource::getUrl('edit', ['record' => $quote]));
            });
    }

    /** The bell of whoever may approve it, or the request would wait until somebody looks. */
    private function asked(Quote $quote): Quote
    {
        $needed = $quote->resultado['permisos'] ?? [];
        $people = Notices::people((int) $quote->team_id, TransferAccess::ADJUST)->filter(fn (User $user): bool => array_all($needed, fn (string $permission): bool => TransferAccess::allows($user, $quote->team_id, $permission)));

        return $this->ring($quote, 'pedida', ...$people);
    }

    private function answered(Quote $quote): Quote
    {
        return $this->ring($quote, $quote->aprobacion['estado'], ...User::query()->whereKey($quote->aprobacion['pedida_por'])->get());
    }

    private function ring(Quote $quote, string $what, User ...$people): Quote
    {
        foreach ($people as $user) {
            if (! $user->is(self::person())) {
                rescue(fn () => Notification::make()->info()->title(__('traspasos.campana.'.$what, ['referencia' => $quote->referencia]))->body(self::person()->name)
                    ->actions([Action::make('abrir')->label(__('traspasos.campana.abrir'))->url(QuoteResource::getUrl('edit', ['record' => $quote]))])->sendToDatabase($user), report: true);
            }
        }

        return $quote;
    }

    private function keep(): void
    {
        if (! $this->quote()->editable()) {
            return;
        }
        $data = $this->form->getState();
        // Nothing new, nothing to write in its history.
        if ($this->quote()->resultado === null || ($this->quote()->shared() && ! QuoteForm::sharing($this->quote())) || QuoteForm::toSave($data) != QuoteForm::toSave(QuoteForm::fromQuote($this->quote()))) {
            $this->handleRecordUpdate($this->quote(), $data);
        }
    }

    /**
     * The form to share it in another way, as it is shared now.
     *
     * @return array<string, mixed>
     */
    private function sharing(): array
    {
        $data = QuoteForm::fromQuote($this->quote());

        return Arr::only($data, ['modalidad', 'con_revision', 'revision', 'reparto_tipo', 'pagadores_en', 'pagadores', 'clientes']);
    }

    /** @param  array<string, mixed>  $data */
    private function complete(Payer $payer, array $data): Quote
    {
        return DB::transaction(function () use ($payer, $data): Quote {
            $quote = QuoteResource::getEloquentQuery()->lockForUpdate()->findOrFail($this->quote()->getKey());
            abort_unless(in_array($quote->estado, ['emitido', 'aceptado'], true), 403);
            $typed = Arr::except(array_intersect_key($data, QuoteForm::fromPayer(null)), ['party_id', 'nombre', 'municipio_ine']);
            $before = $payer->cliente ?? [];
            $payer->update(['cliente' => [...$before, ...$typed]]);
            $quote->log('datos_cliente', self::person(), ['clave' => $payer->clave, 'antes' => array_filter(array_diff_assoc($before, $payer->cliente ?? []), filled(...))]);
            $quote->save();

            return $quote;
        });
    }

    private function quote(): Quote
    {
        $record = $this->getRecord();
        assert($record instanceof Quote);
        $record->read = $this->seen;

        return $record;
    }

    /**
     * Always through its quote: a number of another quote finds nobody.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function payer(array $arguments): Payer
    {
        return $this->quote()->payers()->findOrFail($arguments['pagador'] ?? 0);
    }

    /** @param  array<string, mixed>  $arguments */
    private function name(array $arguments): string
    {
        return QuoteForm::payerNames($this->quote())[$this->payer($arguments)->clave] ?? '';
    }

    private function approval(): ?string
    {
        return $this->quote()->aprobacion['estado'] ?? null;
    }

    private function offered(): bool
    {
        return in_array($this->quote()->estado, ['emitido', 'aceptado'], true);
    }

    private function has(string $part): bool
    {
        return ($this->quote()->resultado[$part] ?? null) !== null;
    }
}
