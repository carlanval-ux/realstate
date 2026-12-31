<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\Campaigns;
use App\Capture\CaptureAccess;
use App\Capture\CaptureException;
use App\Capture\Ghl;
use App\Capture\Models\Event;
use App\Capture\Models\Settings;
use App\Capture\PrivateSetup;
use App\Capture\SalesDocument;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** «Configuración»: what is on, the way from simulating to doing it for real, the services and the log of everything. */
final class SettingsPage extends Page implements HasTable
{
    use InCapture;
    use InteractsWithTable;
    use SavesSettings;

    private const GROUP = 'equipo';

    private const NEEDS = [CaptureAccess::CONFIGURE];

    private const KEYS = [...Settings::SWITCHES, 'historico_dias', 'criterio_contacto', 'privacidad_url', 'pie_inicial', 'web', 'coste_otros', 'llamada_min', 'video_min', 'telefono_llamada', 'recordatorios', 'avisos_comercial', 'avisos_resultado', 'plazos', 'dudas_dias', 'secuencias', 'firma_dias', 'documento_propuestas', 'ia_respuestas', 'ia_max_mes'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?int $navigationSort = 23;

    protected static ?string $slug = 'configuracion';

    protected function toSettings(array $data): array
    {
        $whole = ['historico_dias', 'llamada_min', 'video_min', 'dudas_dias', 'firma_dias', 'ia_max_mes'];
        $hours = fn (string $key): array => collect($data[$key] ?? [])->map(intval(...))->filter(fn (int $h): bool => $h > 0 && $h <= 168)->unique()->sortDesc()->values()->all();

        return [...$data, ...array_map(intval(...), array_intersect_key($data, array_flip($whole))), 'coste_otros' => round((float) $data['coste_otros'], 2), 'plazos' => array_map(intval(...), array_intersect_key($data['plazos'], Settings::DEFAULTS['plazos'])),
            'recordatorios' => $hours('recordatorios'), 'avisos_comercial' => $hours('avisos_comercial'), 'avisos_resultado' => array_reverse($hours('avisos_resultado')),
            'secuencias' => collect(Settings::DEFAULTS['secuencias'])->map(fn (array $steps, string $which): array => collect($steps)->map(fn (int $days, string $stage): ?int => filled($data['secuencias'][$which][$stage] ?? null) ? (int) $data['secuencias'][$which][$stage] : null)->all())->all()];
    }

    public function form(Schema $schema): Schema
    {
        $t = fn (string $key): string => __('captacion.configuracion.'.$key);
        // Each one says why it cannot be turned on yet.
        $needs = fn (Closure $missing): Closure => fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($missing): void {
            if ($value && ($why = $missing(self::settings())) !== null) {
                $fail(Event::why($why));
            }
        };

        return $schema->statePath('data')->columns(['default' => 1, 'xl' => 2])->components([
            Section::make($t('partes'))->description($t('partes_ayuda'))->compact()->columnSpanFull()->columns(['default' => 1, 'md' => 2, 'xl' => 3])->schema([
                Toggle::make('analisis')->label($t('analisis'))->helperText($t('analisis_ayuda')),
                Toggle::make('comunicacion')->label($t('comunicacion'))->helperText($t('comunicacion_ayuda')),
                Toggle::make('ghl')->label($t('ghl'))->helperText($t('ghl_ayuda'))->rule($needs(Ghl::missing(...))),
                Toggle::make('agenda_ghl')->label($t('agenda_ghl'))->helperText($t('agenda_ghl_ayuda'))->rule($needs(fn (): ?string => $this->data['ghl'] ?? false ? null : 'ghl_apagado')),
                Toggle::make('ia_ghl')->label($t('ia_ghl'))->helperText($t('ia_ghl_ayuda'))->rule($needs(fn (Settings $s): ?string => match (true) {
                    ! ($this->data['ghl'] ?? false) => 'ghl_apagado',
                    // Without its calendars it would offer hours that are already taken here.
                    ! ($this->data['agenda_ghl'] ?? false) => 'agenda_ghl_apagada',
                    blank($s->get('ia_aislamiento')) => 'ia_sin_aislar',
                    default => null,
                })),
                TextInput::make('ia_max_mes')->label($t('ia_max_mes'))->helperText($t('ia_max_ayuda'))->integer()->minValue(0)->maxValue(5000)->required(),
            ]),
            Section::make($t('primer_mensaje'))->description($t('primer_mensaje_ayuda'))->compact()->schema([
                TextInput::make('privacidad_url')->label($t('privacidad_url'))->url()->startsWith(['https://'])->maxLength(300),
                TextInput::make('web')->label($t('web'))->url()->startsWith(['https://'])->maxLength(300)->required(),
                Textarea::make('pie_inicial')->label($t('pie_inicial'))->helperText($t('pie_inicial_ayuda'))->rows(3)->maxLength(600),
                Textarea::make('criterio_contacto')->label($t('criterio_contacto'))->helperText($t('criterio_contacto_ayuda'))->rows(3)->minLength(10)->maxLength(1000),
            ]),
            Section::make($t('citas'))->compact()->columns(['default' => 1, 'sm' => 2])->schema([
                TextInput::make('llamada_min')->label($t('llamada_min'))->integer()->minValue(5)->maxValue(120)->suffix('min')->required(),
                TextInput::make('video_min')->label($t('video_min'))->integer()->minValue(5)->maxValue(120)->suffix('min')->required(),
                TextInput::make('telefono_llamada')->label($t('telefono_llamada'))->helperText($t('telefono_llamada_ayuda'))->tel()->maxLength(20)->columnSpanFull(),
                TagsInput::make('recordatorios')->label($t('recordatorios'))->helperText($t('recordatorios_ayuda'))->nestedRecursiveRules(['integer', 'between:1,168'])->columnSpanFull(),
                TagsInput::make('avisos_comercial')->label($t('avisos_comercial'))->nestedRecursiveRules(['integer', 'between:1,168'])->columnSpanFull(),
                TagsInput::make('avisos_resultado')->label($t('avisos_resultado'))->helperText($t('avisos_resultado_ayuda'))->nestedRecursiveRules(['integer', 'between:1,168'])->columnSpanFull(),
            ]),
            Section::make($t('automatico'))->description($t('automatico_ayuda'))->compact()->columnSpanFull()->schema([
                Toggle::make('ia_respuestas')->label($t('ia_respuestas'))->helperText($t('ia_respuestas_ayuda')),
                Grid::make(['default' => 2, 'md' => 4, '2xl' => 7])->statePath('plazos')->columnSpanFull()
                    ->schema(array_map(fn (string $state): TextInput => TextInput::make($state)->label(__('captacion.estados.'.$state))->integer()->minValue(0)->maxValue(365)->suffix(mb_strtolower(__('captacion.campos.dias')))->required(), array_keys(Settings::DEFAULTS['plazos']))),
                TextInput::make('dudas_dias')->label($t('dudas_dias'))->helperText($t('dudas_ayuda'))->integer()->minValue(0)->maxValue(365)->required(),
            ]),
            Section::make($t('secuencias'))->description($t('secuencias_ayuda'))->compact()->columnSpanFull()->columns(['default' => 1, 'xl' => 2])->schema([
                ...array_map(fn (string $which): Fieldset => Fieldset::make($t('secuencia.'.$which))->statePath('secuencias.'.$which)->columns(['default' => 2, 'md' => 4])
                    ->schema(array_map(fn (string $stage): TextInput => TextInput::make($stage)->label(__('captacion.etapas.'.$stage))->integer()->minValue(0)->maxValue(60)->placeholder('—'), array_keys(Settings::DEFAULTS['secuencias'][$which]))), array_keys(Settings::DEFAULTS['secuencias'])),
                TextInput::make('firma_dias')->label($t('firma_dias'))->helperText($t('firma_dias_ayuda'))->integer()->minValue(1)->maxValue(60)->required(),
                FileUpload::make('documento_propuestas')->label($t('documento_propuestas'))->helperText($t('documento_propuestas_ayuda'))->disk(config('firma.disk'))->directory(SalesDocument::folder(self::team()))->visibility('private')
                    ->acceptedFileTypes(['application/pdf'])->maxSize(10 * 1024)->downloadable()->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => $file === self::settings()->get('documento_propuestas')),
            ]),
            Section::make($t('otros'))->compact()->columnSpanFull()->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('historico_dias')->label($t('historico_dias'))->helperText($t('historico_ayuda'))->integer()->minValue(0)->maxValue(90)->required(),
                TextInput::make('coste_otros')->label($t('coste_otros'))->helperText($t('coste_otros_ayuda'))->numeric()->minValue(0)->suffix('€')->required(),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        $t = fn (string $key): string => __('captacion.configuracion.'.$key);

        return $schema->components([
            self::banner(),
            SchemaView::make('filament-actions::components.modals'),
            Tabs::make('configuracion')->persistTabInQueryString('vista')->tabs([
                Tab::make($t('general'))->id('general')->icon('heroicon-m-adjustments-horizontal')->schema([self::formBox()]),
                Tab::make(__('captacion.servicios.titulo'))->id('servicios')->icon('heroicon-m-briefcase')->schema([Livewire::make(ServicesTable::class)->key('clarto-captacion-servicios')]),
                Tab::make($t('auditoria'))->id('auditoria')->icon('heroicon-m-clipboard-document-list')->schema([EmbeddedTable::make()]),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        $t = fn (string $key): string => __('captacion.configuracion.'.$key);

        return [
            Action::make('pasarAReal')->label($t('pasar_a_real'))->modalSubmitActionLabel($t('pasar_a_real'))->icon('heroicon-m-signal')->color('danger')->visible(fn (): bool => (bool) self::settings()->get('simulacion'))
                ->modalDescription($t('pasar_a_real_ayuda'))
                ->schema([
                    Checkbox::make('textos')->label($t('real.textos'))->accepted(), Checkbox::make('permisos')->label($t('real.permisos'))->accepted(),
                    Checkbox::make('numero')->label($t('real.numero'))->accepted(), Checkbox::make('propietario')->label($t('real.propietario'))->accepted(),
                ])
                ->action(function (): void {
                    self::attempt(function (): void {
                        if (! Campaigns::lineReady(self::team())) {
                            throw new CaptureException('linea_no_disponible');
                        }
                        self::settings()->put(['simulacion' => false]);
                    }, __('captacion.configuracion.es_real'));
                }),
            Action::make('volverASimular')->label($t('volver_a_simular'))->icon('heroicon-m-beaker')->color('gray')->requiresConfirmation()->visible(fn (): bool => ! self::settings()->get('simulacion'))
                ->action(fn () => self::attempt(fn () => self::settings()->put(['simulacion' => true]), __('captacion.configuracion.es_simulacion'))),
            Action::make('importar')->label($t('importar'))->modalSubmitActionLabel($t('importar'))->icon('heroicon-m-arrow-up-tray')->color('gray')->modalDescription($t('importar_ayuda'))
                ->schema([Textarea::make('json')->label($t('importar_texto'))->required()->rows(12)->maxLength(200000)])
                ->action(function (array $data): void {
                    $made = null;
                    if (self::attempt(function () use ($data, &$made): void {
                        $made = PrivateSetup::load(self::team(), (string) $data['json']);
                    })) {
                        Notification::make()->success()->title(__('captacion.configuracion.importado', $made))->persistent()->send();
                        $this->mount();
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $types = collect(Event::TYPES)->mapWithKeys(fn (string $s): array => [$s => __('captacion.eventos.'.$s)])->all();
        $state = fn (?string $s): ?string => $s === null ? null : (trans()->has('captacion.estados.'.$s) ? __('captacion.estados.'.$s) : (trans()->has('captacion.etapas.'.$s) ? __('captacion.etapas.'.$s) : $s));

        return $table
            ->heading(__('captacion.configuracion.auditoria'))->description(__('captacion.configuracion.auditoria_ayuda'))
            ->query(fn (): Builder => Event::query()->where('team_id', self::team())->with(['user', 'opportunity']))
            ->columns([
                TextColumn::make('created_at')->label(__('captacion.campos.cuando'))->dateTime('d/m/Y H:i:s', 'Europe/Madrid')->sortable(),
                TextColumn::make('tipo')->label(__('captacion.campos.que'))->badge()->formatStateUsing(fn (string $state): string => $types[$state] ?? $state)->color(fn (string $state): string => ['error' => 'danger', 'parada' => 'danger', 'bloqueo' => 'warning', 'envio' => 'success'][$state] ?? 'gray'),
                TextColumn::make('motivo')->label(__('captacion.campos.motivo'))->formatStateUsing(fn (string $state): string => Event::why($state))->placeholder('—')->wrap()->searchable()
                    ->description(fn (Event $record): ?string => implode(' → ', array_filter([$state($record->de), $state($record->a)])) ?: null),
                TextColumn::make('opportunity_id')->label(__('captacion.campos.referencia'))->formatStateUsing(fn (Event $record): ?string => $record->opportunity?->reference())->placeholder('—')->url(fn (Event $record): ?string => $record->opportunity_id === null ? null : OpportunityPage::getUrl(['oportunidad' => $record->opportunity_id])),
                TextColumn::make('user.name')->label(__('captacion.campos.quien'))->placeholder(__('captacion.campos.automatico')),
                TextColumn::make('config_version')->label(__('captacion.campos.version'))->prefix('v'),
            ])
            ->filters([SelectFilter::make('tipo')->label(__('captacion.campos.que'))->multiple()->options($types)])->deferFilters(false)
            ->defaultSort('id', 'desc')->paginated([10, 25, 50, 100])->defaultPaginationPageOption(10)->stackedOnMobile();
    }
}
