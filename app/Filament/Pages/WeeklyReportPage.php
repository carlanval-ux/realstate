<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\WeeklyReport\WeeklyAgreement;
use App\WeeklyReport\WeeklyReport;
use App\WeeklyReport\WeeklyReports;
use App\WeeklyReport\WeeklySettings;
use App\WeeklyReport\WeeklyUpdate;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * «Informe semanal de socios», the panel every partner sees (no fixed coordinator), one week at a time, in three views:
 * «Envíos» (Tuesday: who sent, remind, ask for clarifications), «Informe» (generate, edit, PDF, send; follow-up of
 * last week's agreements) and «Acuerdos del jueves» (what, who, by when: they show up in next week's report).
 */
final class WeeklyReportPage extends Page implements HasTable
{
    use InteractsWithTable;

    public const VIEWS = ['envios', 'informe', 'acuerdos'];

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?string $slug = 'informe-semanal';

    protected static ?int $navigationSort = 31;

    #[Url]
    public string $semana = '';

    #[Url]
    public string $vista = 'envios';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return WeeklyReports::canCoordinate(auth()->user(), Filament::getTenant()?->getKey());
    }

    public static function getNavigationLabel(): string
    {
        return __('informe.menu.coordinador');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_groups.organisation');
    }

    public function getTitle(): string
    {
        return __('informe.coord.titulo', ['semana' => WeeklyReports::date($this->semana)]);
    }

    public function getSubheading(): ?string
    {
        $s = WeeklySettings::forTeam($this->teamId());
        if ($s->partnerList() === []) {
            return __('informe.coord.sin_socios');
        }
        $deadline = WeeklyReports::deadline($s, CarbonImmutable::parse($this->semana));
        $report = $this->report();

        return __('informe.coord.plazo', ['dia' => WeeklyReports::day($deadline), 'hora' => $deadline->format('H:i')]).' · '
            .($report?->sent_at ? __('informe.coord.informe_enviado', ['fecha' => $report->sent_at->timezone(WeeklyReports::TZ)->format('d/m/Y H:i')])
                : ($report ? __('informe.coord.informe_borrador') : __('informe.coord.informe_sin')));
    }

    public function mount(): void
    {
        $this->semana = rescue(fn () => WeeklyReports::week($this->semana ?: null)->toDateString(), fn () => WeeklyReports::week()->toDateString(), report: false);
        $this->vista = in_array($this->vista, self::VIEWS, true) ? $this->vista : 'envios';
        WeeklyReports::ensureRows($this->teamId(), $this->semana);
        $this->fillForm();
    }

    private function fillForm(?array $draft = null): void
    {
        $report = $this->report();
        $this->form->fill([
            'summary' => $draft['summary'] ?? $report?->summary,
            'body' => $draft['body'] ?? $report?->body,
            'seguimiento' => WeeklyReports::agreementsToFollow($this->teamId(), $this->semana)->map(fn (WeeklyAgreement $a) => [
                'id' => $a->id, 'status' => $a->status,
                'label' => $a->what.' — '.($a->user?->name ?? '—').($a->due_on ? ' — '.__('informe.texto.para', ['fecha' => $a->due_on->format('d/m/Y')]) : ''),
            ])->all(),
            'acuerdos' => WeeklyAgreement::query()->where('team_id', $this->teamId())->where('week', $this->semana)->orderBy('id')->get()
                ->map(fn (WeeklyAgreement $a) => ['id' => $a->id, 'what' => $a->what, 'user_id' => $a->user_id, 'due_on' => $a->due_on?->toDateString()])->all(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $statuses = collect(WeeklyAgreement::STATUSES)->mapWithKeys(fn ($s) => [$s => __('informe.acuerdo.estado.'.$s)])->all();
        $informe = fn (): bool => $this->vista === 'informe';

        return $schema->statePath('data')->components([
            Section::make(__('informe.coord.resumen'))->description(__('informe.coord.resumen_ayuda'))->visible($informe)->schema([
                Textarea::make('summary')->hiddenLabel()->rows(14)->maxLength(20000)->required(),
            ]),
            Section::make(__('informe.coord.cuerpo'))->description(__('informe.coord.cuerpo_ayuda'))->visible($informe)->schema([
                Textarea::make('body')->hiddenLabel()->rows(28)->maxLength(60000)->required(),
            ]),
            Section::make(__('informe.coord.seguimiento'))->description(__('informe.coord.seguimiento_ayuda'))->visible($informe)->schema([
                Text::make(__('informe.texto.sin_acuerdos'))->visible(fn (Get $get): bool => blank($get('seguimiento'))),
                Repeater::make('seguimiento')->hiddenLabel()->addable(false)->deletable(false)->reorderable(false)->columns(3)->schema([
                    Hidden::make('id'), Hidden::make('label'),
                    Text::make(fn (Get $get) => (string) $get('label'))->columnSpan(2),
                    Select::make('status')->hiddenLabel()->options($statuses)->required()->selectablePlaceholder(false),
                ])->visible(fn (Get $get): bool => filled($get('seguimiento'))),
            ]),
            Section::make(__('informe.coord.acuerdos'))->description(__('informe.coord.acuerdos_ayuda'))->visible(fn (): bool => $this->vista === 'acuerdos')->schema([
                Repeater::make('acuerdos')->hiddenLabel()->columns(4)->defaultItems(0)->reorderable(false)->addActionLabel(__('informe.anadir'))->schema([
                    Hidden::make('id'),
                    TextInput::make('what')->label(__('informe.campo.acuerdo'))->required()->maxLength(500)->columnSpan(2),
                    Select::make('user_id')->label(__('informe.campo.quien'))->options(fn () => WeeklyReports::members($this->teamId()))->searchable(),
                    DatePicker::make('due_on')->label(__('informe.campo.para_cuando'))->native(false)->displayFormat('d/m/Y'),
                ]),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        if ($this->vista === 'envios') {
            return $schema->components([Text::make(__('informe.coord.envios_ayuda')), EmbeddedTable::make()]);
        }
        $actions = $this->vista === 'informe'
            ? [Action::make('save')->label(__('informe.coord.guardar'))->submit('save'), $this->generateAction(ai: true), $this->generateAction(ai: false), $this->sendAction()]
            : [Action::make('save')->label(__('informe.coord.guardar_acuerdos'))->submit('save')];

        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')->footer([Actions::make($actions)]),
        ]);
    }

    /**
     * Four controls that fit one line on a ~1024 px laptop: the view and the week as drop-downs (like the e-mail inbox's
     * «Más acciones»), «Descargar PDF», and «⋮» with «Mis novedades» and the settings.
     */
    protected function getHeaderActions(): array
    {
        $week = CarbonImmutable::parse($this->semana);
        $go = fn (string $semana, ?string $vista = null): string => self::getUrl(['semana' => $semana, 'vista' => $vista ?? $this->vista]);
        $views = [];
        foreach (self::VIEWS as $i => $view) {
            $views[] = Action::make('vista_'.$view)->label(($i + 1).'. '.__('informe.vista.'.$view))->url($go($this->semana, $view))
                ->icon($this->vista === $view ? 'heroicon-m-check' : null)->color($this->vista === $view ? 'primary' : 'gray');
        }
        $views[] = Action::make('historicos')->label((count(self::VIEWS) + 1).'. '.__('informe.historico.menu'))->url(WeeklyReportHistoryPage::getUrl())->color('gray');
        $current = (int) array_search($this->vista, self::VIEWS, true);

        return [
            ActionGroup::make($views)->label(($current + 1).'. '.__('informe.vista.'.$this->vista))->icon('heroicon-m-chevron-down')->iconPosition(IconPosition::After)->button(),
            ActionGroup::make([
                Action::make('anterior')->label(__('informe.coord.semana_anterior'))->icon('heroicon-m-chevron-left')->url($go($week->subWeek()->toDateString())),
                Action::make('siguiente')->label(__('informe.coord.semana_siguiente'))->icon('heroicon-m-chevron-right')->url($go($week->addWeek()->toDateString())),
                Action::make('esta_semana')->label(__('informe.coord.semana_actual'))->icon('heroicon-m-calendar')->url($go(WeeklyReports::week()->toDateString()))
                    ->visible(! $week->equalTo(WeeklyReports::week())),
                Action::make('elegir_semana')->label(__('informe.coord.elegir_semana'))->icon('heroicon-m-calendar-days')
                    ->modalHeading(__('informe.coord.elegir_semana'))->modalSubmitActionLabel(__('informe.coord.ir'))->modalWidth('sm')
                    ->schema([DatePicker::make('fecha')->label(__('informe.coord.fecha_semana'))->native(false)->displayFormat('d/m/Y')->default($this->semana)->required()])
                    ->action(fn (array $data) => $this->redirect($go(WeeklyReports::week((string) $data['fecha'])->toDateString()))),
            ])->label(__('informe.coord.cambiar_semana'))->icon('heroicon-m-calendar-days')->color('gray')->button(),
            self::pdfAction(fn (string $lang): StreamedResponse => $this->downloadPdf($lang)),
            ActionGroup::make([
                Action::make('mias')->label(__('informe.menu.socio'))->icon('heroicon-m-pencil-square')->url(WeeklyUpdateForm::getUrl(['semana' => $this->semana]))
                    ->visible(WeeklyReports::isPartner(auth()->user(), $this->teamId())),
                Action::make('ajustes')->label(__('informe.ajustes.titulo'))->icon('heroicon-m-cog-6-tooth')->url(WeeklyReportSettingsPage::getUrl())
                    ->visible(WeeklyReports::canConfigure(auth()->user(), $this->teamId())),
            ])->label(__('informe.coord.mas'))->tooltip(__('informe.coord.mas'))->color('gray'),
        ];
    }

    public function table(Table $table): Table
    {
        $teamId = $this->teamId();
        $deadline = WeeklyReports::deadline(WeeklySettings::forTeam($teamId), CarbonImmutable::parse($this->semana));

        return $table
            ->query(WeeklyUpdate::query()->with('user:id,name')->where('team_id', $teamId)->where('week', $this->semana))
            ->defaultSort('area')
            ->paginated(false)
            ->emptyStateHeading(__('informe.coord.sin_socios'))
            ->columns([   // narrow enough not to scroll sideways: the area under the name, secondary columns hidden until asked for
                TextColumn::make('user.name')->label(__('informe.campo.socio'))->description(fn (WeeklyUpdate $record) => $record->area)->wrap(),
                TextColumn::make('status')->label(__('informe.campo.estado'))->badge()
                    ->state(fn (WeeklyUpdate $record) => __('informe.estado.'.$record->status)
                        .($record->status === 'enviado' && $record->submitted_at?->gt($deadline) ? ' · '.__('informe.estado.fuera_plazo') : ''))
                    ->color(fn (WeeklyUpdate $record) => match ($record->status) {
                        'enviado' => 'success', 'borrador' => 'warning', default => 'gray'
                    }),
                TextColumn::make('submitted_at')->label(__('informe.campo.enviado'))->dateTime('d/m/Y H:i', WeeklyReports::TZ)->placeholder('—'),
                TextColumn::make('clarifications')->label(__('informe.campo.aclaraciones'))->wrap()
                    ->state(fn (WeeklyUpdate $record) => count((array) $record->clarifications) === 0 ? '—'
                        : __('informe.aclaracion.cuenta', ['n' => count((array) $record->clarifications), 'p' => $record->pendingClarifications()])),
                TextColumn::make('reminded_at')->label(__('informe.campo.recordado'))->dateTime('d/m/Y H:i', WeeklyReports::TZ)->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('whatsapp')->label(__('informe.campo.whatsapp_recibidos'))->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (WeeklyUpdate $record) => $record->whatsappMessages()->count() ?: '—'),
            ])
            ->headerActions([
                Action::make('recordar_todos')->label(__('informe.coord.recordar_todos'))->icon('heroicon-m-bell-alert')
                    ->requiresConfirmation()->modalDescription(__('informe.coord.recordar_todos_ayuda'))
                    ->action(fn () => $this->notifyResult(WeeklyReports::remind($teamId, $this->semana, by: auth()->user()))),
            ])
            ->recordActions([   // «Ver» as an icon, the rest in one «⋮» menu (as in the e-mail inbox): no sideways scrolling
                Action::make('ver')->label(__('informe.coord.ver'))->icon('heroicon-m-eye')->color('gray')->iconButton()->tooltip(__('informe.coord.ver'))
                    ->visible(fn (WeeklyUpdate $record) => $record->status !== 'pendiente' || $record->whatsappMessages()->isNotEmpty())
                    ->modalHeading(fn (WeeklyUpdate $record) => ($record->user?->name ?? '').' · '.($record->area ?? ''))
                    ->modalContent(fn (WeeklyUpdate $record) => new HtmlString('<div style="white-space:pre-wrap">'.e((! empty($record->chat['traducido'])
                        ? __('informe.coord.traducido', ['idioma' => __('informe.idiomas.'.WeeklySettings::forTeam($record->team_id)->language((int) $record->user_id))])."\n\n" : '')
                        .WeeklyUpdate::text((array) $record->content)
                        .collect((array) $record->clarifications)->map(fn ($c) => "\n\n".__('informe.aclaracion.titulo').' — '.($c['point'] ?? '')."\n".($c['question'] ?? '')
                            ."\n→ ".(filled($c['answer'] ?? null) ? $c['answer'] : __('informe.aclaracion.sin_respuesta')))->implode('')
                        .$record->whatsappMessages()->map(fn ($m) => "\n\n".__('informe.coord.whatsapp_recibido', ['fecha' => $m->sent_at?->timezone(WeeklyReports::TZ)->format('d/m/Y H:i')])
                            ."\n".$m->body)->implode('')).'</div>'))
                    ->modalSubmitAction(false)->modalCancelActionLabel(__('Close')),
                ActionGroup::make([
                    Action::make('recordar')->label(__('informe.coord.recordar'))->icon('heroicon-m-bell')->color('warning')
                        ->visible(fn (WeeklyUpdate $record) => $record->status !== 'enviado')
                        ->requiresConfirmation()->modalDescription(fn (WeeklyUpdate $record) => __('informe.coord.recordar_ayuda', ['nombre' => $record->user?->name]))
                        ->action(fn (WeeklyUpdate $record) => $this->notifyResult(WeeklyReports::remind($teamId, $this->semana, [(int) $record->user_id], auth()->user()))),
                    Action::make('aclaracion')->label(__('informe.coord.pedir_aclaracion'))->icon('heroicon-m-question-mark-circle')
                        ->modalHeading(fn (WeeklyUpdate $record) => __('informe.aclaracion.pedir_a', ['nombre' => $record->user?->name]))
                        ->modalDescription(__('informe.aclaracion.pedir_ayuda'))
                        ->schema(fn (WeeklyUpdate $record) => [
                            Select::make('point')->label(__('informe.aclaracion.punto'))->options($record->points())->required()->default('general'),
                            Textarea::make('question')->label(__('informe.aclaracion.pregunta'))->required()->rows(3)->maxLength(1000),
                        ])
                        ->action(fn (WeeklyUpdate $record, array $data) => $this->notifyResult([(int) $record->user_id => WeeklyReports::askClarification($record, (string) $data['point'], (string) $data['question'], auth()->user())])),
                ])->label(__('informe.coord.mas'))->tooltip(__('informe.coord.mas'))->color('gray'),
            ]);
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);
        $state = $this->form->getState();
        $teamId = $this->teamId();
        if ($this->vista === 'acuerdos') {
            $keep = [];
            foreach (array_values((array) ($state['acuerdos'] ?? [])) as $row) {
                $values = ['what' => trim((string) $row['what']), 'user_id' => filled($row['user_id'] ?? null) ? (int) $row['user_id'] : null, 'due_on' => $row['due_on'] ?? null];
                $a = filled($row['id'] ?? null) ? WeeklyAgreement::query()->where('team_id', $teamId)->where('week', $this->semana)->find($row['id']) : null;
                if ($a !== null) {
                    $a->update($values);
                } else {
                    $a = WeeklyAgreement::query()->create($values + ['team_id' => $teamId, 'week' => $this->semana, 'status' => 'pendiente']);
                }
                $keep[] = $a->id;
            }
            WeeklyAgreement::query()->where('team_id', $teamId)->where('week', $this->semana)->whereNotIn('id', $keep)->delete();
        } else {
            WeeklyReport::query()->updateOrCreate(['team_id' => $teamId, 'week' => $this->semana],
                ['summary' => trim((string) $state['summary']), 'body' => trim((string) $state['body']), 'created_by' => auth()->id()]);
            foreach ((array) ($state['seguimiento'] ?? []) as $row) {
                if (in_array($row['status'] ?? null, WeeklyAgreement::STATUSES, true)) {
                    WeeklyAgreement::query()->where('team_id', $teamId)->whereKey($row['id'] ?? 0)->update(['status' => $row['status']]);
                }
            }
        }
        $this->fillForm();
        Notification::make()->title(__('informe.coord.guardado'))->success()->send();
    }

    /** «Generar informe con IA» (falls back to the rules by itself) or «Generar sin IA» (the rules only). */
    private function generateAction(bool $ai): Action
    {
        // ponytail: browser confirm (wire:confirm), not a Filament modal: on this page (a table page that shows a form
        // in this view) footer-action modals are mounted but never drawn. Back to requiresConfirmation() once they are.
        return Action::make($ai ? 'generar_ia' : 'generar')->label(__($ai ? 'informe.coord.generar_ia' : 'informe.coord.generar'))
            ->icon($ai ? 'heroicon-m-sparkles' : 'heroicon-m-list-bullet')->color($ai ? 'primary' : 'gray')
            ->extraAttributes(fn (): array => filled($this->data['body'] ?? null) ? ['wire:confirm' => __('informe.coord.generar_ayuda')] : [])
            ->action(fn () => $this->generateDraft($ai));
    }

    /** Follow-up statuses chosen first are kept (the draft reads them); summary and body are replaced, then edited and saved as before. */
    public function generateDraft(bool $ai = true): void
    {
        abort_unless(self::canAccess(), 403);
        foreach ((array) ($this->data['seguimiento'] ?? []) as $row) {
            if (in_array($row['status'] ?? null, WeeklyAgreement::STATUSES, true)) {
                WeeklyAgreement::query()->where('team_id', $this->teamId())->whereKey($row['id'] ?? 0)->update(['status' => $row['status']]);
            }
        }
        $draft = $ai ? WeeklyReports::aiDraft($this->teamId(), $this->semana) : WeeklyReports::draft($this->teamId(), $this->semana) + ['ia' => false, 'motivo' => null];
        $this->fillForm($draft);
        $notice = Notification::make()->title(__($draft['ia'] ? 'informe.coord.generado_ia' : ($draft['motivo'] ? 'informe.coord.generado_sin_ia' : 'informe.coord.generado')));
        if ($draft['motivo'] !== null) {
            $notice->body(__('informe.coord.motivo.'.$draft['motivo']).' '.__('informe.coord.generado_ayuda'))->warning()->persistent()->send();
        } else {
            $notice->body(__('informe.coord.generado_ayuda'))->success()->send();
        }
    }

    public function sendToPartners(): void
    {
        $this->save();
        try {
            $this->notifyResult(WeeklyReports::sendReport($this->report(), auth()->user()));
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /**
     * «Descargar PDF» in the header (every view, and a past week in «Históricos»): Castellano by default; English or
     * Türkçe translated by the report's AI.
     *
     * @param  Closure(string): StreamedResponse  $download  the language → the file
     */
    public static function pdfAction(Closure $download): Action
    {
        return Action::make('pdf')->label(__('informe.coord.pdf'))->icon('heroicon-m-document-arrow-down')->color('gray')
            ->modalHeading(__('informe.coord.pdf'))->modalDescription(__('informe.pdf.ayuda'))->modalSubmitActionLabel(__('informe.coord.pdf'))
            ->schema([
                Select::make('idioma')->label(__('informe.pdf.idioma'))->options(fn (): array => self::pdfLanguages())->required()->selectablePlaceholder(false)->default('es'),
            ])
            ->action(fn (array $data): StreamedResponse => $download((string) $data['idioma']));
    }

    /** The report as a PDF attachment in $lang (unknown → castellano), built before answering: a failure is an error message, not a broken file. */
    public static function pdfResponse(WeeklyReport $report, string $lang): StreamedResponse
    {
        $lang = isset(WeeklySettings::LANGUAGES[$lang]) ? $lang : 'es';
        $pdf = WeeklyReports::pdf($report, $lang);

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, 'informe-semanal-'.substr((string) $report->week, 0, 10).'-'.$lang.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** @return array<string, string> the selector's languages; with no AI, English and Turkish say they come out in Spanish */
    public static function pdfLanguages(): array
    {
        $on = WeeklyReports::canTranslate();

        return collect(WeeklySettings::LANGUAGES)->map(fn (string $name, string $lang): string => $lang === 'es' || $on ? $name : __('informe.pdf.opcion_sin_ia', ['idioma' => $name]))->all();
    }

    /** Internal (the partners' data): only who sees the panel, downloaded as an attachment. Unsaved edits in «2. Informe» are saved first. */
    private function downloadPdf(string $lang): StreamedResponse
    {
        abort_unless(self::canAccess(), 403);
        if ($this->vista === 'informe' && filled($this->data['summary'] ?? null) && filled($this->data['body'] ?? null)) {
            $this->save();
        }
        $report = $this->report() ?? new WeeklyReport(['team_id' => $this->teamId(), 'week' => $this->semana] + WeeklyReports::draft($this->teamId(), $this->semana));

        return self::pdfResponse($report, $lang);
    }

    private function sendAction(): Action
    {
        return Action::make('enviar')->label(__('informe.coord.enviar'))->icon('heroicon-m-paper-airplane')->color('success')
            ->extraAttributes(fn (): array => ['wire:confirm' => __('informe.coord.enviar_ayuda', ['n' => count(WeeklySettings::forTeam($this->teamId())->partnerList())])])
            ->action(fn () => $this->sendToPartners());
    }

    /** @param array<int, array<string, string>> $results */
    private function notifyResult(array $results): void
    {
        $failed = collect($results)->flatten()->contains(fn ($v) => $v !== 'enviado');
        Notification::make()->title(__($failed ? 'informe.envio.con_avisos' : 'informe.envio.todo_ok'))
            ->body(nl2br(e(WeeklyReports::describe($results))))->{$failed ? 'warning' : 'success'}()->persistent($failed)->send();
    }

    private function report(): ?WeeklyReport
    {
        return WeeklyReport::query()->where('team_id', $this->teamId())->where('week', $this->semana)->first();
    }

    private function teamId(): int|string|null
    {
        return Filament::getTenant()?->getKey();
    }
}
