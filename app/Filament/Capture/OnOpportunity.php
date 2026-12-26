<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\Agenda;
use App\Capture\Campaigns;
use App\Capture\CaptureAccess;
use App\Capture\CaptureException;
use App\Capture\Clock;
use App\Capture\Closers;
use App\Capture\Funnel;
use App\Capture\Ingest;
use App\Capture\Models\Appointment;
use App\Capture\Models\Closer;
use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Service;
use App\Capture\Models\Text;
use App\Capture\Profiles;
use App\Capture\Sender;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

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
                Select::make('estado')->label(__('captacion.campos.estado'))->required()->live()
                    ->options(collect(Funnel::options($this->on($arguments)))->reject(fn (string $s): bool => $s === 'baja')->mapWithKeys(fn (string $s): array => [$s => __('captacion.estados.'.$s)])->all()),
                TextInput::make('honorarios')->label(__('captacion.campos.honorarios'))->helperText(__('captacion.campos.honorarios_ayuda'))->numeric()->minValue(0)->suffix('€')->visible(fn (Get $get): bool => $get('estado') === 'captado'),
                Textarea::make('motivo')->label(__('captacion.campos.motivo'))->required()->minLength(3)->maxLength(280)->rows(2),
            ])
            ->action(function (array $arguments, array $data): void {
                $on = $this->on($arguments);
                self::attempt(function () use ($on, $data): void {
                    Funnel::move($on, (string) $data['estado'], (string) $data['motivo'], byHand: true);
                    if (isset($data['honorarios'])) {
                        $on->forceFill(['honorarios' => $data['honorarios']])->save();
                    }
                }, __('captacion.acciones.movida'));
            });
    }

    public function permisoAction(): Action
    {
        return Action::make('permiso')->label(__('captacion.acciones.permiso'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-check-badge')->color('success')
            ->visible(fn (): bool => $this->on()->permiso_en === null && ! in_array($this->on()->estado, ['baja', 'descartado', 'captado'], true))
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

    public function bajaAction(): Action
    {
        return Action::make('baja')->label(__('captacion.acciones.baja'))->icon('heroicon-m-no-symbol')->color('danger')->requiresConfirmation()
            ->visible(fn (): bool => $this->on()->estado !== 'baja' && $this->on()->estado !== 'captado')
            ->modalDescription(__('captacion.acciones.baja_ayuda'))
            ->action(fn () => self::attempt(fn () => Funnel::move($this->on(), 'baja', 'baja_del_propietario'), __('captacion.acciones.baja_hecha')));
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
            ->schema([Select::make('user_id')->label(__('captacion.campos.responsable'))->required()->options(fn (): array => self::closers())->helperText(__('captacion.acciones.asignar_ayuda'))])
            ->action(fn (array $data) => self::attempt(function () use ($data): void {
                abort_unless(isset(self::closers()[(int) $data['user_id']]), 422);
                Closers::assign($this->on(), (int) $data['user_id']);
            }, __('captacion.acciones.asignada')));
    }

    public function datosAction(): Action
    {
        return Action::make('datos')->label(__('captacion.acciones.datos'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-pencil-square')->color('gray')
            ->fillForm(fn (): array => $this->on()->only(['servicio_id', 'honorarios', 'nota']))
            ->schema([
                Select::make('servicio_id')->label(__('captacion.campos.servicio'))->options(fn (): array => Service::query()->where('team_id', self::team())->where('activo', true)->orderBy('nombre')->pluck('nombre', 'id')->all())->helperText(__('captacion.campos.servicio_ayuda')),
                TextInput::make('honorarios')->label(__('captacion.campos.honorarios'))->numeric()->minValue(0)->suffix('€')->visible(fn (): bool => $this->on()->estado === 'captado'),
                Textarea::make('nota')->label(__('captacion.campos.nota'))->maxLength(2000)->rows(4),
            ])
            ->action(fn (array $data) => self::attempt(fn () => $this->on()->forceFill($data)->save(), __('captacion.guardado')));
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
            ->fillForm(fn (): array => ['user_id' => $this->on()->responsable_id, 'modalidad' => 'llamada'])
            ->schema([
                Select::make('user_id')->label(__('captacion.campos.responsable'))->required()->live()->options(fn (): array => self::closers())->afterStateUpdated(fn (Set $set) => $set('hueco', null)),
                ToggleButtons::make('modalidad')->label(__('captacion.campos.modalidad'))->inline()->required()->live()->options(collect(Appointment::KINDS)->mapWithKeys(fn (string $k): array => [$k => __('captacion.modalidades.'.$k)])->all())->afterStateUpdated(fn (Set $set) => $set('hueco', null)),
                Select::make('hueco')->label(__('captacion.citas.hueco'))->required()->searchable()->noSearchResultsMessage(__('captacion.citas.sin_huecos'))
                    ->options(fn (Get $get): array => self::slots((int) $get('user_id'), (string) $get('modalidad')))->helperText(__('captacion.citas.hueco_ayuda')),
                TextInput::make('enlace')->label(__('captacion.citas.enlace'))->url()->maxLength(500)->visible(fn (Get $get): bool => $get('modalidad') === 'videollamada'),
            ])
            ->action(fn (array $data) => self::attempt(fn () => Agenda::book($this->on(), (int) $data['user_id'], (string) $data['modalidad'], Carbon::parse((string) $data['hueco']), $data['enlace'] ?? null), __('captacion.citas.reservada')));
    }

    /** From an appointment of the list: held, not turned up or cancelled. */
    public function cerrarCitaAction(): Action
    {
        return Action::make('cerrarCita')->label(__('captacion.citas.resultado'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-flag')
            ->schema([
                Select::make('estado')->label(__('captacion.citas.resultado'))->required()->options(collect(['realizada', 'no_presentado', 'cancelada'])->mapWithKeys(fn (string $s): array => [$s => __('captacion.citas.estados.'.$s)])->all()),
                TextInput::make('motivo')->label(__('captacion.campos.motivo'))->required()->minLength(3)->maxLength(280),
            ])
            ->action(function (array $arguments, array $data): void {
                $appointment = Appointment::query()->where('team_id', self::team())->whereIn('opportunity_id', CaptureAccess::limit(Opportunity::query(), auth()->user(), self::team())->select('id'))->findOrFail($arguments['cita'] ?? 0);
                self::attempt(fn () => Agenda::close($appointment, (string) $data['estado'], (string) $data['motivo']), __('captacion.guardado'));
            });
    }

    /** @return array<int, string> */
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
