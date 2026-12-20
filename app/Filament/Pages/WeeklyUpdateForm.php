<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\WeeklyReport\WeeklyChat;
use App\WeeklyReport\WeeklyReports;
use App\WeeklyReport\WeeklySettings;
use App\WeeklyReport\WeeklyUpdate;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;

/**
 * «Mis novedades de la semana»: the partner's guided form (six steps 0–5 as drop-down sections with help and an example,
 * then a preview). Saved as a draft at any time; «Enviar» at the foot. Clarifications asked from the shared panel are answered on top.
 */
final class WeeklyUpdateForm extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-pencil-square';

    protected static ?string $slug = 'informe-semanal/mis-novedades';

    protected static ?int $navigationSort = 30;

    #[Url]
    public string $semana = '';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return WeeklyReports::isPartner(auth()->user(), Filament::getTenant()?->getKey());
    }

    public static function getNavigationLabel(): string
    {
        return __('informe.menu.socio');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_groups.organisation');
    }

    public function getTitle(): string
    {
        return __('informe.socio.titulo', ['semana' => WeeklyReports::date($this->semana)]);
    }

    public function getSubheading(): ?string
    {
        $u = $this->update();
        $deadline = WeeklyReports::deadline(WeeklySettings::forTeam($u->team_id), CarbonImmutable::parse($this->semana));

        return $u->status === 'enviado'
            ? __('informe.socio.enviado', ['fecha' => $u->submitted_at?->timezone(WeeklyReports::TZ)->format('d/m/Y H:i')])
            : __('informe.socio.plazo', ['dia' => WeeklyReports::day($deadline), 'hora' => $deadline->format('H:i')]);
    }

    public function mount(): void
    {
        $this->semana = rescue(fn () => WeeklyReports::week($this->semana ?: null)->toDateString(), fn () => WeeklyReports::week()->toDateString(), report: false);
        $u = $this->update();
        $content = (array) $u->content;
        $this->form->fill([
            'aclaraciones' => collect((array) $u->clarifications)->map(fn ($c) => ['point' => $c['point'] ?? '', 'question' => $c['question'] ?? '', 'answer' => $c['answer'] ?? null])->all(),
            'pendientes' => $content['pendientes'] ?? [],
            'previstos' => $content['previstos'] ?? [['texto' => null]],
            'en_curso' => $content['en_curso'] ?? [],
            'bloqueos' => $content['bloqueos'] ?? [],
            'decisiones' => $content['decisiones'] ?? [],
            'datos' => $content['datos'] ?? null,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $people = array_values(WeeklyReports::members(Filament::getTenant()?->getKey()));
        $saved = (array) $this->update()->content;
        // The steps as drop-down sections (no step bar scrolling sideways): the first and those already filled open.
        $step = fn (string $key, array $fields) => Section::make((array_search($key, WeeklyChat::STEPS, true)).'. '.__("informe.paso.{$key}.titulo"))
            ->description(__("informe.paso.{$key}.corto"))->collapsible()->collapsed($key !== 'pendientes' && blank($saved[$key] ?? null))->schema([
                Text::make(__("informe.paso.{$key}.ayuda")),
                Text::make(new HtmlString('<em>'.e(__('informe.ejemplo')).':</em> '.e(__("informe.paso.{$key}.ejemplo"))))->color('gray'),
                ...$fields,
            ]);
        $list = fn (string $name, array $fields, int $columns = 1) => Repeater::make($name)->hiddenLabel()->schema($fields)->columns($columns)->defaultItems(0)
            ->addActionLabel(__('informe.anadir'))->reorderable(false)->maxItems(30);

        return $schema->statePath('data')->components([
            Section::make(__('informe.aclaracion.pendientes'))->description(__('informe.aclaracion.pendientes_ayuda'))
                ->visible(fn (Get $get): bool => filled($get('aclaraciones')))
                ->schema([
                    Repeater::make('aclaraciones')->hiddenLabel()->addable(false)->deletable(false)->reorderable(false)->schema([
                        Hidden::make('point'), Hidden::make('question'),
                        Text::make(fn (Get $get) => new HtmlString('<strong>'.e((string) $get('point')).'</strong><br>'.e((string) $get('question')))),
                        Textarea::make('answer')->label(__('informe.aclaracion.respuesta'))->rows(2)->maxLength(2000),
                    ]),
                ]),
            $step('pendientes', [
                Text::make(fn () => new HtmlString('<strong>'.e(__('informe.paso.pendientes.tenias')).'</strong> '
                    .e(implode(' · ', WeeklyReports::previousPending(Filament::getTenant()?->getKey(), (int) auth()->id(), $this->semana)))))
                    ->visible(fn (): bool => WeeklyReports::previousPending(Filament::getTenant()?->getKey(), (int) auth()->id(), $this->semana) !== []),
                $list('pendientes', [TextInput::make('texto')->hiddenLabel()->maxLength(500)->live(onBlur: true)]),
            ]),
            $step('previstos', [$list('previstos', [TextInput::make('texto')->hiddenLabel()->maxLength(500)->live(onBlur: true)])]),
            $step('en_curso', [$list('en_curso', [
                TextInput::make('texto')->label(__('informe.campo.que'))->maxLength(500)->columnSpan(2)->live(onBlur: true),
                DatePicker::make('fecha')->label(__('informe.campo.fecha_prevista'))->native(false)->displayFormat('d/m/Y')->live(),
            ], 3)]),
            $step('bloqueos', [$list('bloqueos', [
                TextInput::make('que')->label(__('informe.campo.que_necesitas'))->maxLength(500)->columnSpan(2)->live(onBlur: true),
                TextInput::make('de_quien')->label(__('informe.campo.de_quien'))->datalist($people)->maxLength(120)->live(onBlur: true),
            ], 3)]),
            $step('decisiones', [$list('decisiones', [
                TextInput::make('tema')->label(__('informe.campo.tema'))->maxLength(300)->live(onBlur: true),
                Textarea::make('propuesta')->label(__('informe.campo.propuesta'))->rows(2)->maxLength(1000)->live(onBlur: true),
            ])]),
            $step('datos', [Textarea::make('datos')->hiddenLabel()->rows(4)->maxLength(3000)->live(onBlur: true)]),
            // Fields are live on blur, so the preview follows what is written without a step change to refresh it.
            Section::make(__('informe.paso.vista_previa.titulo'))->description(__('informe.paso.vista_previa.ayuda'))->schema([
                Text::make(fn (Get $get) => new HtmlString('<div style="white-space:pre-wrap">'.e(WeeklyUpdate::text(self::clean([
                    'pendientes' => $get('pendientes'), 'previstos' => $get('previstos'), 'hecho' => $this->update()->content['hecho'] ?? [], 'en_curso' => $get('en_curso'), 'bloqueos' => $get('bloqueos'), 'decisiones' => $get('decisiones'), 'datos' => $get('datos'),
                ]))).'</div>')),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('submit')->footer([Actions::make([
            Action::make('submit')->label(__('informe.socio.enviar'))->icon('heroicon-m-paper-airplane')->submit('submit'),
        ])])]);
    }

    protected function getHeaderActions(): array
    {
        $teamId = Filament::getTenant()?->getKey();

        return [
            Action::make('draft')->label(__('informe.socio.borrador'))->icon('heroicon-m-bookmark')->color('gray')
                ->visible(fn (): bool => $this->update()->status !== 'enviado')->action(fn () => $this->saveDraft()),
            Action::make('coordination')->label(__('informe.menu.coordinador'))->color('gray')
                ->visible(fn (): bool => WeeklyReports::canCoordinate(auth()->user(), $teamId))
                ->url(fn (): string => WeeklyReportPage::getUrl(['semana' => $this->semana])),
        ];
    }

    public function saveDraft(): void
    {
        $this->store($this->form->getRawState(), 'borrador');
        Notification::make()->title(__('informe.socio.borrador_ok'))->success()->send();
    }

    public function submit(): void
    {
        $state = $this->form->getState();
        if (WeeklyUpdate::isEmpty(self::clean($state))) {
            Notification::make()->title(__('informe.socio.vacio'))->warning()->send();

            return;
        }
        $this->store($state, 'enviado');
        Notification::make()->title(__('informe.socio.enviado_ok'))->success()->send();
    }

    /** @param array<string, mixed> $state */
    private function store(array $state, string $status): void
    {
        abort_unless(self::canAccess(), 403);
        $u = $this->update();
        $answers = array_values((array) ($state['aclaraciones'] ?? []));
        $clarifications = array_values((array) $u->clarifications);
        foreach ($clarifications as $i => $c) {
            $answer = trim((string) ($answers[$i]['answer'] ?? ''));
            if ($answer !== '' && $answer !== ($c['answer'] ?? null)) {
                $clarifications[$i] = ['answer' => $answer, 'answered_at' => now()->toIso8601String()] + $c;
            }
        }
        $state['hecho'] = $u->content['hecho'] ?? [];   // updates before 1/12/2026: the form no longer edits it, but keeps it
        $u->fill([
            'content' => self::clean($state), 'clarifications' => $clarifications ?: null,
            'status' => $u->status === 'enviado' ? 'enviado' : $status,
            'area' => WeeklySettings::forTeam($u->team_id)->partner((int) auth()->id())['area'] ?? $u->area,
        ]);
        if ($status === 'enviado') {
            $u->submitted_at = now();
        }
        $u->save();
    }

    private function update(): WeeklyUpdate
    {
        return WeeklyUpdate::query()->firstOrNew(['team_id' => Filament::getTenant()?->getKey(), 'week' => $this->semana, 'user_id' => auth()->id()], ['status' => 'pendiente']);
    }

    /**
     * Drops empty rows; lists keep their order.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function clean(array $state): array
    {
        $rows = fn ($items, string $main, array $keys) => array_values(array_filter(array_map(
            fn ($i) => array_map(fn ($v) => is_string($v) ? trim($v) : $v, array_intersect_key((array) $i, array_flip($keys))), (array) $items),
            fn ($i) => filled($i[$main] ?? null)));

        return [
            'pendientes' => $rows($state['pendientes'] ?? [], 'texto', ['texto']),
            'previstos' => $rows($state['previstos'] ?? [], 'texto', ['texto']),
            'hecho' => $rows($state['hecho'] ?? [], 'texto', ['texto']),
            'en_curso' => $rows($state['en_curso'] ?? [], 'texto', ['texto', 'fecha']),
            'bloqueos' => $rows($state['bloqueos'] ?? [], 'que', ['que', 'de_quien']),
            'decisiones' => $rows($state['decisiones'] ?? [], 'tema', ['tema', 'propuesta']),
            'datos' => filled($state['datos'] ?? null) ? trim((string) $state['datos']) : null,
        ];
    }
}
