<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Ai\AiClient;
use App\Models\ProviderSettingEvent;
use App\Support\ProviderSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Platform settings → «Proveedores de servicios»: one tab per external provider (AI, WhatsApp, DocuSeal, SMS,
 * GoHighLevel, TARMIO, Factúralo, mail, Google, pisos.com) with its status, its keys and options, «Probar conexión»
 * and its log. Administrators only. The logic is App\Support\ProviderSettings (docs/clarto/proveedores.md).
 */
final class ServiceProviders extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static ?string $slug = 'proveedores';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('proveedores.titulo');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_groups.platform_settings');
    }

    public function getTitle(): string
    {
        return __('proveedores.titulo');
    }

    public function getSubheading(): ?string
    {
        return __('proveedores.subtitulo');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    /** URL of one tab, e.g. tabUrl('firma'). */
    public static function tabUrl(string $tab): string
    {
        return self::getUrl(['pestana' => $tab]);
    }

    public function mount(): void
    {
        $this->form->fill(ProviderSettings::formState());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Tabs::make('proveedores')->persistTabInQueryString('pestana')->tabs(
                array_map(fn (string $tab): Tab => $this->tab($tab), array_keys(ProviderSettings::FIELDS)),
            ),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedSchema::make('form')]);
    }

    private function tab(string $tab): Tab
    {
        $fields = [];
        foreach (ProviderSettings::fields($tab) as $name => $f) {
            $fields[] = $this->field($tab, $name, $f);
        }

        $extra = match ($tab) {
            'whatsapp' => [Html::make(fn (): HtmlString => new HtmlString('<p class="text-sm">'.e(__('proveedores.ayuda_pestana.whatsapp_linea')).' <a class="underline text-primary-600" href="'.e(WhatsAppSettings::getUrl()).'">'.e(__('proveedores.ayuda_pestana.whatsapp_enlace')).'</a></p>'))],
            default => [],
        };

        return Tab::make(__("proveedores.pestanas.{$tab}"))->id($tab)->statePath($tab)->schema([
            Callout::make(fn (): string => $this->statusHeading($tab))
                ->description(fn (): HtmlString => $this->statusBody($tab))
                ->status(fn (): string => $this->statusColor($tab)),
            ...$extra,
            Section::make(__('proveedores.ajustes'))->description(__("proveedores.ayuda_pestana.{$tab}"))->columns(2)->schema($fields),
            Actions::make($this->actions($tab))->key("acciones_{$tab}"),
            Section::make(__('proveedores.registro.titulo'))->collapsed()->schema([
                Html::make(fn (): HtmlString => $this->history($tab)),
            ]),
        ]);
    }

    /** @param array<string, mixed> $f */
    private function field(string $tab, string $name, array $f): Component
    {
        $label = ProviderSettings::label($tab, $name);
        $helpKey = "proveedores.ayuda.{$tab}.{$name}";
        $help = fn (): string => implode(' ', array_filter([
            __($helpKey) === $helpKey ? null : __($helpKey),
            __('proveedores.origen.'.ProviderSettings::source($tab, $name)),
            isset($f['env']) ? __('proveedores.variable', ['v' => $f['env']]) : null,
        ]));

        $component = match ($f['type']) {
            'secret' => TextInput::make($name)->password()->autocomplete('new-password')
                ->placeholder(fn (): string => ProviderSettings::mask($tab, $name))
                ->helperText(fn (): string => __('proveedores.clave_vacia').' '.$help()),
            'select' => Select::make($name)->selectablePlaceholder(false)
                ->options(collect($f['options'])->mapWithKeys(fn (string $o): array => [$o => ProviderSettings::optionLabel($o)])->all()),
            'toggle' => Toggle::make($name),
            'number' => TextInput::make($name)->numeric()->minValue(1),
            'url' => TextInput::make($name)->url(),
            default => TextInput::make($name),
        };
        if ($f['type'] !== 'secret') {
            $component->helperText($help);
        }
        if ($f['ai_models'] ?? false) {
            $component->datalist(fn (): array => array_keys(AiClient::freeModels()));
        }
        if (isset($f['visible'])) {
            [$dependsOn, $value] = $f['visible'];
            $component->visible(fn (Get $get): bool => $get($dependsOn) === $value);
        }
        if ($name === 'provider') {
            $component->live();
        }

        return $component->label($label);
    }

    /** @return list<Action> */
    private function actions(string $tab): array
    {
        $actions = [
            Action::make("guardar_{$tab}")->label(__('proveedores.guardar'))
                ->requiresConfirmation()->modalHidden(fn (): bool => ProviderSettings::switchChanges($tab, (array) ($this->data[$tab] ?? [])) === [])
                ->modalHeading(__('proveedores.confirmar.titulo'))
                ->modalDescription(fn (): string => __('proveedores.confirmar.texto').' '.implode(' · ', ProviderSettings::switchChanges($tab, (array) ($this->data[$tab] ?? []))))
                ->modalSubmitActionLabel(__('proveedores.confirmar.boton'))
                ->action(fn () => $this->saveTab($tab)),
        ];
        if (ProviderSettings::testable($tab)) {
            $actions[] = Action::make("probar_{$tab}")->label(__('proveedores.probar'))->icon('heroicon-m-signal')->color('gray')
                ->action(fn () => $this->testTab($tab));
        }
        if (ProviderSettings::restorable($tab)) {
            $actions[] = Action::make("restablecer_{$tab}")->label(__('proveedores.restablecer'))->icon('heroicon-m-arrow-uturn-left')->color('gray')
                ->requiresConfirmation()->modalDescription(__('proveedores.restablecer_texto'))
                ->action(fn () => $this->restoreTab($tab));
        }

        return $actions;
    }

    private function saveTab(string $tab): void
    {
        abort_unless(self::canAccess(), 403);
        $state = (array) ($this->form->getState()[$tab] ?? []);
        $changes = ProviderSettings::save($tab, $state, auth()->user()?->email);
        $this->refill();

        $changes === []
            ? Notification::make()->title(__('proveedores.sin_cambios'))->send()
            : Notification::make()->title(__('proveedores.guardado'))->body(implode("\n", $changes))->success()->send();
    }

    private function testTab(string $tab): void
    {
        abort_unless(self::canAccess(), 403);
        $result = ProviderSettings::test($tab, auth()->user()?->email);

        Notification::make()->title($result['ok'] ? __('proveedores.prueba.correcta') : __('proveedores.prueba.fallida'))
            ->body(implode("\n", $result['lines']))->{$result['ok'] ? 'success' : 'danger'}()->persistent()->send();
    }

    private function restoreTab(string $tab): void
    {
        abort_unless(self::canAccess(), 403);
        $count = ProviderSettings::restore($tab, auth()->user()?->email);
        $this->refill();

        Notification::make()->title(trans_choice('proveedores.registro.restablecidos', $count, ['n' => $count]))->success()->send();
    }

    /** Fills the form again: saved keys go back to empty (never shown), other fields show the value in use. */
    private function refill(): void
    {
        $this->form->fill(ProviderSettings::formState());
    }

    private function statusHeading(string $tab): string
    {
        $missing = ProviderSettings::status($tab)['missing'];

        return $missing === [] ? __('proveedores.estado.configurado') : __('proveedores.estado.incompleto');
    }

    private function statusColor(string $tab): string
    {
        $status = ProviderSettings::status($tab);

        return match (true) {
            $status['missing'] !== [] => 'warning',
            $status['test']?->ok === false => 'danger',
            default => 'success',
        };
    }

    private function statusBody(string $tab): HtmlString
    {
        $status = ProviderSettings::status($tab);
        $lines = [];
        if ($status['missing'] !== []) {
            $lines[] = __('proveedores.estado.falta', ['campos' => implode(', ', $status['missing'])]);
        }
        foreach ($status['mode'] as $mode) {
            $lines[] = $mode;
        }
        $lines[] = $status['test'] === null
            ? (ProviderSettings::testable($tab) ? __('proveedores.estado.sin_prueba') : __('proveedores.estado.sin_boton_prueba'))
            : __($status['test']->ok ? 'proveedores.estado.prueba_ok' : 'proveedores.estado.prueba_mal', $this->eventWhen($status['test']))
                .($status['test']->ok ? '' : ': '.strtok((string) $status['test']->detail, "\n"));
        if ($status['change'] !== null) {
            $lines[] = __('proveedores.estado.cambio', $this->eventWhen($status['change']));
        }

        return new HtmlString(implode('<br>', array_map('e', $lines)));
    }

    private function history(string $tab): HtmlString
    {
        $events = ProviderSettings::history($tab);
        if ($events->isEmpty()) {
            return new HtmlString('<p class="text-sm text-gray-500">'.e(__('proveedores.registro.vacio')).'</p>');
        }

        $rows = $events->map(fn (ProviderSettingEvent $e): string => '<li><span class="text-gray-500">'.e($e->created_at?->timezone(config('solicitudes.timezone', 'Europe/Madrid'))->format('d/m/Y H:i')).' · '.e($e->user ?? '—').'</span> — '
            .e(match ($e->action) {
                ProviderSettingEvent::TEST => ($e->ok ? '✔ ' : '✘ ').__('proveedores.registro.prueba').': '.strtok((string) $e->detail, "\n"),
                ProviderSettingEvent::RESTORE => __('proveedores.registro.restablecer').': '.$e->detail,
                default => ProviderSettings::label($tab, (string) $e->field).': '.$e->detail,
            }).'</li>');

        return new HtmlString('<ul class="text-sm space-y-1">'.$rows->implode('').'</ul>');
    }

    /** @return array{cuando: string, quien: string} */
    private function eventWhen(ProviderSettingEvent $event): array
    {
        return ['cuando' => (string) $event->created_at?->timezone(config('solicitudes.timezone', 'Europe/Madrid'))->format('d/m/Y H:i'), 'quien' => $event->user ?? '—'];
    }
}
