<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\WeeklyReport\VoiceNotes;
use App\WeeklyReport\WeeklyReports;
use App\WeeklyReport\WeeklySettings;
use App\WhatsApp\Phone;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * «Ajustes del informe semanal»: who the partners are (and their area and WhatsApp), who coordinates, and the
 * day and time of the Monday reminder. Company administrators only; nobody is a partner until set here.
 */
final class WeeklyReportSettingsPage extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $slug = 'informe-semanal/ajustes';

    protected static bool $shouldRegisterNavigation = false;   // reached from «Informe semanal de socios»

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return WeeklyReports::canConfigure(auth()->user(), Filament::getTenant()?->getKey());
    }

    public function getTitle(): string
    {
        return __('informe.ajustes.titulo');
    }

    public function mount(): void
    {
        $s = WeeklySettings::forTeam(Filament::getTenant()?->getKey());
        $this->form->fill([
            'enabled' => $s->enabled, 'reminder_day' => $s->reminder_day, 'reminder_time' => $s->reminder_time, 'deadline_time' => $s->deadline_time,
            'coordinator_id' => $s->coordinator_id, 'partners' => array_values($s->partnerList()),
            'whatsapp_agent' => $s->whatsapp_agent, 'whatsapp_ai' => $s->whatsapp_ai, 'whatsapp_voice' => $s->whatsapp_voice, 'whatsapp_only' => array_map('intval', (array) $s->whatsapp_only),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $x = fn (string $k): string => __('informe.ajustes.'.$k);
        $members = fn (): array => WeeklyReports::members(Filament::getTenant()?->getKey());
        $days = collect(range(1, 7))->mapWithKeys(fn (int $d) => [$d => now()->locale(app()->getLocale())->startOfWeek(1)->addDays($d - 1)->translatedFormat('l')])->all();

        return $schema->statePath('data')->components([
            Section::make($x('socios'))->description($x('socios_ayuda'))->schema([
                Repeater::make('partners')->hiddenLabel()->columns(4)->defaultItems(0)->reorderable(false)->addActionLabel($x('anadir_socio'))->schema([
                    Select::make('user_id')->label($x('usuario'))->options($members)->required()->searchable()->distinct(),
                    TextInput::make('area')->label($x('area'))->required()->maxLength(120)->placeholder($x('area_ejemplo')),
                    TextInput::make('whatsapp')->label($x('whatsapp'))->tel()->maxLength(30)->helperText($x('whatsapp_ayuda'))
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail): void {
                            if (filled($value) && Phone::e164((string) $value) === null) {
                                $fail(__('informe.ajustes.whatsapp_mal'));
                            }
                        }),
                    Select::make('idioma')->label($x('idioma'))->options(WeeklySettings::LANGUAGES)->placeholder($x('idioma_perfil'))->helperText($x('idioma_ayuda')),
                ]),
            ]),
            Section::make($x('coordinacion'))->schema([
                Select::make('coordinator_id')->label($x('coordinador'))->options($members)->searchable()->helperText($x('coordinador_ayuda')),
            ]),
            Section::make($x('calendario'))->description($x('calendario_ayuda'))->columns(3)->schema([
                Select::make('reminder_day')->label($x('dia'))->options($days)->required()->selectablePlaceholder(false),
                TimePicker::make('reminder_time')->label($x('hora'))->seconds(false)->required(),
                TimePicker::make('deadline_time')->label($x('limite'))->seconds(false)->required()->helperText($x('limite_ayuda')),
                Toggle::make('enabled')->label($x('automatico'))->helperText($x('automatico_ayuda'))->columnSpanFull(),
            ]),
            Section::make($x('whatsapp_seccion'))->description($x('whatsapp_seccion_ayuda'))->schema([
                Toggle::make('whatsapp_agent')->label($x('agente'))->helperText($x('agente_ayuda'))->live(),
                Toggle::make('whatsapp_ai')->label($x('ia'))->helperText($x('ia_ayuda'))->visible(fn (Get $get): bool => (bool) $get('whatsapp_agent')),
                Toggle::make('whatsapp_voice')->label($x('voz'))->helperText($x(VoiceNotes::available() ? 'voz_ayuda' : 'voz_sin_servicio'))
                    ->visible(fn (Get $get): bool => (bool) $get('whatsapp_agent')),
                Select::make('whatsapp_only')->label($x('solo'))->helperText($x('solo_ayuda'))->multiple()
                    ->options(fn (Get $get): array => collect((array) $get('partners'))->pluck('user_id')->filter()
                        ->mapWithKeys(fn ($id): array => [(int) $id => $members()[(int) $id] ?? '#'.$id])->all())
                    ->visible(fn (Get $get): bool => (bool) $get('whatsapp_agent')),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label(__('Save'))->submit('save')])]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('volver')->label(__('informe.menu.coordinador'))->color('gray')->url(WeeklyReportPage::getUrl())];
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);
        $teamId = Filament::getTenant()?->getKey();
        $data = $this->form->getState();
        $members = WeeklyReports::members($teamId);
        $partners = collect((array) $data['partners'])->filter(fn ($p) => isset($members[(int) ($p['user_id'] ?? 0)]))
            ->map(fn ($p) => ['user_id' => (int) $p['user_id'], 'area' => trim((string) $p['area']), 'whatsapp' => Phone::e164((string) ($p['whatsapp'] ?? '')),
                'idioma' => isset(WeeklySettings::LANGUAGES[$p['idioma'] ?? '']) ? (string) $p['idioma'] : null])
            ->unique('user_id')->values()->all();
        WeeklySettings::query()->updateOrCreate(['team_id' => $teamId], [
            'enabled' => (bool) $data['enabled'], 'reminder_day' => (int) $data['reminder_day'],
            'reminder_time' => substr((string) $data['reminder_time'], 0, 5), 'deadline_time' => substr((string) $data['deadline_time'], 0, 5),
            'coordinator_id' => isset($members[(int) ($data['coordinator_id'] ?? 0)]) ? (int) $data['coordinator_id'] : null,
            'partners' => $partners,
            'whatsapp_agent' => (bool) ($data['whatsapp_agent'] ?? false), 'whatsapp_ai' => (bool) ($data['whatsapp_agent'] ?? false) && (bool) ($data['whatsapp_ai'] ?? false),
            'whatsapp_voice' => (bool) ($data['whatsapp_agent'] ?? false) && (bool) ($data['whatsapp_voice'] ?? false),
            'whatsapp_only' => array_values(array_intersect(array_map('intval', (array) ($data['whatsapp_only'] ?? [])), array_column($partners, 'user_id'))),
        ]);
        Notification::make()->title(__('informe.ajustes.guardado'))->success()->send();
    }
}
