<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Clock;
use App\Capture\Closers;
use App\Capture\Models\Closer;
use App\Capture\Models\Opportunity;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** «Equipo comercial»: who closes, in which areas, first or as substitute, at what hours and with which calendar. */
final class TeamPage extends Page implements HasTable
{
    use InCapture;
    use InteractsWithTable;

    private const GROUP = 'equipo';

    private const NEEDS = [CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'equipo';

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key, array $r = []): string => __('captacion.equipo.'.$key, $r);
        $configure = fn (): bool => self::may(CaptureAccess::CONFIGURE);
        $save = fn (Closer $closer, array $data) => self::attempt(fn () => $closer->fill(self::clean($data))->save(), __('captacion.guardado'));

        return $table->stackedOnMobile()
            ->query(fn (): Builder => Closer::query()->where('team_id', self::team())->with('user')->select('clarto_captacion_closers.*')
                ->selectSub(Opportunity::query()->selectRaw('count(*)')->whereColumn('responsable_id', 'clarto_captacion_closers.user_id')->whereColumn('team_id', 'clarto_captacion_closers.team_id')->whereIn('estado', Closers::OPEN), 'carga'))
            ->columns([
                TextColumn::make('user.name')->label(__('captacion.campos.nombre'))->weight(FontWeight::Medium)->description(fn (Closer $record): ?string => $record->ausente_hasta !== null && $record->ausente_hasta->toDateString() >= now(Clock::TZ)->toDateString() ? $t('ausente', ['fecha' => $record->ausente_hasta->format('d/m/Y')]) : null),
                TextColumn::make('papel')->label($t('papel'))->badge()->formatStateUsing(fn (string $state): string => $t('papeles.'.$state))->color(fn (string $state): string => $state === 'principal' ? 'primary' : 'gray'),
                TextColumn::make('zonas')->label(__('captacion.campos.zonas'))->state(fn (Closer $record): string => blank($record->zonas) ? __('captacion.campos.todas') : implode(', ', array_intersect_key(self::areas(), array_flip($record->zonas))))->wrap(),
                TextColumn::make('carga')->label($t('carga'))->state(fn (Closer $record): string => $record->carga.' / '.$record->capacidad)->color(fn (Closer $record): string => $record->carga >= $record->capacidad ? 'danger' : 'gray'),
                TextColumn::make('calendario')->label($t('calendario'))->state(fn (Closer $record): string => filled($record->calendario_llamada) || filled($record->calendario_video) ? 'GoHighLevel' : 'Liberu')->description(fn (Closer $record): string => $t(blank($record->turnos) ? 'horario_general' : 'horario_propio')),
                TextColumn::make('activo')->label(__('captacion.campos.estado'))->badge()->formatStateUsing(fn (bool $state): string => $t($state ? 'activo' : 'inactivo'))->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->headerActions([
                Action::make('nuevo')->label($t('nuevo'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-user-plus')->visible($configure)->fillForm(['papel' => 'principal', 'capacidad' => 30, 'activo' => true])
                    ->schema([Select::make('user_id')->label($t('persona'))->required()->options(fn (): array => self::candidates())->helperText($t('persona_ayuda')), ...self::fields()])
                    ->action(function (array $data) use ($save): void {
                        abort_unless(isset(self::candidates()[(int) $data['user_id']]), 422);
                        $save(new Closer(['team_id' => self::team(), 'user_id' => (int) $data['user_id']]), $data);
                    }),
            ])
            ->recordActions([
                Action::make('editar')->label(__('captacion.editar'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-pencil-square')->visible($configure)
                    ->fillForm(fn (Closer $record): array => [...$record->only(['papel', 'zonas', 'capacidad', 'turnos', 'activo', 'enlace_video', 'ghl_user_id', 'calendario_llamada', 'calendario_video']), 'ausente_hasta' => $record->ausente_hasta?->toDateString()])
                    ->schema(self::fields())->action($save),
            ])
            ->emptyStateHeading($t('vacio'))->emptyStateDescription($t('vacio_ayuda'))->paginated(false);
    }

    /** @return array<int, string> people of the company who may carry opportunities and are not here yet */
    private static function candidates(): array
    {
        $taken = Closer::query()->where('team_id', self::team())->pluck('user_id')->all();

        return collect(Filament::getTenant()?->allUsers() ?? [])->filter(fn (User $user): bool => ! in_array($user->getKey(), $taken, true) && CaptureAccess::allows($user, self::team(), CaptureAccess::SALES))
            ->mapWithKeys(fn (User $user): array => [$user->getKey() => (string) $user->name])->sort()->all();
    }

    /** @return list<mixed> */
    private static function fields(): array
    {
        $t = fn (string $key): string => __('captacion.equipo.'.$key);

        return [
            Select::make('papel')->label($t('papel'))->options(collect(Closer::ROLES)->mapWithKeys(fn (string $r): array => [$r => $t('papeles.'.$r)])->all())->required()->selectablePlaceholder(false)->helperText($t('papel_ayuda')),
            Select::make('zonas')->label(__('captacion.campos.zonas'))->multiple()->options(fn (): array => self::areas())->placeholder(__('captacion.campos.todas')),
            TextInput::make('capacidad')->label($t('capacidad'))->helperText($t('capacidad_ayuda'))->integer()->minValue(1)->maxValue(500)->required(),
            DatePicker::make('ausente_hasta')->label($t('ausente_hasta'))->native(),
            TextInput::make('enlace_video')->label($t('enlace_video'))->helperText($t('enlace_video_ayuda'))->url()->startsWith(['https://'])->maxLength(500),
            Toggle::make('activo')->label($t('activo')),
            Repeater::make('turnos')->label($t('turnos'))->helperText($t('turnos_ayuda'))->defaultItems(0)->maxItems(21)->reorderable(false)->columns(3)->addActionLabel(__('captacion.campos.ventana_nueva'))
                ->schema([Select::make('dia')->label(__('captacion.campos.dia'))->options(self::weekdays())->required(), ...self::fromTo()]),
            Section::make('GoHighLevel')->description($t('ghl_ayuda'))->compact()->collapsed()->schema([
                TextInput::make('ghl_user_id')->label($t('ghl_usuario'))->regex('/^[A-Za-z0-9_-]{6,64}$/'),
                TextInput::make('calendario_llamada')->label($t('calendario_llamada'))->regex('/^[A-Za-z0-9_-]{6,64}$/'),
                TextInput::make('calendario_video')->label($t('calendario_video'))->regex('/^[A-Za-z0-9_-]{6,64}$/'),
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function clean(array $data): array
    {
        unset($data['user_id']);

        return [...$data, 'zonas' => array_values(array_intersect(self::numbers($data['zonas'] ?? []), array_keys(self::areas()))), 'turnos' => array_map(fn (array $turn): array => [...$turn, 'dia' => (int) $turn['dia']], self::windows($data['turnos'] ?? []))];
    }
}
