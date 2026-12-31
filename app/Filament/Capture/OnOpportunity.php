<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\Agenda;
use App\Capture\Campaigns;
use App\Capture\CaptureAccess;
use App\Capture\CaptureException;
use App\Capture\Clock;
use App\Capture\Closers;
use App\Capture\Drafts;
use App\Capture\Funnel;
use App\Capture\Inbound;
use App\Capture\Ingest;
use App\Capture\Mandates;
use App\Capture\Models\Appointment;
use App\Capture\Models\Closer;
use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Service;
use App\Capture\Models\Text;
use App\Capture\Profiles;
use App\Capture\Sender;
use App\Communications\Communications;
use App\Filament\Documents\ContractEditor;
use App\Filament\Resources\FormTemplateResource;
use App\Owners\OwnerIntake;
use App\Owners\Responsible;
use App\Signing\FormTemplate;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** What can be done with one opportunity, from its own screen or from its card on the board. Always one the person may see. */
trait OnOpportunity
{
    /** @param array<string, mixed> $arguments */
    private function on(array $arguments = []): Opportunity
    {
        return CaptureAccess::limit(Opportunity::query(), auth()->user(), self::team())->findOrFail($arguments['id'] ?? $this->oportunidad ?? 0);
    }

    public function moverAction(): Action
    {
        return Action::make('mover')->label(__('captacion.acciones.mover'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-arrows-right-left')
            ->visible(fn (array $arguments): bool => array_diff(Funnel::options($this->on($arguments)), ['baja']) !== [])
            ->modalDescription(fn (array $arguments): string => $this->on($arguments)->reference().' · '.__('captacion.estados.'.$this->on($arguments)->estado))
            ->schema(fn (array $arguments): array => [
                Select::make('estado')->label(__('captacion.campos.estado'))->required()
                    ->options(collect(Funnel::options($this->on($arguments)))->reject(fn (string $s): bool => $s === 'baja')->mapWithKeys(fn (string $s): array => [$s => __('captacion.estados.'.$s)])->all()),
                Textarea::make('motivo')->label(__('captacion.campos.motivo'))->required()->minLength(3)->maxLength(280)->rows(2),
            ])
            ->action(fn (array $arguments, array $data) => self::attempt(fn () => Funnel::move($this->on($arguments), (string) $data['estado'], (string) $data['motivo'], byHand: true), __('captacion.acciones.movida')));
    }

    public function permisoAction(): Action
    {
        return Action::make('permiso')->label(__('captacion.acciones.permiso'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-check-badge')->color('success')
            ->visible(fn (): bool => in_array($this->on()->permiso_origen, [null, Opportunity::CRITERION], true) && ! in_array($this->on()->estado, ['baja', 'descartado', 'captado'], true))
            ->modalDescription(__('captacion.permiso.ayuda'))
            ->schema([
                Select::make('origen')->label(__('captacion.permiso.origen'))->required()->options(collect(Opportunity::CONSENTS)->mapWithKeys(fn (string $c): array => [$c => __('captacion.motivos.permiso_'.$c)])->all()),
                Textarea::make('prueba')->label(__('captacion.permiso.prueba'))->helperText(__('captacion.permiso.prueba_ayuda'))->required()->minLength(10)->maxLength(1000)->rows(3),
                DatePicker::make('caduca')->label(__('captacion.permiso.caduca'))->helperText(__('captacion.permiso.caduca_ayuda'))->native()->minDate(fn (): string => now(Clock::TZ)->toDateString()),
                Checkbox::make('despues')->label(__('captacion.permiso.despues'))->visible(fn (): bool => $this->on()->perfil === Profiles::OPPOSED)->accepted(),
                Checkbox::make('cierto')->label(__('captacion.permiso.cierto'))->accepted(),
            ])
            ->action(fn (array $data) => self::attempt(fn () => Funnel::grant($this->on(), (string) $data['origen'], (string) $data['prueba'], $data['caduca'] ?? null, (bool) ($data['despues'] ?? false)), __('captacion.permiso.guardado')));
    }

    public function retirarPermisoAction(): Action
    {
        return Action::make('retirarPermiso')->label(__('captacion.acciones.retirar_permiso'))->modalSubmitActionLabel(__('captacion.acciones.retirar_permiso'))->icon('heroicon-m-x-circle')->color('gray')
            ->visible(fn (): bool => $this->on()->permiso_en !== null)
            ->schema([TextInput::make('motivo')->label(__('captacion.campos.motivo'))->required()->minLength(3)->maxLength(280)])
            ->action(fn (array $data) => self::attempt(fn () => Funnel::withdraw($this->on(), (string) $data['motivo']), __('captacion.permiso.retirado')));
    }

    /** What somebody with several homes has written without saying of which: a person says it is about this one. */
    public function aclararAction(): Action
    {
        return Action::make('aclarar')->label(__('captacion.acciones.aclarar'))->modalSubmitActionLabel(__('captacion.acciones.aclarar_si'))->icon('heroicon-m-home')->color('warning')->requiresConfirmation()
            ->visible(fn (): bool => ! in_array($this->on()->estado, ['baja', 'descartado'], true) && Inbound::unclear($this->on())->isNotEmpty())
            ->modalDescription(fn (): string => Inbound::unclear($this->on())->pluck('cuerpo')->filter()->map(fn (string $said): string => '«'.Str::limit($said, 200).'»')->implode(' · '))
            ->action(fn () => self::attempt(fn () => Inbound::belongs($this->on()), __('captacion.acciones.aclarado')));
    }

    public function bajaAction(): Action
    {
        return Action::make('baja')->label(__('captacion.acciones.baja'))->icon('heroicon-m-no-symbol')->color('danger')->requiresConfirmation()
            ->visible(fn (): bool => $this->on()->estado !== 'baja' && $this->on()->estado !== 'captado')
            ->modalDescription(__('captacion.acciones.baja_ayuda'))
            ->schema([Checkbox::make('supresion')->label(__('captacion.acciones.baja_supresion'))->helperText(__('captacion.acciones.baja_supresion_ayuda'))])
            ->action(fn (array $data) => self::attempt(function () use ($data): void {
                $on = $this->on();
                if ($data['supresion'] ?? false) {
                    Funnel::erasureAsked($on->team_id, $on->telefono_hash, $on);
                }
                Funnel::move($on, 'baja', ($data['supresion'] ?? false) ? 'supresion_pedida' : 'baja_del_propietario');
            }, __('captacion.acciones.baja_hecha')));
    }

    public function revisarAction(): Action
    {
        return Action::make('revisar')->label(__('captacion.acciones.revisar'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-eye')->color('warning')
            ->visible(fn (): bool => $this->on()->revision && self::may(CaptureAccess::OPERATE))
            ->modalDescription(fn (): string => Event::why($this->on()->motivo))
            ->schema([ToggleButtons::make('particular')->label(__('captacion.acciones.quien'))->boolean(__('captacion.acciones.es_particular'), __('captacion.acciones.es_profesional'))->inline()->required()])
            ->action(fn (array $data) => self::attempt(fn () => Ingest::review($this->on(), (bool) $data['particular']), __('captacion.acciones.revisada')));
    }

    public function asignarAction(): Action
    {
        return Action::make('asignar')->label(__('captacion.acciones.asignar'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-user-plus')->color('gray')
            ->visible(fn (): bool => self::may(CaptureAccess::OPERATE) && ! in_array($this->on()->estado, ['baja', 'descartado'], true))
            ->fillForm(fn (): array => ['user_id' => $this->on()->responsable_id])
            ->schema([Select::make('user_id')->label(__('captacion.campos.responsable'))->required()->options(fn (): array => Responsible::options(self::team()))->searchable()->helperText(__('captacion.acciones.asignar_ayuda'))])
            ->action(fn (array $data) => self::attempt(function () use ($data): void {
                abort_unless(isset(Responsible::options(self::team())[(int) $data['user_id']]), 422);
                Closers::assign($this->on(), (int) $data['user_id']);
            }, __('captacion.acciones.asignada')));
    }

    public function datosAction(): Action
    {
        return Action::make('datos')->label(__('captacion.acciones.datos'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-pencil-square')->color('gray')
            ->fillForm(fn (): array => [...$this->on()->only(['servicio_id', 'honorarios', 'nota']), 'email' => $this->on()->email()])
            ->schema([
                TextInput::make('telefono')->label(__('captacion.campos.telefono'))->helperText(__('captacion.campos.telefono_ayuda'))->tel()->maxLength(30)->visible(fn (): bool => $this->on()->phone() === null),
                TextInput::make('email')->label(__('captacion.campos.email'))->helperText(__('captacion.campos.email_ayuda'))->email()->maxLength(190),
                Select::make('servicio_id')->label(__('captacion.campos.servicio'))->options(fn (): array => Service::query()->where('team_id', self::team())->where('activo', true)->orderBy('nombre')->pluck('nombre', 'id')->all())->helperText(__('captacion.campos.servicio_ayuda')),
                TextInput::make('honorarios')->label(__('captacion.campos.honorarios'))->numeric()->minValue(0)->suffix('€')->visible(fn (): bool => $this->on()->estado === 'captado'),
                Textarea::make('nota')->label(__('captacion.campos.nota'))->maxLength(2000)->rows(4),
            ])
            ->action(fn (array $data) => self::attempt(function () use ($data): void {
                $on = $this->on();
                $on->forceFill(array_diff_key($data, ['telefono' => 1, 'email' => 1]))->save();
                Funnel::reach($on, $data['telefono'] ?? null, $data['email'] ?? null);
            }, __('captacion.guardado')));
    }

    public function escribirAction(): Action
    {
        return Action::make('escribir')->label(__('captacion.acciones.escribir'))->icon('heroicon-m-paper-airplane')
            ->visible(fn (): bool => $this->on()->phone() !== null && $this->on()->estado !== 'baja')
            ->modalDescription(fn (): string => __(self::settings()->get('simulacion') ? 'captacion.acciones.escribir_simulado' : 'captacion.acciones.escribir_real'))
            ->schema([
                Hidden::make('clave')->default(fn (): string => (string) Str::uuid()),
                Select::make('objecion')->label(__('captacion.acciones.usar_texto'))->live()->options(fn (): array => $this->answers())
                    ->afterStateUpdated(fn (?string $state, Set $set) => $set('cuerpo', $state === null ? '' : Text::query()->where('team_id', self::team())->find($state)?->cuerpo)),
                Textarea::make('cuerpo')->label(__('captacion.campos.texto'))->required()->maxLength(2000)->rows(6),
            ])
            ->action(function (array $data): void {
                $on = $this->on();
                self::attempt(function () use ($on, $data): void {
                    // What was written by hand is read as a text too: its variables are filled in or it does not go.
                    $made = Campaigns::compose($on->campaign, $on, 'manual', text: new Text(['team_id' => $on->team_id, 'etapa' => 'manual', 'cuerpo' => (string) $data['cuerpo']]));
                    if ($made['falta'] !== []) {
                        throw new CaptureException(Event::why('faltan_datos').' '.implode(', ', $made['falta']));
                    }
                    Sender::manual($on, $made['cuerpo'], (string) $data['clave']);
                }, __(self::settings()->get('simulacion') ? 'captacion.acciones.simulado' : 'captacion.acciones.enviado'));
            });
    }

    public function citaAction(): Action
    {
        return Action::make('cita')->label(__('captacion.acciones.cita'))->modalSubmitActionLabel(__('captacion.acciones.cita'))->icon('heroicon-m-calendar-days')->color('gray')
            ->visible(fn (): bool => ! in_array($this->on()->estado, ['detectado', 'clasificado', 'captado', 'perdido', 'descartado', 'baja'], true))
            ->modalDescription(fn (): ?string => $this->on()->appointments()->where('estado', 'confirmada')->exists() ? __('captacion.citas.se_mueve') : null)
            ->fillForm(fn (): array => ['user_id' => isset(self::closers()[$this->on()->responsable_id]) ? $this->on()->responsable_id : array_key_first(self::closers()), 'modalidad' => 'llamada'])
            ->schema([
                Select::make('user_id')->label(__('captacion.campos.responsable'))->required()->live()->options(fn (): array => self::closers())->afterStateUpdated(fn (Set $set) => $set('hueco', null)),
                ToggleButtons::make('modalidad')->label(__('captacion.campos.modalidad'))->inline()->required()->live()->options(collect(Appointment::KINDS)->mapWithKeys(fn (string $k): array => [$k => __('captacion.modalidades.'.$k)])->all())->afterStateUpdated(fn (Set $set) => $set('hueco', null)),
                Select::make('hueco')->label(__('captacion.citas.hueco'))->required()->searchable()->noSearchResultsMessage(__('captacion.citas.sin_huecos'))
                    ->options(fn (Get $get): array => self::slots((int) $get('user_id'), (string) $get('modalidad')))->helperText(__('captacion.citas.hueco_ayuda')),
                TextInput::make('enlace')->label(__('captacion.citas.enlace'))->url()->maxLength(500)->visible(fn (Get $get): bool => $get('modalidad') === 'videollamada'),
            ])
            ->action(fn (array $data) => self::attempt(fn () => Agenda::book($this->on(), (int) $data['user_id'], (string) $data['modalidad'], Carbon::parse((string) $data['hueco']), $data['enlace'] ?? null), __('captacion.citas.reservada')));
    }

    /**
     * What came of the call, in one step: each answer does the rest. From an appointment of the list, or the one waiting for
     * it when it was opened, whatever begins meanwhile.
     */
    public function resultadoAction(): Action
    {
        return Action::make('resultado')->label(__('captacion.acciones.resultado'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-flag')
            ->visible(fn (array $arguments): bool => $this->appointment($arguments)?->unanswered() ?? in_array($this->on()->estado, array_diff(Funnel::BUSY, ['encargo']), true))
            ->modalDescription(fn (array $arguments): string => ($one = $this->appointment($arguments)) === null ? __('captacion.resultados_ayuda.sin_cita') : Agenda::when($one))
            ->fillForm(fn (array $arguments): array => ['cita' => $this->appointment($arguments)?->getKey()])
            ->schema(fn (array $arguments): array => [
                Hidden::make('cita'),
                ToggleButtons::make('resultado')->label(__('captacion.campos.resultado'))->required()->live()
                    ->options(collect(Appointment::RESULTS)->reject(fn (string $s): bool => $s === 'no_asiste' && $this->appointment($arguments) === null)->mapWithKeys(fn (string $s): array => [$s => __('captacion.resultados.'.$s)])->all())
                    ->helperText(fn (Get $get): ?string => filled($get('resultado')) ? __('captacion.resultados_ayuda.'.$get('resultado')) : null),
                DatePicker::make('dia')->label(__('captacion.campos.seguir_en'))->native()->required()->minDate(fn (): string => now(Clock::TZ)->addDay()->toDateString())->visible(fn (Get $get): bool => $get('resultado') === 'seguimiento'),
                ...self::whatWasSaid(fn (Get $get): bool => in_array($get('resultado'), ['propuesta', 'pensarlo', 'seguimiento'], true)),
            ])
            ->action(function (array $arguments, array $data): void {
                $id = $arguments['cita'] ?? $data['cita'] ?? null;
                $appointment = filled($id) ? $this->appointment(['cita' => $id]) : null;
                $day = filled($data['dia'] ?? null) ? Carbon::parse((string) $data['dia'], Clock::TZ) : null;
                self::attempt(function () use ($appointment, $data, $day): void {
                    $on = $appointment->opportunity ?? $this->on();
                    if ($appointment !== null && ! $appointment->unanswered()) {
                        throw new CaptureException('cita_ya_respondida');
                    }
                    Agenda::note($on, $data['objecion'] ?? null, $data['motivacion'] ?? null);
                    $appointment === null ? Agenda::after($on, (string) $data['resultado'], $day) : Agenda::result($appointment, (string) $data['resultado'], $day);
                }, __('captacion.guardado'));
            });
    }

    /** The owner has the proposal, sent some other way: only then is it followed up. */
    public function propuestaEnviadaAction(): Action
    {
        return Action::make('propuestaEnviada')->label(__('captacion.acciones.propuesta_enviada'))->modalSubmitActionLabel(__('captacion.acciones.propuesta_enviada'))->icon('heroicon-m-paper-airplane')->color('success')
            ->visible(fn (): bool => $this->on()->estado === 'negociacion' && ($this->on()->analisis['propuesta_pendiente'] ?? false))
            ->modalDescription(__('captacion.acciones.propuesta_enviada_ayuda'))
            ->schema(self::whatWasSaid(fn (): bool => true))
            ->action(fn (array $data) => self::attempt(function () use ($data): void {
                $on = $this->on();
                Agenda::note($on, $data['objecion'] ?? null, $data['motivacion'] ?? null);
                Agenda::proposalSent($on);
            }, __('captacion.guardado')));
    }

    /** The contract as it stands, to be read here and, if it is right, sent to the owner to read. Nobody signs anything with it. */
    public function borradorAction(): Action
    {
        return Action::make('borrador')->label(__('captacion.borrador.revisar'))->icon('heroicon-m-document-magnifying-glass')->color('gray')->modalWidth('4xl')
            ->visible(fn (): bool => Drafts::ready($this->on()))
            ->modalHeading(__('captacion.borrador.revisar'))
            ->modalDescription(fn (): string => __('captacion.borrador.ayuda').(self::settings()->get('simulacion') ? ' '.__('captacion.acciones.escribir_simulado') : ''))
            ->fillForm(function (): array {
                $on = $this->on();

                return [...self::termsSoFar($on), 'nombre' => $on->borrador['nombre'] ?? $on->person(), 'contrato' => ContractEditor::fromOwn($on->borrador['texto'] ?? $on->encargo['texto'] ?? null), 'canales' => Drafts::CHANNELS, 'cuerpo' => Drafts::message($on), 'clave' => (string) Str::uuid()];
            })
            ->schema(function (): array {
                $terms = self::agreedTerms();
                $terms[2]->helperText(null)->required(fn (Get $get): bool => in_array('email', (array) $get('canales'), true));

                return [
                    Hidden::make('clave'),
                    TextInput::make('nombre')->label(__('captacion.borrador.propietario'))->helperText(__('captacion.borrador.propietario_ayuda'))->live(onBlur: true)->maxLength(200)->visible(fn (): bool => $this->on()->party_id === null),
                    ...$terms,
                    CheckboxList::make('canales')->label(__('captacion.borrador.por'))->options(collect(Drafts::CHANNELS)->mapWithKeys(fn (string $c): array => [$c => __('captacion.borrador.canales.'.$c)])->all())->columns(2)->required()->live(),
                    Textarea::make('cuerpo')->label(__('captacion.campos.texto'))->helperText(__('captacion.borrador.texto_ayuda'))->required()->maxLength(2000)->rows(5)->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (! str_contains((string) $value, '{enlace_borrador}')) {
                            $fail(__('captacion.borrador.falta_enlace'));
                        }
                    }),
                    $this->contract('nombre'),
                ];
            })
            ->modalSubmitActionLabel(__('captacion.borrador.enviar_ya'))
            ->extraModalFooterActions(fn (Action $action): array => [
                $action->makeModalSubmitAction('verPdf', arguments: ['pdf' => true])->label(__('captacion.borrador.ver_pdf'))->icon('heroicon-m-arrow-down-tray')->color('gray'),
                Action::make('editarPlantilla')->label(__('captacion.borrador.editar_plantilla'))->icon('heroicon-m-pencil-square')->color('gray')->visible(fn (): bool => FormTemplateResource::staff())
                    ->url(fn (): ?string => ($template = Drafts::template($this->on())) === null ? null : FormTemplateResource::getUrl('edit', ['record' => $template]), shouldOpenInNewTab: true),
            ])
            ->action(function (array $data, array $arguments, Action $action): ?StreamedResponse {
                $on = $this->on();
                if ($arguments['pdf'] ?? false) {
                    $pdf = '';
                    if (! self::attempt(function () use ($on, $data, &$pdf): void {
                        $pdf = Drafts::pdf($on, $data);
                    })) {
                        $action->halt();
                    }

                    return response()->streamDownload(function () use ($pdf): void {
                        echo $pdf;
                    }, 'CLARTO-borrador-'.$on->reference().'.pdf', ['Content-Type' => 'application/pdf']);
                }
                $sent = [];
                if (! self::attempt(function () use ($on, $data, &$sent): void {
                    $sent = Drafts::send($on, $data, auth()->id());
                })) {
                    $action->halt();
                }
                self::sayGone($sent, 'captacion.borrador.enviado');

                return null;
            });
    }

    /** @param array<string, ?string> $sent why it did not go out by each way; null when it did */
    private static function sayGone(array $sent, string $done): void
    {
        foreach ($sent as $channel => $why) {
            $by = __('captacion.borrador.canales.'.$channel);
            $why === null
                ? Notification::make()->success()->title($by.': '.__(self::settings()->get('simulacion') ? 'captacion.acciones.simulado' : $done))->send()
                : Notification::make()->danger()->title($by.': '.__('captacion.borrador.no_enviado'))->body($why)->persistent()->send();
        }
    }

    /** «Enviar formulario de datos»: at any stage and with nothing agreed yet. What they send stays on their file. */
    public function formularioAction(): Action
    {
        return Action::make('formulario')->label(__('captacion.formulario.enviar'))->icon('heroicon-m-clipboard-document-list')->color('gray')
            ->visible(fn (): bool => Mandates::mayAsk($this->on()))
            ->modalDescription(fn (): string => __('captacion.formulario.enviar_ayuda'.($this->on()->encargo_estado === null ? '' : '_encargo'), ['days' => OwnerIntake::DAYS]).(self::settings()->get('simulacion') ? ' '.__('captacion.acciones.escribir_simulado') : ''))
            ->modalSubmitActionLabel(__('captacion.formulario.enviar_ya'))
            ->fillForm(function (): array {
                $on = $this->on();

                return ['canales' => array_keys(array_filter(['whatsapp' => $on->phone(), 'email' => $on->email()])), 'email' => $on->email(), 'cuerpo' => Mandates::formMessage($on), 'clave' => (string) Str::uuid()];
            })
            ->schema([
                Hidden::make('clave'),
                CheckboxList::make('canales')->label(__('captacion.borrador.por'))->options(collect(Drafts::CHANNELS)->mapWithKeys(fn (string $c): array => [$c => __('captacion.borrador.canales.'.$c)])->all())->columns(2)->required()->live(),
                TextInput::make('email')->label(__('captacion.campos.email'))->email()->maxLength(190)->required(fn (Get $get): bool => in_array('email', (array) $get('canales'), true)),
                Textarea::make('cuerpo')->label(__('captacion.campos.texto'))->helperText(__('captacion.formulario.texto_ayuda'))->required()->maxLength(2000)->rows(11)->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if (! str_contains((string) $value, '{enlace_datos}')) {
                        $fail(__('captacion.formulario.falta_enlace'));
                    }
                }),
            ])
            ->action(function (array $data, Action $action): void {
                $sent = [];
                if (! self::attempt(function () use ($data, &$sent): void {
                    $sent = Mandates::sendForm($this->on(), $data, auth()->id());
                })) {
                    $action->halt();
                }
                self::sayGone($sent, 'captacion.formulario.enviado');
            });
    }

    /** What the contract says with the terms of that window, to be read and, if need be, changed for this client; or why it cannot be written yet. */
    private function contract(string ...$more): ContractEditor
    {
        $made = fn (Get $get): array => Drafts::document($this->on(), collect(['servicio_id', 'comision', 'meses', 'precio', ...$more])->mapWithKeys(fn (string $key): array => [$key => $get($key)])->all());

        return ContractEditor::make('contrato')->label(__('captacion.borrador.contenido'))->helperText(__('plantillas.ayuda_contrato'))
            ->contract(fn (Get $get): FormTemplate => $made($get)[0], fn (Get $get): array => $made($get)[1]);
    }

    /** @return list<Select|TextInput> what the messages after the call take into account */
    private static function whatWasSaid(Closure $visible): array
    {
        return [
            Select::make('objecion')->label(__('captacion.campos.objecion_llamada'))->helperText(__('captacion.campos.objecion_llamada_ayuda'))->visible($visible)
                ->options(collect(Text::OBJECTIONS)->mapWithKeys(fn (string $one): array => [$one => __('captacion.objeciones.'.$one)])->all()),
            TextInput::make('motivacion')->label(__('captacion.campos.motivacion'))->helperText(__('captacion.campos.motivacion_ayuda'))->visible($visible)->maxLength(80)->notRegex('/https?:|www\.|[{}\[\]|]|(?:\d[\s.\-]?){9,}/i'),
        ];
    }

    /** One still to come, from the list. */
    public function anularCitaAction(): Action
    {
        return Action::make('anularCita')->label(__('captacion.citas.anular'))->modalSubmitActionLabel(__('captacion.citas.anular'))->icon('heroicon-m-x-mark')->color('danger')
            ->schema([TextInput::make('motivo')->label(__('captacion.campos.motivo'))->required()->minLength(3)->maxLength(280)])
            ->action(function (array $arguments, array $data): void {
                $appointment = $this->appointment($arguments);
                abort_if($appointment === null, 404);
                self::attempt(fn () => Agenda::close($appointment, 'cancelada', (string) $data['motivo']), __('captacion.guardado'));
            });
    }

    /**
     * The one of the list, always of somebody the person may see; else the one of this opportunity waiting for its result.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function appointment(array $arguments): ?Appointment
    {
        $mine = Appointment::query()->where('team_id', self::team());

        return isset($arguments['cita'])
            ? $mine->whereIn('opportunity_id', CaptureAccess::limit(Opportunity::query(), auth()->user(), self::team())->select('id'))->findOrFail($arguments['cita'])
            : $mine->where('opportunity_id', $this->on()->getKey())->whereNull('resultado')->whereIn('estado', ['confirmada', 'realizada'])->where('empieza_en', '<=', now())->latest('empieza_en')->first();
    }

    /**
     * The terms agreed on the call, within the limits of the service.
     *
     * @return list<Select|Grid|TextInput>
     */
    private static function agreedTerms(): array
    {
        $service = fn (mixed $id): ?Service => self::mandateServices()->firstWhere('id', (int) $id);

        return [
            Select::make('servicio_id')->label(__('captacion.encargo.modalidad'))->required()->live()->options(fn (): array => self::mandateServices()->pluck('nombre', 'id')->all())
                ->helperText(fn (): ?string => self::mandateServices()->isEmpty() ? __('captacion.encargo.sin_modalidades') : null)
                ->afterStateUpdated(function (?string $state, Set $set) use ($service): void {
                    foreach (self::usualTerms($service($state)) as $key => $value) {
                        $set($key, $value);
                    }
                }),
            Grid::make(['default' => 1, 'sm' => 3])->schema([
                TextInput::make('comision')->label(__('captacion.encargo.comision'))->helperText(__('captacion.encargo.mas_iva'))->live(onBlur: true)->numeric()->step(0.01)->suffix('%')->required()->minValue(0)->maxValue(100),
                TextInput::make('meses')->label(__('captacion.encargo.meses'))->helperText(__('captacion.encargo.meses_ayuda'))->live(onBlur: true)->integer()->required()->minValue(0)->maxValue(Service::MONTHS),
                TextInput::make('precio')->label(__('captacion.encargo.precio'))->live(onBlur: true)->numeric()->minValue(1000)->maxValue(99999999)->suffix('€')->required(),
            ]),
            TextInput::make('email')->label(__('captacion.campos.email'))->helperText(__('captacion.encargo.email_ayuda'))->email()->maxLength(190),
        ];
    }

    /** @return array{comision: ?float, meses: ?int} */
    private static function usualTerms(?Service $service): array
    {
        return ['comision' => $service?->comision, 'meses' => $service?->meses_max ?? $service?->meses_min];
    }

    /** @return array<string, mixed> what was last agreed or proposed; else what the service says */
    private static function termsSoFar(Opportunity $on): array
    {
        $services = self::mandateServices();
        $chosen = $services->firstWhere('id', $on->servicio_id) ?? ($services->count() === 1 ? $services->first() : null);
        $agreed = array_filter(array_intersect_key((array) (isset($on->encargo['comision']) ? $on->encargo : ($on->propuesta ?: $on->borrador)), ['comision' => 1, 'meses' => 1, 'precio' => 1]), filled(...));

        return ['servicio_id' => $chosen?->getKey(), ...self::usualTerms($chosen), 'precio' => $on->lead?->precio, ...$agreed, 'email' => $on->email()];
    }

    /** «Preparar encargo de venta»: the terms agreed on the call. The rest goes by itself. */
    public function encargoAction(): Action
    {
        return Action::make('encargo')->label(__('captacion.acciones.encargo'))->modalWidth('4xl')->modalSubmitActionLabel(__('captacion.acciones.encargo'))->icon('heroicon-m-document-check')->color('success')
            ->visible(fn (): bool => in_array($this->on()->estado, Mandates::FROM, true))
            ->modalDescription(fn (): string => __($this->on()->encargo_estado === null || $this->on()->estado !== 'encargo' ? 'captacion.encargo.ayuda' : 'captacion.encargo.ya_hay_uno'))
            ->fillForm(fn (): array => [...self::termsSoFar($this->on()), ...$this->on()->only(['party_id', 'property_id']), 'contrato' => ContractEditor::fromOwn($this->on()->encargo['texto'] ?? $this->on()->borrador['texto'] ?? null)])
            ->schema([
                ...self::agreedTerms(),
                Select::make('party_id')->label(__('captacion.encargo.ficha'))->placeholder(__('captacion.encargo.ficha_nueva'))->live()->searchable()
                    ->helperText(fn (): string => ($like = $this->alike()) === null ? __('captacion.encargo.ficha_ayuda') : __('captacion.encargo.ficha_parecida', ['nombre' => $like->name]))
                    ->options(fn (): array => array_filter([(int) $this->alike()?->getKey() => $this->alike()?->name]))
                    ->getSearchResultsUsing(fn (string $search): array => Party::query()->where('team_id', self::team())->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'))->orderBy('name')->limit(30)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => Party::query()->where('team_id', self::team())->find($value)?->name)
                    ->afterStateUpdated(fn (Set $set) => $set('property_id', null)),
                Select::make('property_id')->label(__('captacion.encargo.inmueble'))->placeholder(__('captacion.encargo.inmueble_nuevo'))->helperText(__('captacion.encargo.inmueble_ayuda'))->visible(fn (Get $get): bool => filled($get('party_id')))
                    ->options(fn (Get $get): array => ($party = Party::query()->where('team_id', self::team())->find($get('party_id'))) === null ? [] : Mandates::homes($party)->mapWithKeys(fn (Property $home): array => [$home->getKey() => $home->reference().' · '.$home->address])->all())->live(),
                $this->contract('party_id', 'property_id'),
            ])
            ->action(function (array $data): void {
                $state = null;
                if (self::attempt(function () use ($data, &$state): void {
                    $state = Mandates::prepare($this->on(), $data, auth()->id());
                })) {
                    self::sayMandate($state);
                }
            });
    }

    public function reintentarEncargoAction(): Action
    {
        return Action::make('reintentarEncargo')->label(__('captacion.acciones.reintentar_encargo'))->icon('heroicon-m-arrow-path')->color('gray')->modalWidth('4xl')->modalDescription(__('captacion.encargo.reintentar_ayuda'))
            ->fillForm(fn (): array => ['contrato' => ContractEditor::fromOwn($this->on()->encargo['texto'] ?? null)])
            ->schema([ContractEditor::make('contrato')->label(__('captacion.borrador.contenido'))->helperText(__('plantillas.ayuda_contrato'))
                ->contract(fn (): FormTemplate => $this->agreedContract()[0], fn (): array => $this->agreedContract()[1])])
            ->visible(fn (): bool => $this->on()->estado === 'encargo' && $this->on()->party_id !== null && $this->on()->property_id !== null && in_array($this->on()->encargo_estado, ['datos_recibidos', 'preparado', 'rechazado', 'caducado'], true))
            ->action(function (array $data): void {
                $state = null;
                if (self::attempt(function () use ($data, &$state): void {
                    $state = Mandates::retry($this->on(), auth()->id(), (string) ($data['contrato'] ?? ''));
                })) {
                    self::sayMandate($state);
                }
            });
    }

    /** @return array{0: FormTemplate, 1: array<string, ?string>} the mandate as it was agreed (Drafts::document) */
    private function agreedContract(): array
    {
        return Drafts::document($this->on(), [...(array) $this->on()->encargo, 'servicio_id' => $this->on()->servicio_id]);
    }

    /** What it was left in, which is not always «sent»: something may be missing. */
    private static function sayMandate(?string $state): void
    {
        $fine = in_array($state, ['pendiente_datos', 'pendiente_firma'], true);
        $notice = Notification::make()->title(__('captacion.encargo.estados.'.$state))->body(__('captacion.encargo.queda.'.$state));
        ($fine ? $notice->success() : $notice->warning()->persistent())->send();
    }

    /** @return Collection<int, Service> the ones whose terms the company has set */
    private static function mandateServices(): Collection
    {
        return Service::agreeable(self::team())->orderBy('nombre')->get();
    }

    /** Somebody on file with that phone or e-mail. It is only pointed out: whether they are the owner of this home is for a person to say. */
    private function alike(): ?Party
    {
        $id = Communications::partyFor(self::team(), $this->on()->phone(), $this->on()->email());

        return $id === null ? null : Party::query()->where('team_id', self::team())->find($id);
    }

    /** @return array<int, string> who has calls and meetings; an opportunity can be given to anybody of the team */
    private static function closers(): array
    {
        return Closer::query()->where('team_id', self::team())->where('activo', true)->with('user')->get()->mapWithKeys(fn (Closer $c): array => [$c->user_id => (string) $c->user?->name])->sort()->all();
    }

    /** @return array<string, string> */
    private static function slots(int $userId, string $kind): array
    {
        $closer = Closer::query()->where('team_id', self::team())->where('user_id', $userId)->where('activo', true)->first();
        if ($closer === null || ! in_array($kind, Appointment::KINDS, true)) {
            return [];
        }
        try {
            $slots = Agenda::slots($closer, $kind);
        } catch (CaptureException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return [];
        }

        return collect($slots)->take(120)->mapWithKeys(fn (Carbon $at): array => [$at->toIso8601String() => $at->translatedFormat('l j M · H:i')])->all();
    }

    /** @return array<int, string> the approved answers to what owners say */
    private function answers(): array
    {
        return Text::query()->where('team_id', self::team())->where('etapa', 'objecion')->where('estado', 'aprobado')->orderBy('objecion')->get()->mapWithKeys(fn (Text $text): array => [$text->getKey() => $text->label()])->all();
    }
}
