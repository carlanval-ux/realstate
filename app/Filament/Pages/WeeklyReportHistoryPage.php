<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\WeeklyReport\WeeklyAgreement;
use App\WeeklyReport\WeeklyHistory;
use App\WeeklyReport\WeeklyReport;
use App\WeeklyReport\WeeklyReports;
use App\WeeklyReport\WeeklyUpdate;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Informe semanal de socios» → «4. Históricos»: the past weeks of the company, read only (report, each partner's
 * update, Thursday agreements, PDF), with date and partner filters and a plain-language search (WeeklyHistory::ask()).
 * Who sees it: whoever sees the weekly report of that company (WeeklyReportPage::canAccess()); only that company's data.
 */
final class WeeklyReportHistoryPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    protected static ?string $slug = 'informe-semanal/historicos';

    protected static bool $shouldRegisterNavigation = false;   // reached from «Informe semanal de socios», the views drop-down

    /** One week open, read only (Y-m-d of its Monday); empty: the list and the search. */
    #[Url]
    public string $semana = '';

    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array{pregunta: string, respuesta: ?string, resultados: list<array<string, mixed>>, ia: bool, motivo: ?string}|null the last search */
    public ?array $busqueda = null;

    public static function canAccess(): bool
    {
        return WeeklyReportPage::canAccess();
    }

    public function getTitle(): string
    {
        return $this->semana !== '' ? __('informe.historico.titulo_semana', ['semana' => WeeklyReports::date($this->semana)]) : __('informe.historico.titulo');
    }

    public function getSubheading(): ?string
    {
        return $this->semana !== '' ? __('informe.historico.solo_lectura') : __('informe.historico.ayuda');
    }

    public function mount(): void
    {
        $this->semana = $this->semana === '' ? '' : rescue(fn () => WeeklyReports::week($this->semana)->toDateString(), '', report: false);
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextInput::make('pregunta')->label(__('informe.historico.pregunta'))->placeholder(__('informe.historico.pregunta_ejemplo'))
                ->helperText(__('informe.historico.pregunta_ayuda'))->required()->maxLength(300),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        if ($this->semana !== '') {
            return $schema->components($this->weekComponents());
        }

        return $schema->components([
            Section::make(__('informe.historico.buscador'))->schema([
                Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('search')
                    ->footer([Actions::make([Action::make('buscar')->label(__('informe.historico.buscar'))->icon('heroicon-m-magnifying-glass')->submit('search')])]),
                Text::make(fn (): HtmlString => $this->resultsHtml())->visible(fn (): bool => $this->busqueda !== null),
            ]),
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        if ($this->semana === '') {
            return [Action::make('volver_informe')->label(__('informe.menu.coordinador'))->icon('heroicon-m-arrow-left')->color('gray')->url(WeeklyReportPage::getUrl())];
        }

        return [
            Action::make('volver')->label(__('informe.historico.volver'))->icon('heroicon-m-arrow-left')->color('gray')->url(self::getUrl()),
            WeeklyReportPage::pdfAction(fn (string $lang): StreamedResponse => $this->downloadPdf($lang))->visible(fn (): bool => $this->report() !== null),
            Action::make('abrir')->label(__('informe.historico.abrir_en_informe'))->icon('heroicon-m-pencil-square')->color('gray')
                ->url(WeeklyReportPage::getUrl(['semana' => $this->semana, 'vista' => 'informe'])),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?array $filters): array => WeeklyHistory::weeks($this->teamId(), $filters['fechas']['desde'] ?? null, $filters['fechas']['hasta'] ?? null,
                filled($filters['socio']['value'] ?? null) ? (int) $filters['socio']['value'] : null))
            ->paginated(false)
            ->heading(__('informe.historico.semanas'))
            ->emptyStateHeading(__('informe.historico.vacio'))
            ->columns([
                TextColumn::make('week')->label(__('informe.historico.semana'))->formatStateUsing(fn (string $state): string => __('informe.historico.semana_del', ['semana' => WeeklyReports::date($state)])),
                TextColumn::make('estado')->label(__('informe.campo.estado'))->badge()
                    ->formatStateUsing(fn (string $state): string => __('informe.historico.estado.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        'enviado' => 'success', 'borrador' => 'warning', default => 'gray'
                    }),
                TextColumn::make('enviado')->label(__('informe.historico.enviado'))->placeholder('—'),
                TextColumn::make('socios')->label(__('informe.historico.aportaron'))->placeholder('—')->wrap(),
            ])
            ->filters([
                Filter::make('fechas')->schema([
                    DatePicker::make('desde')->label(__('informe.historico.desde'))->native(false)->displayFormat('d/m/Y'),
                    DatePicker::make('hasta')->label(__('informe.historico.hasta'))->native(false)->displayFormat('d/m/Y'),
                ]),
                SelectFilter::make('socio')->label(__('informe.campo.socio'))->options(fn (): array => WeeklyHistory::authors($this->teamId())),
            ])
            ->recordActions([
                Action::make('ver')->label(__('informe.historico.abrir'))->icon('heroicon-m-eye')->color('gray')
                    ->url(fn (array $record): string => self::getUrl(['semana' => $record['week']])),
            ]);
    }

    /** The search with AI (or without, by itself), over the same dates and partner as the list below. */
    public function search(): void
    {
        abort_unless(self::canAccess(), 403);
        $question = trim((string) $this->form->getState()['pregunta']);
        $filters = (array) $this->tableFilters;
        $this->busqueda = ['pregunta' => $question] + WeeklyHistory::ask($this->teamId(), $question, $filters['fechas']['desde'] ?? null, $filters['fechas']['hasta'] ?? null,
            filled($filters['socio']['value'] ?? null) ? (int) $filters['socio']['value'] : null);
    }

    private function resultsHtml(): HtmlString
    {
        $b = (array) $this->busqueda;
        $out = [];
        if (($b['resultados'] ?? []) === []) {
            return new HtmlString('<p>'.e(__('informe.historico.sin_resultados', ['pregunta' => $b['pregunta'] ?? ''])).'</p>');
        }
        if (filled($b['respuesta'] ?? null)) {
            $out[] = '<p><strong>'.e(__('informe.historico.respuesta_ia')).'</strong> '.e($b['respuesta']).'</p>';
        } elseif (filled($b['motivo'] ?? null)) {
            $out[] = '<p style="opacity:.8">'.e(__('informe.historico.motivo.'.$b['motivo'])).'</p>';
        }
        $out[] = '<ul style="list-style:none;padding:0;margin:0">';
        foreach ($b['resultados'] as $r) {
            $out[] = '<li style="margin-top:.75rem"><strong>['.e($r['ref']).'] '.e(__('informe.historico.semana_del', ['semana' => WeeklyReports::date($r['week'])]))
                .' · '.e($r['socio'] ?? __('informe.historico.origen.informe')).'</strong> <span style="opacity:.7">('.e(__('informe.historico.origen.'.$r['origen'])).' · '.e($r['apartado']).')</span><br>'
                .e($r['texto']).'<br><a style="text-decoration:underline" href="'.e(self::getUrl(['semana' => $r['week']])).'">'.e(__('informe.historico.abrir')).'</a></li>';
        }

        return new HtmlString(implode('', $out).'</ul>');
    }

    /** @return list<Component> the open week, read only: report, each partner's update, agreements */
    private function weekComponents(): array
    {
        $pre = fn (string $text): Text => Text::make(new HtmlString('<div style="white-space:pre-wrap">'.e($text).'</div>'));
        $report = $this->report();
        $updates = WeeklyUpdate::query()->with('user:id,name')->where('team_id', $this->teamId())->where('week', $this->semana)
            ->where('status', '!=', 'pendiente')->orderBy('area')->orderBy('id')->get();
        $agreements = WeeklyAgreement::query()->with('user:id,name')->where('team_id', $this->teamId())->where('week', $this->semana)->orderBy('id')->get();

        $partners = $updates->map(fn (WeeklyUpdate $u): Section => Section::make(($u->area ?: __('informe.texto.sin_area')).' — '.($u->user?->name ?? ''))
            ->description(__('informe.estado.'.$u->status).($u->submitted_at ? ' · '.$u->submitted_at->timezone(WeeklyReports::TZ)->format('d/m/Y H:i') : ''))
            ->collapsible()->schema([$pre(WeeklyUpdate::text((array) $u->content, withEmpty: false)
                .collect((array) $u->clarifications)->map(fn ($c) => "\n\n".__('informe.aclaracion.titulo').' — '.($c['point'] ?? '')."\n".($c['question'] ?? '')
                    ."\n→ ".(filled($c['answer'] ?? null) ? $c['answer'] : __('informe.aclaracion.sin_respuesta')))->implode(''))]))->all();

        return [
            Section::make(__('informe.historico.el_informe'))
                ->description($report === null ? null : ($report->sent_at ? __('informe.coord.informe_enviado', ['fecha' => $report->sent_at->timezone(WeeklyReports::TZ)->format('d/m/Y H:i')]) : __('informe.coord.informe_borrador')))
                ->schema([$report === null ? Text::make(__('informe.historico.sin_informe')) : $pre($report->fullText())]),
            Section::make(__('informe.historico.aportaciones'))->schema($partners === [] ? [Text::make(__('informe.historico.sin_aportaciones'))] : $partners),
            Section::make(__('informe.coord.acuerdos'))->schema([$agreements->isEmpty() ? Text::make(__('informe.historico.sin_acuerdos'))
                : $pre($agreements->map(fn (WeeklyAgreement $a): string => '- '.$a->what.' — '.($a->user?->name ?? '—')
                    .($a->due_on ? ' — '.__('informe.texto.para', ['fecha' => $a->due_on->format('d/m/Y')]) : '').' — '.__('informe.acuerdo.estado.'.$a->status))->implode("\n"))]),
        ];
    }

    /** The saved report only: a past week is never filled with an automatic draft here (that would write rows). */
    private function downloadPdf(string $lang): StreamedResponse
    {
        abort_unless(self::canAccess(), 403);
        $report = $this->report();
        abort_if($report === null, 404);

        return WeeklyReportPage::pdfResponse($report, $lang);
    }

    private function report(): ?WeeklyReport
    {
        return $this->semana === '' ? null : WeeklyReport::query()->where('team_id', $this->teamId())->where('week', $this->semana)->first();
    }

    private function teamId(): int
    {
        return (int) Filament::getTenant()?->getKey();   // canAccess() needs a company: 0 (none) is never reached
    }
}
