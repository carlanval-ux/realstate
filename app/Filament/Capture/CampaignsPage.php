<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\Campaigns;
use App\Capture\CaptureAccess;
use App\Capture\Clock;
use App\Capture\Models\Campaign;
use App\Capture\Models\Event;
use App\Capture\Models\Message;
use App\Capture\Models\Text;
use App\Capture\Profiles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;

/** «Campañas»: to whom, where, when and with one follow-up at most. One in use is paused before it is changed. */
final class CampaignsPage extends Page implements HasTable
{
    use InCapture;
    use InteractsWithTable;

    private const GROUP = 'mensaje';

    private const NEEDS = [CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-megaphone';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'campanas';

    public function content(Schema $schema): Schema
    {
        return $schema->components([self::banner(), EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('nueva')->label(__('captacion.campanas.nueva'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-plus')->visible(fn (): bool => self::may(CaptureAccess::CONFIGURE))
                ->fillForm(fn (): array => ['idioma' => 'es', ...collect(['dias', 'ventanas', 'seguimiento_dias'])->mapWithKeys(fn (string $k): array => [$k => self::settings()->get($k)])->all()])
                ->schema(self::fields())
                ->action(fn (array $data) => self::attempt(function () use ($data): void {
                    $campaign = Campaign::query()->create([...self::clean($data), 'team_id' => self::team()]);
                    Event::log(self::team(), 'campana', $campaign->nombre, to: 'borrador');
                }, __('captacion.campanas.creada'))),
        ];
    }

    public function table(Table $table): Table
    {
        $names = fn (string $key, array $values): string => collect($values)->map(fn ($v): string => __('captacion.'.$key.'.'.$v))->implode(', ');
        $configure = fn (): bool => self::may(CaptureAccess::CONFIGURE);

        return $table->stackedOnMobile()
            ->query(fn (): Builder => Campaign::query()->where('team_id', self::team())->withCount([
                'messages as enviados' => fn (Builder $q) => $q->whereIn('estado', Message::SENT)->where('etapa', 'inicial'), 'messages as simulados' => fn (Builder $q) => $q->where('estado', 'simulado'), 'messages as pendientes' => fn (Builder $q) => $q->where('estado', 'pendiente'),
            ]))
            ->columns([
                TextColumn::make('nombre')->label(__('captacion.campos.nombre'))->weight(FontWeight::Medium)->searchable()->wrap()->description(fn (Campaign $record): string => $names('perfiles', $record->perfiles)),
                TextColumn::make('estado')->label(__('captacion.campos.estado'))->badge()->formatStateUsing(fn (string $state): string => __('captacion.campanas.estados.'.$state))->color(fn (string $state): string => ['activa' => 'success', 'pausada' => 'warning'][$state] ?? 'gray')->sortable(),
                TextColumn::make('zonas')->label(__('captacion.campos.zonas'))->state(fn (Campaign $record): string => blank($record->zonas) ? __('captacion.campos.todas') : implode(', ', array_intersect_key(self::areas(), array_flip($record->zonas))))->wrap()->visibleFrom('xl'),
                TextColumn::make('horario')->label(__('captacion.campanas.horario'))->state(fn (Campaign $record): string => collect($record->ventanas)->map(fn (array $w): string => $w['desde'].'–'.$w['hasta'])->implode(' · '))
                    ->description(fn (Campaign $record): string => collect($record->dias)->map(fn ($d): string => mb_strtolower(mb_substr(self::weekdays()[(int) $d] ?? '', 0, 3)))->implode(', ')),
                TextColumn::make('envios')->label(__('captacion.campanas.envios'))->state(fn (Campaign $record): string => __('captacion.campanas.envios_de', ['enviados' => $record->enviados, 'simulados' => $record->simulados, 'pendientes' => $record->pendientes]))->wrap()->visibleFrom('lg'),
            ])
            ->filters([SelectFilter::make('estado')->label(__('captacion.campos.estado'))->multiple()->options(collect(Campaign::STATES)->mapWithKeys(fn (string $s): array => [$s => __('captacion.campanas.estados.'.$s)])->all())
                ->query(fn (Builder $query, array $data): Builder => filled($data['values'] ?? null) ? $query->whereIn('estado', $data['values']) : $query->where('estado', '!=', 'archivada'))])->deferFilters(false)
            ->recordActions([
                Action::make('activar')->label(__('captacion.campanas.activar'))->modalSubmitActionLabel(__('captacion.campanas.activar'))->icon('heroicon-m-play')->color('success')->visible(fn (Campaign $record): bool => $configure() && in_array($record->estado, ['borrador', 'pausada'], true))
                    ->modalHeading(__('captacion.campanas.activar'))->modalContent(fn (Campaign $record): View => self::rehearsal($record))
                    ->schema(fn (Campaign $record): array => Campaigns::missing($record) === [] ? [Checkbox::make('leido')->label(__('captacion.campanas.leido'))->accepted()] : [])
                    ->modalSubmitAction(fn (Action $action, Campaign $record): Action => $action->disabled(Campaigns::missing($record) !== []))
                    ->action(fn (Campaign $record) => self::attempt(fn () => Campaigns::activate($record), __('captacion.campanas.activada'))),
                Action::make('pausar')->label(__('captacion.campanas.pausar'))->icon('heroicon-m-pause')->color('warning')->requiresConfirmation()->modalDescription(__('captacion.campanas.pausar_ayuda'))
                    ->visible(fn (Campaign $record): bool => $record->estado === 'activa')
                    ->action(fn (Campaign $record) => self::attempt(fn () => Campaigns::halt($record, 'pausada'), __('captacion.campanas.pausada'))),
                Action::make('simular')->label(__('captacion.campanas.simular'))->icon('heroicon-m-beaker')->color('gray')->modalContent(fn (Campaign $record): View => self::rehearsal($record))->modalSubmitAction(false)->modalCancelActionLabel(__('captacion.cerrar')),
                ActionGroup::make([
                    Action::make('editar')->label(__('captacion.editar'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-pencil-square')->visible(fn (Campaign $record): bool => $configure() && in_array($record->estado, ['borrador', 'pausada'], true))
                        ->fillForm(fn (Campaign $record): array => $record->only(['nombre', 'perfiles', 'zonas', 'idioma', 'dias', 'ventanas', 'seguimiento_dias']))->schema(self::fields())
                        ->action(fn (Campaign $record, array $data) => self::attempt(function () use ($record, $data): void {
                            $record->fill(self::clean($data))->save();
                            Event::log(self::team(), 'campana', $record->nombre, from: $record->estado, to: $record->estado);
                        }, __('captacion.guardado'))),
                    Action::make('duplicar')->label(__('captacion.campanas.duplicar'))->icon('heroicon-m-document-duplicate')->visible($configure)
                        ->action(fn (Campaign $record) => self::attempt(fn () => Campaigns::copy($record), __('captacion.campanas.duplicada'))),
                    Action::make('archivar')->label(__('captacion.campanas.archivar'))->icon('heroicon-m-archive-box')->color('danger')->requiresConfirmation()->modalDescription(__('captacion.campanas.archivar_ayuda'))
                        ->visible(fn (Campaign $record): bool => $configure() && $record->estado !== 'archivada')
                        ->action(fn (Campaign $record) => self::attempt(fn () => Campaigns::halt($record, 'archivada'), __('captacion.campanas.archivada'))),
                ]),
            ])
            ->emptyStateHeading(__('captacion.campanas.vacio'))->emptyStateDescription(__('captacion.campanas.vacio_ayuda'))
            ->defaultSort('id', 'desc');
    }

    /** What is missing, whom it would write to and how each message would read. Nothing is sent. */
    private static function rehearsal(Campaign $campaign): View
    {
        $next = Clock::next(now(), $campaign->dias, $campaign->ventanas);

        return view('captacion::ensayo', ['missing' => Campaigns::missing($campaign), 'counts' => Campaigns::simulate($campaign), 'next' => $next === null ? null : $next->copy()->setTimezone(Clock::TZ)->translatedFormat('l j M, H:i'),
            'texts' => collect($campaign->perfiles)->mapWithKeys(fn (string $profile): array => [$profile => TextsPage::sample(Text::approved($campaign->team_id, 'inicial', $campaign->idioma, $profile, $campaign->getKey()))])->filter()->all()]);
    }

    /** @return list<mixed> */
    private static function fields(): array
    {
        return [
            TextInput::make('nombre')->label(__('captacion.campos.nombre'))->required()->maxLength(120),
            CheckboxList::make('perfiles')->label(__('captacion.campos.perfiles'))->options(array_diff_key(Profiles::names(), [Profiles::OPPOSED => 1]))->helperText(__('captacion.campanas.perfiles_ayuda'))->columns(['default' => 1, 'md' => 2])->required(),
            Select::make('zonas')->label(__('captacion.campos.zonas'))->multiple()->options(fn (): array => self::areas())->placeholder(__('captacion.campos.todas')),
            Select::make('idioma')->label(__('captacion.campos.idioma'))->options(TextsPage::languages())->required()->selectablePlaceholder(false),
            self::daysField(),
            self::hoursField(),
            TextInput::make('seguimiento_dias')->label(__('captacion.campos.seguimiento_dias'))->helperText(__('captacion.campos.seguimiento_ayuda'))->integer()->minValue(1)->maxValue(30),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function clean(array $data): array
    {
        return [...$data, 'perfiles' => array_values(array_diff(array_intersect($data['perfiles'], array_keys(Profiles::ALL)), [Profiles::OPPOSED])), 'zonas' => array_values(array_intersect(self::numbers($data['zonas'] ?? []), array_keys(self::areas()))),
            'dias' => self::numbers($data['dias']), 'ventanas' => self::windows($data['ventanas']), 'seguimiento_dias' => filled($data['seguimiento_dias'] ?? null) ? (int) $data['seguimiento_dias'] : null];
    }
}
