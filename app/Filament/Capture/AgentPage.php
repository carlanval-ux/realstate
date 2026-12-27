<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Ghl;
use App\Capture\Models\Text as CaptureText;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Agente de IA»: what GoHighLevel's agent is told, kept here with its versions, and what it still lacks before it may
 * talk to anybody. The texts are copied there by hand: it is a single agent, and its key has no permission to change it.
 */
final class AgentPage extends Page
{
    use InCapture;
    use SavesSettings;

    private const GROUP = 'equipo';

    private const NEEDS = [CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    private const KEYS = ['ia_instrucciones', 'ia_conocimiento', 'ia_aislamiento'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';

    protected static ?int $navigationSort = 21;

    protected static ?string $slug = 'agente';

    protected function toSettings(array $data): array
    {
        return array_map(fn (mixed $v): ?string => filled($v) ? trim((string) $v) : null, $data);
    }

    public function form(Schema $schema): Schema
    {
        $t = fn (string $key): string => __('captacion.agente.'.$key);

        return $schema->statePath('data')->disabled(self::locked())->components([
            Tabs::make($t('textos'))->tabs([
                Tab::make($t('instrucciones'))->icon('heroicon-m-chat-bubble-left-right')->schema([Text::make($t('textos_ayuda')), Textarea::make('ia_instrucciones')->label($t('instrucciones'))->hiddenLabel()->rows(16)->maxLength(12000)]),
                Tab::make($t('conocimiento'))->icon('heroicon-m-book-open')->schema([Textarea::make('ia_conocimiento')->label($t('conocimiento'))->hiddenLabel()->helperText($t('conocimiento_ayuda'))->rows(16)->maxLength(20000)]),
                Tab::make($t('prueba'))->icon('heroicon-m-shield-check')->schema([Text::make($t('aislamiento_ayuda')), Textarea::make('ia_aislamiento')->label($t('aislamiento'))->helperText($t('prueba_ayuda'))->rows(5)->minLength(20)->maxLength(2000)]),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Html::make(fn (): View => view('captacion::agente', ['steps' => self::steps()])),
            self::formBox(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('descargar')->label(__('captacion.agente.descargar'))->icon('heroicon-m-arrow-down-tray')->color('gray')->visible(fn (): bool => self::may(CaptureAccess::CONFIGURE) && filled(self::settings()->get('ia_instrucciones')))
                ->action(fn (): StreamedResponse => response()->streamDownload(function (): void {
                    echo self::package();
                }, 'agente-captacion.md', ['Content-Type' => 'text/markdown; charset=UTF-8'])),
        ];
    }

    /** @return list<array{0: string, 1: bool}> */
    private static function steps(): array
    {
        $settings = self::settings();
        $t = fn (string $key): string => __('captacion.agente.pasos.'.$key);

        return [
            [$t('instrucciones'), filled($settings->get('ia_instrucciones'))],
            [$t('conocimiento'), filled($settings->get('ia_conocimiento'))],
            [$t('ghl'), Ghl::missing($settings) === null && (bool) $settings->get('ghl')],
            [$t('agenda'), (bool) $settings->get('agenda_ghl')],
            [$t('aislamiento'), filled($settings->get('ia_aislamiento'))],
            [$t('encendido'), (bool) $settings->get('ia_ghl')],
        ];
    }

    /** Everything to be copied into GoHighLevel, in one file. Services and their conditions are left out: they are for the call. */
    private static function package(): string
    {
        $settings = self::settings();
        $parts = ['# '.__('captacion.agente.instrucciones'), (string) $settings->get('ia_instrucciones'), '# '.__('captacion.agente.conocimiento'), (string) $settings->get('ia_conocimiento')];
        foreach (CaptureText::query()->where('team_id', self::team())->where('etapa', 'objecion')->where('estado', 'aprobado')->orderBy('objecion')->get() as $text) {
            $parts[] = '## «'.$text->objecion."»\n\n".$text->cuerpo;
        }

        return implode("\n\n", array_filter($parts))."\n";
    }
}
