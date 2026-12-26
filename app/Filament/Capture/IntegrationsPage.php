<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Acquisition\GhlClient;
use App\Capture\CaptureAccess;
use App\Capture\Ghl;
use App\Capture\Models\Event;
use App\Capture\Models\Line;
use App\Casafari\Casafari;
use App\Casafari\Models\Lead;
use App\Casafari\Spending;
use App\Filament\Pages\ServiceProviders;
use App\Models\WhatsAppLine;
use App\WhatsApp\Waha;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Throwable;

/** «Integraciones»: CASAFARI (read only), the module's own WhatsApp number and GoHighLevel, each with its check. */
final class IntegrationsPage extends Page
{
    use InCapture;
    use SavesSettings {
        mount as private fillForm;
    }

    private const GROUP = 'equipo';

    private const NEEDS = [CaptureAccess::CONFIGURE];

    private const KEYS = ['ghl_pipeline', 'ghl_etapas', 'ghl_etiqueta'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static ?int $navigationSort = 22;

    protected static ?string $slug = 'integraciones';

    #[Locked]
    public ?string $qr = null;

    /** @var array<string, array{nombre: string, etapas: array<string, string>}> GoHighLevel's, once asked for */
    #[Locked]
    public array $pipelines = [];

    /** @var array<string, string> */
    #[Locked]
    public array $calendars = [];

    public function mount(): void
    {
        $this->fillForm();
        if ($this->line()->status !== 'SIN_CREAR') {
            $this->pollLine();
        }
    }

    private function line(): Line
    {
        return Line::forTeam(self::team());
    }

    /** On opening and every few seconds while it waits for the code to be scanned. */
    public function pollLine(): void
    {
        try {
            $line = $this->line()->refreshFromWaha();
            $this->qr = $line->status === 'SCAN_QR_CODE' ? (new Waha())->qr($line->session) : null;
        } catch (Throwable $e) {
            report($e);
            $this->qr = null;
        }
    }

    protected function toSettings(array $data): array
    {
        return [...$data, 'ghl_etapas' => array_filter($data['ghl_etapas'] ?? [], filled(...))];
    }

    public function form(Schema $schema): Schema
    {
        $t = fn (string $key): string => __('captacion.integraciones.ghl.'.$key);
        $pipelines = fn (): array => array_map(fn (array $p): string => $p['nombre'], $this->pipelines) + (filled($saved = self::settings()->get('ghl_pipeline')) ? [$saved => $saved] : []);
        $stages = function (): array {
            $saved = array_filter((array) self::settings()->get('ghl_etapas'));

            return ($this->pipelines[$this->data['ghl_pipeline'] ?? '']['etapas'] ?? []) + array_combine($saved, $saved);
        };

        return $schema->statePath('data')->components([
            Select::make('ghl_pipeline')->label($t('embudo'))->helperText($t('embudo_ayuda'))->options($pipelines)->live()
                ->afterStateUpdated(fn () => $this->data['ghl_etapas'] = $this->matchStages()),
            TextInput::make('ghl_etiqueta')->label($t('etiqueta'))->helperText($t('etiqueta_ayuda'))->required()->regex('/^[a-z0-9-]{3,40}$/'),
            Fieldset::make($t('fases'))->statePath('ghl_etapas')->columns(['default' => 1, 'md' => 3])
                ->schema(array_map(fn (string $state): Select => Select::make($state)->label(__('captacion.estados.'.$state))->options($stages)->placeholder('—'), Ghl::STAGES)),
        ]);
    }

    /** @return array<string, ?string> the stage called like each state, so that nobody has to pair them by hand */
    private function matchStages(): array
    {
        $named = array_flip(array_map(fn (string $name): string => Str::slug($name, '_'), $this->pipelines[$this->data['ghl_pipeline'] ?? '']['etapas'] ?? []));

        return collect(Ghl::STAGES)->mapWithKeys(fn (string $state): array => [$state => $named[$state] ?? $named[Str::slug(__('captacion.estados.'.$state, locale: 'es'), '_')] ?? null])->all();
    }

    public function content(Schema $schema): Schema
    {
        $t = fn (string $key, array $r = []): string => __('captacion.integraciones.'.$key, $r);
        $status = fn (): string => $this->line()->status;
        $ours = fn (): bool => Ghl::missing(self::settings()) !== 'ghl_de_otra_empresa';   // the key belongs to one company only

        return $schema->components([Tabs::make('integraciones')->persistTabInQueryString('vista')->tabs([
            Tab::make('WhatsApp')->id('whatsapp')->icon('heroicon-m-chat-bubble-left-right')->schema([
                Text::make($t('whatsapp.ayuda')),
                Callout::make(fn (): string => __('captacion.linea.suspendida_titulo'))->danger()->visible(fn (): bool => $this->line()->suspendida_en !== null)
                    ->description(fn (): string => Event::why($this->line()->suspendida_motivo).' '.$t('whatsapp.suspendida_ayuda')),
                Text::make(fn (): string => __('captacion.linea.estados.'.$status()))->badge()->color(fn (): string => ['WORKING' => 'success', 'SIN_CREAR' => 'gray', 'FAILED' => 'danger'][$status()] ?? 'warning'),
                Text::make(fn (): string => $t('whatsapp.numero', ['numero' => $this->line()->phone ?? '—', 'fecha' => self::moment($this->line()->status_at), 'fallos' => $this->line()->fallos])),
                Text::make($t('whatsapp.escanear'))->visible(fn (): bool => filled($this->qr)),
                Image::make(fn (): string => (string) $this->qr, $t('whatsapp.qr'))->visible(fn (): bool => filled($this->qr)),
                SchemaView::make('filament.whatsapp.poll')->visible(fn (): bool => in_array($status(), ['STARTING', 'SCAN_QR_CODE'], true)),
                Actions::make([
                    Action::make('vincular')->label($t('whatsapp.vincular'))->icon('heroicon-m-qr-code')->visible(fn (): bool => in_array($status(), ['SIN_CREAR', 'STOPPED', 'FAILED'], true))
                        ->requiresConfirmation()->modalDescription($t('whatsapp.vincular_ayuda'))->action(fn () => $this->lineAction(fn (Waha $w, Line $l) => $w->start($l->session, Line::EVENTS))),
                    Action::make('comprobar')->label($t('comprobar'))->icon('heroicon-m-arrow-path')->color('gray')->visible(fn (): bool => $status() !== 'SIN_CREAR')->action(fn () => $this->pollLine()),
                    Action::make('levantar')->label($t('whatsapp.levantar'))->icon('heroicon-m-play')->color('success')->requiresConfirmation()->modalDescription($t('whatsapp.levantar_ayuda'))
                        ->visible(fn (): bool => $this->line()->suspendida_en !== null && $status() === WhatsAppLine::WORKING)->action(function (): void {
                            if ($this->line()->sharesNumber()) {
                                Notification::make()->danger()->title(Event::why('numero_de_otra_linea'))->send();

                                return;
                            }
                            $this->line()->resume();
                        }),
                    Action::make('desvincular')->label($t('whatsapp.desvincular'))->icon('heroicon-m-power')->color('danger')->requiresConfirmation()->modalDescription($t('whatsapp.desvincular_ayuda'))
                        ->visible(fn (): bool => ! in_array($status(), ['SIN_CREAR', 'STOPPED'], true))->action(fn () => $this->lineAction(fn (Waha $w, Line $l) => $w->logout($l->session))),
                ]),
            ]),
            Tab::make('CASAFARI')->id('casafari')->icon('heroicon-m-magnifying-glass')->schema([
                Text::make($t('casafari.ayuda')),
                Text::make(fn (): string => $t(Casafari::configured() ? 'casafari.conectado' : 'casafari.sin_clave'))->badge()->color(fn (): string => Casafari::configured() ? 'success' : 'warning'),
                Text::make(fn (): string => $t('casafari.ultimo', ['n' => Lead::query()->where('team_id', self::team())->where('operacion', 'sale')->count(), 'fecha' => self::moment(Lead::query()->where('team_id', self::team())->latest('id')->first()?->created_at), 'gasto' => Spending::euros(Spending::spent('mensual'))])),
            ]),
            Tab::make('GoHighLevel')->id('ghl')->icon('heroicon-m-arrows-right-left')->schema([
                Text::make($t('ghl.ayuda')),
                Callout::make(fn (): string => Event::why(Ghl::missing(self::settings())))->warning()->visible(fn (): bool => Ghl::missing(self::settings()) !== null),
                Actions::make([
                    Action::make('leer')->label($t('ghl.leer'))->icon('heroicon-m-arrow-path')->color('gray')->visible($ours)->action(fn () => $this->askGhl()),
                    Action::make('clave')->label($t('ghl.clave'))->icon('heroicon-m-key')->color('gray')->visible(fn (): bool => ServiceProviders::canAccess())->url(fn (): string => ServiceProviders::getUrl()),
                ]),
                self::formBox()->visible($ours),
                Section::make($t('ghl.calendarios'))->compact()->visible(fn (): bool => $this->calendars !== [])->schema([Text::make(fn (): string => collect($this->calendars)->map(fn (string $name, string $id): string => $name.': '.$id)->implode(' · '))->copyable()]),
                Section::make($t('ghl.webhook'))->description($t('ghl.webhook_ayuda'))->compact()->collapsed()->schema([Text::make(fn (): string => route('ghl.captacion'))->copyable()]),
            ]),
        ])]);
    }

    /** Only reads: its pipelines and calendars, which also proves that the key works. */
    private function askGhl(): void
    {
        try {
            $where = '?locationId='.rawurlencode((string) config('ghl.location_id'));
            $ghl = new GhlClient();
            $this->pipelines = collect($ghl->get('/opportunities/pipelines'.$where)['pipelines'] ?? [])->mapWithKeys(fn (array $p): array => [(string) $p['id'] => ['nombre' => (string) $p['name'], 'etapas' => collect($p['stages'] ?? [])->mapWithKeys(fn (array $s): array => [(string) $s['id'] => (string) $s['name']])->all()]])
                ->reject(fn (array $p, string $id): bool => $id === config('ghl.pipeline_id'))->all();
            $this->calendars = collect(rescue(fn (): array => $ghl->get('/calendars/'.$where)['calendars'] ?? [], [], false))->mapWithKeys(fn (array $c): array => [(string) $c['id'] => (string) $c['name']])->all();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->danger()->title(Event::why('ghl_sin_respuesta'))->body(mb_strimwidth($e->getMessage(), 0, 200, '…'))->send();

            return;
        }
        Notification::make()->success()->title(__('captacion.integraciones.ghl.leido', ['embudos' => count($this->pipelines), 'calendarios' => count($this->calendars)]))->send();
    }

    /** @param callable(Waha, Line): void $work */
    private function lineAction(callable $work): void
    {
        try {
            $work(new Waha(), $this->line());
        } catch (Throwable $e) {
            report($e);
            Notification::make()->danger()->title(__('captacion.integraciones.whatsapp.no_responde'))->body(mb_strimwidth($e->getMessage(), 0, 200, '…'))->persistent()->send();
        }
        $this->pollLine();
    }
}
