<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Casafari\PrivateSellers;
use App\Filament\Intelligence\StudyReport;
use App\Intelligence\IntelligenceAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** «CASAFARI › Particulares»: homes their owners advertise, one by one, with who calls and what came of it. */
final class PrivateSellersPage extends Page implements HasTable
{
    use InCasafariMenu;
    use InteractsWithTable;

    private const TALKED = ['contactado', 'cita', 'captado'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-phone-arrow-up-right';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'inteligencia/casafari/particulares';

    public static function getNavigationLabel(): string
    {
        return __('casafari.particulares.menu');
    }

    public function getTitle(): string
    {
        return __('casafari.particulares.titulo');
    }

    public static function canAccess(): bool
    {
        return self::may(IntelligenceAccess::RADAR);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('zonas')->label(__('casafari.zonas.menu'))->icon('heroicon-m-map-pin')->color('gray')
                ->visible(fn (): bool => ZonesPage::canAccess())->url(fn (): string => ZonesPage::getUrl()),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->missingKey(),
            Callout::make(__('casafari.particulares.aviso_titulo'))->warning()->description(__('casafari.particulares.aviso')),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key, array $r = []): string => __('casafari.particulares.'.$key, $r);
        $team = Filament::getTenant()?->getKey();
        $staff = fn (): array => collect(Filament::getTenant()?->allUsers() ?? [])->sortBy('name')->mapWithKeys(fn ($u): array => [$u->getKey() => (string) $u->name])->all();
        $states = collect(Lead::STATES)->mapWithKeys(fn (string $s): array => [$s => __('casafari.estados.'.$s)])->all();

        return $table
            ->query(fn (): Builder => Lead::query()->where('team_id', $team)->with(['asignado', 'zone'])
                ->select('clarto_casafari_leads.*')
                ->selectRaw('(select count(*) from clarto_casafari_leads as otros where otros.team_id = clarto_casafari_leads.team_id and otros.telefono_hash = clarto_casafari_leads.telefono_hash) as mismo_telefono'))
            ->columns([
                TextColumn::make('visto_en')->label($t('visto'))->date('d/m/Y')->sortable(),
                TextColumn::make('titulo')->label($t('anuncio'))->wrap()->limit(90)->searchable()->placeholder($t('ver'))->weight(FontWeight::Medium)
                    ->url(fn (Lead $record): string => (string) $record->url, true)
                    ->description(fn (Lead $record): string => implode(' · ', array_filter([$record->portal, $record->zone?->nombre, __('casafari.operaciones.'.$record->operacion)]))),
                TextColumn::make('precio')->label($t('precio'))->formatStateUsing(fn ($state): string => StudyReport::euros($state))->placeholder('—')->sortable(),
                TextColumn::make('superficie')->label('m²')->numeric(0)->placeholder('—')->sortable(),
                TextColumn::make('dormitorios')->label($t('dormitorios'))->placeholder('—')->sortable(),
                TextColumn::make('telefono')->label($t('telefono'))->placeholder($t('sin_telefono'))->copyable()
                    ->url(fn (Lead $record): ?string => ($n = preg_replace('/[^\d+]/', '', (string) $record->telefono)) ? 'tel:'.$n : null)
                    ->description(fn (Lead $record): ?string => implode(' · ', array_filter([$record->nombre, $record->mismo_telefono > 1 ? $t('mismo_telefono', ['n' => $record->mismo_telefono]) : null])) ?: null),
                TextColumn::make('estado')->label($t('estado'))->badge()->formatStateUsing(fn (string $state): string => $states[$state] ?? $state)
                    ->color(fn (string $state): string => ['nuevo' => 'info', 'no_contesta' => 'warning', 'cita' => 'success', 'captado' => 'success', 'contactado' => 'primary'][$state] ?? 'gray')
                    ->description(fn (Lead $record): ?string => $record->contactado_en?->timezone('Europe/Madrid')->format('d/m/Y H:i')),
                TextColumn::make('asignado.name')->label($t('asignado'))->placeholder('—'),
                TextColumn::make('nota')->label($t('nota'))->wrap()->limit(80)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('estado')->label($t('estado'))->multiple()->options($states),
                SelectFilter::make('zone_id')->label($t('zona'))->options(fn (): array => Zone::query()->where('team_id', $team)->orderBy('nombre')->pluck('nombre', 'id')->all()),
                SelectFilter::make('operacion')->label($t('operacion'))->options(['sale' => __('casafari.operaciones.sale'), 'rent' => __('casafari.operaciones.rent')]),
                SelectFilter::make('asignado_id')->label($t('asignado'))->options($staff),
                TernaryFilter::make('con_telefono')->label($t('con_telefono'))
                    ->queries(true: fn (Builder $q) => $q->whereNotNull('telefono_hash'), false: fn (Builder $q) => $q->whereNull('telefono_hash')),
            ])
            ->recordActions([
                Action::make('llamada')->label($t('llamada'))->icon('heroicon-m-phone')
                    ->fillForm(fn (Lead $record): array => ['estado' => $record->estado === 'nuevo' ? null : $record->estado, 'asignado_id' => $record->asignado_id ?? auth()->id(),
                        'nota' => $record->nota, 'informado' => $record->informado_en !== null])
                    ->schema([
                        Select::make('estado')->label($t('estado'))->options(array_diff_key($states, ['nuevo' => true]))->required()->live(),
                        Checkbox::make('informado')->label($t('informado'))->helperText($t('informado_ayuda'))
                            ->visible(fn (Get $get): bool => in_array($get('estado'), self::TALKED, true))->accepted(),
                        Select::make('asignado_id')->label($t('asignado'))->options($staff),
                        Textarea::make('nota')->label($t('nota'))->maxLength(2000)->rows(3),
                    ])
                    ->action(function (Lead $record, array $data): void {
                        $record->forceFill([
                            'estado' => $data['estado'], 'asignado_id' => $data['asignado_id'] ?? null, 'nota' => $data['nota'] ?? null,
                            'contactado_en' => now(), 'contactado_por' => auth()->id(),
                            'informado_en' => $record->informado_en ?? (($data['informado'] ?? false) ? now() : null),
                        ])->save();
                        Notification::make()->success()->title(__('casafari.particulares.guardado'))->send();
                    }),
                ActionGroup::make([
                    Action::make('asignar')->label($t('asignar'))->icon('heroicon-m-user-plus')
                        ->fillForm(fn (Lead $record): array => ['asignado_id' => $record->asignado_id])
                        ->schema([Select::make('asignado_id')->label($t('asignado'))->options($staff)])
                        ->action(fn (Lead $record, array $data) => $record->forceFill(['asignado_id' => $data['asignado_id'] ?? null])->save()),
                    $this->paidAction('informe', 'anuncio', [Toggle::make('valoracion')->label(__('casafari.informes.con_valoracion'))->default(true)->live()],
                        fn (Lead $record): array => ['enlace' => (string) $record->url])->label($t('informe'))->icon('heroicon-m-document-chart-bar'),                    Action::make('oposicion')->label($t('oposicion'))->icon('heroicon-m-no-symbol')->color('danger')->requiresConfirmation()
                        ->modalDescription($t('oposicion_ayuda'))
                        ->action(function (Lead $record): void {
                            PrivateSellers::object($record);
                            Notification::make()->success()->title(__('casafari.particulares.oposicion_hecha'))->body(__('casafari.particulares.oposicion_avisar'))->persistent()->send();
                        }),
                ]),
            ])
            ->emptyStateHeading($t('vacio'))->emptyStateDescription($t('vacio_ayuda'))
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('visto_en')->orderByDesc('id'));
    }
}
