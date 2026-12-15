<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Http\Controllers\InboundMailAttachmentController;
use App\InboundMail\InboundMail;
use App\InboundMail\InboundMailAccess;
use App\InboundMail\InboundMailRule;
use App\InboundMail\InboundMails;
use App\InboundMail\MailSignature;
use App\InboundMail\RecipientSearch;
use App\InboundMail\ReplyRewriter;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Attributes\Url;
use Throwable;

/**
 * «Correo entrante»: what arrived at the company mailbox and where it went. Trays: «Pendiente de revisar» (staff
 * confirm or correct the suggestion; a correction becomes a sender/domain rule), «Entrada» (new enquiries by area,
 * suppliers, official notices: each with a TARMIO task), «Enrutados» (request replies, client timelines) and
 * «Archivo» (advertising and automatic messages), «Asignados a mí». Bodies and attachments only with «correo.contenido»,
 * or on messages assigned to oneself. «Responder» e-mails the sender; «Asignar» passes a message to a team member.
 */
final class InboundMailInbox extends Page implements HasTable
{
    use InteractsWithTable;

    /** «mios»: assigned to the signed-in user, whatever the status (the only tray of staff without «correo.ver»). */
    public const TRAYS = ['revisar' => ['revisar'], 'entrada' => ['entrada'], 'enrutado' => ['enrutado'], 'archivo' => ['archivado', 'atendido'], 'mios' => InboundMail::STATUSES,
        'papelera' => InboundMail::STATUSES];   // «Eliminar»: whatever the status, recoverable for InboundMails::TRASH_DAYS

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-envelope-open';

    protected static ?string $slug = 'correo-entrante';

    protected static ?int $navigationSort = 47;

    #[Url]
    public string $bandeja = 'revisar';

    public static function getNavigationLabel(): string
    {
        return __('correo.menu');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_groups.sales_lettings');
    }

    public function getTitle(): string
    {
        return __('correo.menu').' · '.__('correo.bandeja.'.$this->tray());
    }

    public static function canAccess(): bool
    {
        return InboundMailAccess::canOpen(auth()->user(), Filament::getTenant()?->getKey());
    }

    public static function getNavigationBadge(): ?string
    {
        $teamId = Filament::getTenant()?->getKey();
        $n = InboundMail::query()->where('team_id', $teamId)->whereIn('status', ['revisar', 'entrada'])->whereNull('archived_at')->whereNull('trashed_at')
            ->when(! InboundMailAccess::canView(auth()->user(), $teamId), fn ($q) => $q->where('assigned_to', auth()->id()))->count();

        return $n > 0 ? (string) $n : null;
    }

    protected function getHeaderActions(): array
    {
        $teamId = Filament::getTenant()?->getKey();
        $all = InboundMailAccess::canView(auth()->user(), $teamId);
        $actions = [self::composeAction($teamId)];
        foreach ($all ? array_keys(self::TRAYS) : ['mios'] as $tray) {
            $n = self::trayQuery($tray, $teamId)->whereIn('status', ['revisar', 'entrada'])->whereNull('archived_at')->count();
            $actions[] = Action::make('tray_'.$tray)->label(__('correo.bandeja.'.$tray).(in_array($tray, ['revisar', 'entrada', 'mios'], true) ? " ({$n})" : ''))
                ->color($this->tray() === $tray ? 'primary' : 'gray')->url(self::getUrl(['bandeja' => $tray]));
        }
        $actions[] = Action::make('refresh')->label(__('correo.accion.actualizar'))->icon('heroicon-m-arrow-path')->color('gray')
            ->action(function (): void {
                $r = InboundMails::poll(force: true);
                Notification::make()->title(__('correo.sondeo.'.$r['estado'], ['n' => $r['nuevos'] ?? 0, 'e' => $r['error'] ?? '']))
                    ->status(in_array($r['estado'], ['ok', 'en_curso'], true) ? 'success' : 'warning')->send();
            });
        $actions[] = self::signatureAction($teamId);
        if ($all) {
            $actions[] = Action::make('settings')->label(__('correo.ajustes.titulo'))->icon('heroicon-m-cog-6-tooth')->color('gray')->url(InboundMailSettingsPage::getUrl());
        }

        return $actions;
    }

    /** @return Builder<InboundMail> */
    private static function trayQuery(string $tray, int|string|null $teamId): Builder
    {
        return InboundMail::query()->where('team_id', $teamId)->whereIn('status', self::TRAYS[$tray])
            ->when($tray === 'mios', fn ($q) => $q->where('assigned_to', auth()->id()))
            ->when($tray === 'papelera', fn ($q) => $q->whereNotNull('trashed_at'), fn ($q) => $q->whereNull('trashed_at'));
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $teamId = Filament::getTenant()?->getKey();
        $all = InboundMailAccess::canView(auth()->user(), $teamId);
        $categories = collect(InboundMail::CATEGORIES)->mapWithKeys(fn (string $c) => [$c => __('correo.categoria.'.$c)])->all();
        $areas = collect(InboundMail::AREAS)->mapWithKeys(fn (string $a) => [$a => __('correo.area.'.$a)])->all();
        $inTrash = $this->tray() === 'papelera';
        $live = fn (InboundMail $record): bool => $record->trashed_at === null;   // what only applies outside the «Papelera»

        return $table
            ->query(self::trayQuery($this->tray(), $teamId)->with('assignee:id,name')->withCount('replies'))
            ->defaultSort('created_at', 'desc')->persistSortInSession()->paginated([25, 50, 100])
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)->filtersFormColumns(4)->deferFilters(false)
            ->emptyStateHeading(__('correo.vacio'))
            ->columns([
                TextColumn::make('created_at')->label(__('correo.campo.recibido'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable(),
                TextColumn::make('from_email')->label(__('correo.campo.de'))->state(fn (InboundMail $record) => $record->from_name ?: $record->from_email)
                    ->description(fn (InboundMail $record) => $record->from_name ? $record->from_email : null)->wrap()->searchable(['from_email', 'from_name'])
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderByRaw("lower(coalesce(nullif(from_name, ''), from_email)) ".($direction === 'asc' ? 'asc' : 'desc'))),
                TextColumn::make('subject')->label(__('correo.campo.asunto'))->limit(90)->wrap()->searchable()->sortable()
                    ->description(fn (InboundMail $record) => trim(($record->attachments ? '📎 '.count($record->attachments).'  ' : '')
                        .($record->replies_count > 0 ? '↩ '.trans_choice('correo.respondido', $record->replies_count, ['n' => $record->replies_count]) : '')) ?: null),
                TextColumn::make('assigned_to')->label(__('correo.campo.asignado'))->state(fn (InboundMail $record) => $record->assignee?->name ?? '—')
                    ->description(fn (InboundMail $record) => $record->assignment_note ? Str::limit($record->assignment_note, 60) : null)->wrap(),
                TextColumn::make('category')->label(__('correo.campo.categoria'))->badge()
                    ->state(fn (InboundMail $record) => $record->category ? $record->categoryLabel() : ($record->suggested_category ? __('correo.sugerido', ['c' => $record->categoryLabel($record->suggested_category)]) : '—'))
                    ->color(fn (InboundMail $record) => $record->category ? 'primary' : 'warning')->sortable(['category', 'suggested_category'])
                    ->description(fn (InboundMail $record) => $record->areaLabel($record->area ?? $record->suggested_area)),
                TextColumn::make('method')->label(__('correo.campo.como'))
                    ->state(fn (InboundMail $record) => $record->method ? __('correo.metodo.'.$record->method).($record->confidence !== null ? ' · '.round($record->confidence * 100).' %' : '') : '—')
                    ->description(fn (InboundMail $record) => $record->reason ? __('correo.motivo.'.$record->reason) : ($record->route ? __('correo.ruta.'.$record->route) : null))->wrap(),
                TextColumn::make('trashed_at')->label(__('correo.papelera.eliminado'))->visible($inTrash)->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable()
                    ->description(fn (InboundMail $record) => __('correo.papelera.se_borra', ['fecha' => $record->trashed_at?->copy()->addDays(InboundMails::TRASH_DAYS)->timezone('Europe/Madrid')->format('d/m/Y')])),
            ])
            ->filters([
                Filter::make('fecha')->columnSpan(2)->columns(2)
                    ->schema([DatePicker::make('desde')->label(__('correo.filtro.desde')), DatePicker::make('hasta')->label(__('correo.filtro.hasta'))])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', Carbon::parse($d, 'Europe/Madrid')->startOfDay()->utc()))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', Carbon::parse($d, 'Europe/Madrid')->endOfDay()->utc())))
                    ->indicateUsing(fn (array $data): array => array_values(array_filter([
                        filled($data['desde'] ?? null) ? __('correo.filtro.desde').' '.Carbon::parse($data['desde'])->format('d/m/Y') : null,
                        filled($data['hasta'] ?? null) ? __('correo.filtro.hasta').' '.Carbon::parse($data['hasta'])->format('d/m/Y') : null,
                    ]))),
                SelectFilter::make('from_email')->label(__('correo.campo.de'))->multiple()->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => self::senders($teamId, $search))
                    ->getOptionLabelsUsing(fn (array $values): array => self::senders($teamId, values: $values)),
                SelectFilter::make('assigned_to')->label(__('correo.campo.asignado'))->visible($all)
                    ->options(fn (): array => ['sin' => __('correo.filtro.sin_asignar')] + InboundMailAccess::assignableUsers($teamId))
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'sin' => $query->whereNull('assigned_to'),
                        default => $query->where('assigned_to', (int) $data['value']),
                    }),
                TernaryFilter::make('respondido')->label(__('correo.filtro.respondido'))->placeholder(__('correo.filtro.todos'))
                    ->trueLabel(__('correo.filtro.con_respuesta'))->falseLabel(__('correo.filtro.sin_respuesta'))
                    ->queries(true: fn ($query) => $query->has('replies'), false: fn ($query) => $query->doesntHave('replies')),
                TernaryFilter::make('adjuntos')->label(__('correo.campo.adjuntos'))->placeholder(__('correo.filtro.todos'))
                    ->trueLabel(__('correo.filtro.con_adjuntos'))->falseLabel(__('correo.filtro.sin_adjuntos'))
                    ->queries(true: fn ($query) => $query->whereNotNull('attachments')->where('attachments', '!=', '[]'),
                        false: fn ($query) => $query->where(fn ($q) => $q->whereNull('attachments')->orWhere('attachments', '[]'))),
                SelectFilter::make('category')->label(__('correo.campo.categoria'))->options($categories),
                SelectFilter::make('area')->label(__('correo.campo.area'))->options($areas),
                TernaryFilter::make('archived')->label(__('correo.archivo.filtro'))->placeholder(__('correo.archivo.ocultos'))
                    ->trueLabel(__('correo.archivo.solo'))->falseLabel(__('correo.archivo.todos'))
                    ->queries(true: fn ($query) => $query->whereNotNull('archived_at'), false: fn ($query) => $query, blank: fn ($query) => $inTrash ? $query : $query->whereNull('archived_at'))
                    ->visible(! $inTrash),
            ])
            ->toolbarActions([
                BulkAction::make('trash_many')->label(__('correo.accion.eliminar'))->icon('heroicon-m-trash')->color('danger')->visible(! $inTrash)
                    ->requiresConfirmation()->modalDescription(__('correo.papelera.confirmar', ['dias' => InboundMails::TRASH_DAYS]))->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => self::attempt(fn () => $records->each(fn (InboundMail $m) => InboundMails::trash($m, auth()->user())), __('correo.aviso.eliminado'))),
                BulkAction::make('restore_many')->label(__('correo.accion.recuperar'))->icon('heroicon-m-arrow-uturn-left')->visible($inTrash)->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => self::attempt(fn () => $records->each(fn (InboundMail $m) => InboundMails::trash($m, auth()->user(), false)), __('correo.aviso.recuperado'))),
            ])
            ->recordAction('view')   // a click on the row opens the message
            ->recordActions([
                self::viewAction()->iconButton()->tooltip(__('correo.accion.ver')),
                self::replyAction()->iconButton()->tooltip(__('correo.accion.responder')),
                self::moreActions([
                    self::forwardAction(), self::assignAction(),
                    Action::make('trash')->label(__('correo.accion.eliminar'))->icon('heroicon-m-trash')->color('danger')
                        ->visible(fn (InboundMail $record) => $live($record) && InboundMailAccess::canAssign(auth()->user(), $record))
                        ->requiresConfirmation()->modalDescription(__('correo.papelera.confirmar', ['dias' => InboundMails::TRASH_DAYS]))
                        ->action(fn (InboundMail $record) => self::attempt(fn () => InboundMails::trash($record, auth()->user()), __('correo.aviso.eliminado'))),
                    Action::make('restore')->label(__('correo.accion.recuperar'))->icon('heroicon-m-arrow-uturn-left')->color('primary')
                        ->visible(fn (InboundMail $record) => ! $live($record) && InboundMailAccess::canAssign(auth()->user(), $record))
                        ->action(fn (InboundMail $record) => self::attempt(fn () => InboundMails::trash($record, auth()->user(), false), __('correo.aviso.recuperado'))),
                    Action::make('archive')->label(__('correo.accion.archivar'))->icon('heroicon-m-archive-box')->color('gray')
                        ->visible(fn (InboundMail $record) => $live($record) && $record->archived_at === null && InboundMailAccess::canAssign(auth()->user(), $record))
                        ->action(fn (InboundMail $record) => self::attempt(fn () => InboundMails::archive($record, auth()->user()), __('correo.aviso.archivado'))),
                    Action::make('unarchive')->label(__('correo.accion.desarchivar'))->icon('heroicon-m-archive-box-x-mark')->color('gray')
                        ->visible(fn (InboundMail $record) => $live($record) && $record->archived_at !== null && InboundMailAccess::canAssign(auth()->user(), $record))
                        ->action(fn (InboundMail $record) => self::attempt(fn () => InboundMails::archive($record, auth()->user(), false), __('correo.aviso.desarchivado'))),
                    Action::make('confirm')->label(__('correo.accion.confirmar'))->icon('heroicon-m-check')->color('success')
                        ->visible(fn (InboundMail $record) => $all && $live($record) && $record->status === 'revisar' && filled($record->suggested_category))
                        ->requiresConfirmation()->modalDescription(fn (InboundMail $record) => __('correo.confirmar_texto', ['c' => $record->categoryLabel($record->suggested_category)]))
                        ->action(fn (InboundMail $record) => self::attempt(fn () => InboundMails::confirm($record, auth()->user()))),
                    Action::make('correct')->label(fn (InboundMail $record) => $record->status === 'revisar' ? __('correo.accion.clasificar') : __('correo.accion.reclasificar'))
                        ->icon('heroicon-m-pencil-square')->visible(fn (InboundMail $record) => $all && $live($record) && $record->status !== 'enrutado')
                        ->fillForm(fn (InboundMail $record): array => ['category' => $record->suggested_category ?? $record->category, 'area' => $record->suggested_area ?? $record->area,
                            'party_id' => $record->party_id, 'rule' => InboundMailRule::SENDER])
                        ->schema([
                            Select::make('category')->label(__('correo.campo.categoria'))->options($categories)->required()->live(),
                            Select::make('area')->label(__('correo.campo.area'))->options($areas)->visible(fn (Get $get) => $get('category') === 'consulta')->required(fn (Get $get) => $get('category') === 'consulta'),
                            Select::make('party_id')->label(__('correo.campo.contacto'))->searchable()
                                ->visible(fn (Get $get) => in_array($get('category'), ['cliente', 'propietario'], true))
                                ->getSearchResultsUsing(fn (string $search) => Party::query()->forTeam($teamId)
                                    ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))->limit(30)->pluck('name', 'id')->all())
                                ->getOptionLabelUsing(fn ($value) => Party::query()->forTeam($teamId)->whereKey($value)->value('name'))
                                ->helperText(__('correo.ayuda.contacto')),
                            Select::make('rule')->label(__('correo.campo.regla'))->placeholder(__('correo.regla.ninguna'))
                                ->options([InboundMailRule::SENDER => __('correo.regla.remitente'), InboundMailRule::DOMAIN => __('correo.regla.dominio')])
                                ->helperText(__('correo.ayuda.regla')),
                        ])
                        ->action(fn (InboundMail $record, array $data) => self::attempt(fn () => InboundMails::correct($record, $data['category'], $data['category'] === 'consulta' ? ($data['area'] ?? null) : null,
                            filled($data['party_id'] ?? null) ? (int) $data['party_id'] : null, $data['rule'] ?? null, auth()->user()))),
                    Action::make('handled')->label(__('correo.accion.atendido'))->icon('heroicon-m-check-circle')->color('gray')
                        ->visible(fn (InboundMail $record) => $live($record) && $record->status === 'entrada' && ($all || InboundMailAccess::isAssignee(auth()->user(), $record)))
                        ->action(fn (InboundMail $record) => InboundMails::markHandled($record, auth()->user())),
                ]),
            ]);
    }

    /**
     * Senders for the «De» filter, found as the person types (or the labels of those chosen): «Nombre <correo>».
     *
     * @param  list<string>|null  $values
     * @return array<string, string>
     */
    private static function senders(int|string|null $teamId, ?string $search = null, ?array $values = null): array
    {
        return InboundMail::query()->where('team_id', $teamId)->whereNotNull('from_email')
            ->when($values !== null, fn ($q) => $q->whereIn('from_email', $values))
            ->when(filled($search), fn ($q) => $q->where(fn ($q) => $q->where('from_email', 'like', '%'.$search.'%')->orWhere('from_name', 'like', '%'.$search.'%')))
            ->latest('id')->limit(200)->get(['from_email', 'from_name'])->unique('from_email')->take(50)
            ->mapWithKeys(fn (InboundMail $m) => [$m->from_email => $m->from_name ? $m->from_name.' <'.$m->from_email.'>' : $m->from_email])->all();
    }
    /**
     * The rest of a row's actions in one «⋮» menu, so the table fits without scrolling sideways (also on the «Resumen»
     * widget). No visibility of its own: a group gets no record (each action inside decides; an empty menu is hidden).
     *
     * @param  list<Action>  $actions
     */
    public static function moreActions(array $actions): ActionGroup
    {
        return ActionGroup::make($actions)->label(__('correo.accion.mas'))->tooltip(__('correo.accion.mas'))->color('gray');
    }

    /**
     * Body, attachments, assignment and replies (also on the «Resumen» widget). «Responder» and «Reenviar» also at its foot:
     * the owner (14/12/2026) opens a mail already answered to follow it up and needs to write again from there.
     */
    public static function viewAction(): Action
    {
        return Action::make('view')->label(__('correo.accion.ver'))->icon('heroicon-m-eye')->color('gray')
            ->visible(fn (InboundMail $record) => InboundMailAccess::canReadMail(auth()->user(), $record))
            ->modalHeading(fn (InboundMail $record) => (string) $record->subject ?: __('correo.sin_asunto'))
            ->modalContent(fn (InboundMail $record) => self::preview($record))->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(fn (InboundMail $record): array => [
                self::replyAction()->record($record)->cancelParentActions(),
                self::forwardAction()->record($record)->cancelParentActions(),
            ]);
    }

    /** «Nuevo correo»: written from scratch (with «Volver a redactar con IA») and sent from the company address. */
    private static function composeAction(int|string $teamId): Action
    {
        return Action::make('compose')->label(__('correo.nuevo.boton'))->icon('heroicon-m-envelope')->color('primary')
            ->visible(fn () => InboundMailAccess::isTeamStaff(auth()->user(), $teamId))
            ->modalHeading(__('correo.nuevo.boton'))
            ->modalDescription(__('correo.nuevo.ayuda', ['desde' => (string) config('mail.from.address')]))
            ->modalSubmitActionLabel(__('correo.nuevo.enviar'))->modalWidth('4xl')
            ->schema([
                self::recipientField(__('correo.nuevo.para'), $teamId),
                TextInput::make('subject')->label(__('correo.campo.asunto'))->required()->maxLength(240),
                self::editor('body')->label(__('correo.nuevo.texto'))->required()->hintAction(self::rewriteAction(null, $teamId)),
                self::signaturePreview($teamId),
                self::attachField(),
            ])
            ->action(fn (array $data) => self::attempt(fn () => InboundMails::compose($teamId, auth()->user(), (string) $data['to'], (string) $data['subject'], (string) $data['body'],
                self::uploads($data)), __('correo.nuevo.enviado')));
    }

    /** Rich-text reply with the writer's «pie de correo» already in place (also on the «Resumen» widget). */
    public static function replyAction(): Action
    {
        return Action::make('reply')->label(__('correo.accion.responder'))->icon('heroicon-m-arrow-uturn-left')->color('primary')
            ->visible(fn (InboundMail $record) => InboundMailAccess::canReply(auth()->user(), $record))
            ->modalHeading(fn (InboundMail $record) => __('correo.respuesta.titulo', ['de' => $record->sender()]))
            ->modalDescription(__('correo.respuesta.ayuda', ['desde' => (string) config('mail.from.address')]))
            ->modalSubmitActionLabel(__('correo.accion.enviar'))->modalWidth('4xl')
            ->schema(fn (InboundMail $record): array => [
                self::editor('body')->label(__('correo.campo.respuesta'))->required()->helperText(__('correo.respuesta.cita_ayuda'))->hintAction(self::rewriteAction($record, $record->team_id)),
                self::signaturePreview($record->team_id),
                self::attachField(),
                Section::make(__('correo.respuesta.original'))->schema([Html::make(self::original($record))])->collapsible()->compact(),
            ])
            ->action(fn (InboundMail $record, array $data) => self::attempt(fn () => InboundMails::reply($record, auth()->user(), (string) $data['body'], self::uploads($data)), __('correo.aviso.enviado')));
    }

    /**
     * «Volver a redactar con IA» (next to the reply editor): a version of the text written, in the tone chosen, that can be
     * generated again; «Usar esta versión» puts it in the editor (the person still reviews and sends it).
     */
    private static function rewriteAction(?InboundMail $mail, int|string $teamId): Action
    {
        $tones = collect(ReplyRewriter::TONES)->mapWithKeys(fn (string $t) => [$t => __('correo.ia.tonos.'.$t)])->all();

        return Action::make('rewrite')->label(__('correo.ia.boton'))->icon('heroicon-m-sparkles')->color('primary')
            ->modalHeading(__('correo.ia.titulo'))->modalDescription(__('correo.ia.ayuda'))->modalWidth('3xl')->modalSubmitActionLabel(__('correo.ia.usar'))
            ->fillForm(function (RichEditor $component) use ($mail): array {
                $state = $component->getState();
                $draft = InboundMails::htmlToText(is_array($state) ? RichContentRenderer::make($state)->toHtml() : (string) $state);

                return ['draft' => $draft, 'tone' => 'profesional', 'proposal' => self::propose($mail, $draft, 'profesional') ?? ''];
            })
            ->schema([
                Hidden::make('draft'),
                ToggleButtons::make('tone')->label(__('correo.ia.tono'))->options($tones)->inline()->required()->live()
                    ->afterStateUpdated(fn (?string $state, Get $get, Set $set) => $set('proposal', self::propose($mail, (string) $get('draft'), (string) $state) ?? $get('proposal'))),
                Textarea::make('proposal')->label(__('correo.ia.propuesta'))->rows(12)->required()->helperText(__('correo.ia.propuesta_ayuda'))
                    ->hintAction(Action::make('regenerate')->label(__('correo.ia.regenerar'))->icon('heroicon-m-arrow-path')
                        ->action(fn (Get $get, Set $set) => $set('proposal', self::propose($mail, (string) $get('draft'), (string) $get('tone'), (string) $get('proposal')) ?? $get('proposal')))),
            ])
            ->action(fn (array $data, Set $set) => $set('body', ReplyRewriter::toHtml((string) $data['proposal'])));
    }

    /** A proposal from the AI, or null with a warning (not configured, no quota, error): the text stays as it was. */
    private static function propose(?InboundMail $mail, string $draft, string $tone, ?string $previous = null): ?string
    {
        try {
            return ReplyRewriter::rewrite($mail, $draft, $tone, $previous);
        } catch (\RuntimeException $e) {
            Notification::make()->title($e->getMessage())->warning()->send();

            return null;
        }
    }

    /** «Reenviar»: the message with its attachments to an address typed by the person, with an optional note. */
    public static function forwardAction(): Action
    {
        return Action::make('forward')->label(__('correo.accion.reenviar'))->icon('heroicon-m-arrow-uturn-right')->color('gray')
            ->visible(fn (InboundMail $record) => InboundMailAccess::canReadMail(auth()->user(), $record))
            ->modalHeading(fn (InboundMail $record) => __('correo.reenvio.titulo', ['asunto' => (string) $record->subject ?: __('correo.sin_asunto')]))
            ->modalDescription(__('correo.reenvio.ayuda', ['desde' => (string) config('mail.from.address')]))
            ->modalSubmitActionLabel(__('correo.accion.reenviar'))->modalWidth('3xl')
            ->schema(fn (InboundMail $record): array => [
                self::recipientField(__('correo.reenvio.para'), $record->team_id),
                Textarea::make('note')->label(__('correo.reenvio.nota'))->rows(3)->maxLength(5000),
                self::signaturePreview($record->team_id),
                self::attachField()->label(__('correo.adjuntar.mas')),
                Section::make(__('correo.respuesta.original'))->schema([Html::make(self::original($record))])->collapsible()->compact(),
            ])
            ->action(fn (InboundMail $record, array $data) => self::attempt(fn () => InboundMails::forward($record, auth()->user(), (string) $data['to'], $data['note'] ?? null,
                self::uploads($data)), __('correo.aviso.reenviado')));
    }

    /** «Para»: searched by name or e-mail (GHL, contacts, collaborators, past senders), or a full address typed by hand. */
    private static function recipientField(string $label, int|string $teamId): Select
    {
        return Select::make('to')->label($label)->required()->searchable()->rule('email')->helperText(__('correo.destinatario.ayuda'))
            ->searchPrompt(__('correo.destinatario.buscar'))->noSearchResultsMessage(__('correo.destinatario.sin_resultados'))
            ->getSearchResultsUsing(fn (string $search): array => RecipientSearch::find($teamId, $search))
            ->getOptionLabelUsing(fn (mixed $value): ?string => filter_var($value, FILTER_VALIDATE_EMAIL) ? (string) $value : null);
    }

    /** Files to send with the e-mail: several, each up to 10 MB, kept on the private disk only until it is sent. */
    private static function attachField(): FileUpload
    {
        return FileUpload::make('files')->label(__('correo.adjuntar.campo'))
            ->helperText(__('correo.adjuntar.ayuda', ['n' => 10, 'mb' => 10, 'total' => InboundMails::MAX_OUTGOING_BYTES / 1024 / 1024]))
            ->multiple()->maxFiles(10)->maxSize(10 * 1024)->disk(InboundMail::DISK)->directory(InboundMails::OUTGOING_DIR)->visibility('private')
            ->storeFileNamesIn('file_names')->previewable(false)->openable(false)->downloadable(false);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function uploads(array $data): array
    {
        return InboundMails::outgoingAttachments((array) ($data['files'] ?? []), (array) ($data['file_names'] ?? []));
    }

    /** The message being answered or forwarded, as a mail program shows it under the reply. */
    private static function original(InboundMail $mail): HtmlString
    {
        $e = fn (?string $s) => e((string) $s);
        $files = collect((array) $mail->attachments)->pluck('name')->filter()->implode(' · ');

        return new HtmlString('<div class="text-sm space-y-2"><p class="text-gray-500">'.$e(__('correo.respuesta.cita', ['fecha' => ($mail->sent_at ?? $mail->created_at)?->timezone('Europe/Madrid')->format('d/m/Y H:i'), 'de' => $mail->sender()]))
            .'<br><strong>'.__('correo.campo.asunto').':</strong> '.$e($mail->subject).($files !== '' ? '<br><strong>'.__('correo.campo.adjuntos').':</strong> '.$e($files) : '').'</p>'
            .self::body($mail, '22rem').'</div>');
    }

    /**
     * The message as it was written, once: its HTML (sanitised when it arrived) in a sandboxed frame with no scripts and
     * no remote images; a message without HTML, its text with its line breaks.
     */
    private static function body(InboundMail $mail, string $height): string
    {
        if (filled($mail->html_body)) {
            $web = ! in_array($mail->category ?? $mail->suggested_category, ['publicidad', 'automatico'], true);   // web images (footers, logos), not in advertising
            $csp = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:'.($web ? ' https:' : '').'; style-src \'unsafe-inline\'">'
                .'<meta name="referrer" content="no-referrer"><style>body{font-family:Arial,Helvetica,sans-serif;font-size:14px;margin:12px;overflow-wrap:anywhere}img{max-width:100%;height:auto}</style>';

            return '<iframe sandbox="" referrerpolicy="no-referrer" title="'.e((string) $mail->subject).'" style="width:100%;height:'.$height.';border:1px solid #ddd;border-radius:.375rem;background:#fff" srcdoc="'
                .e($csp.self::inlineImages($mail)).'"></iframe>';
        }

        return '<div class="rounded border p-3" style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:'.$height.';overflow:auto">'
            .e(trim((string) $mail->text_body) ?: '['.__('Message without text').']').'</div>';
    }

    /** Inline images (a sender's logo inside the message, stored as InboundMails::CID_URL) shown from the attachment kept with that Content-ID. */
    private static function inlineImages(InboundMail $mail): string
    {
        $images = collect((array) $mail->attachments)->filter(fn (array $a) => filled($a['cid'] ?? null) && filled($a['path'] ?? null) && str_starts_with((string) ($a['type'] ?? ''), 'image/')
            && (int) ($a['size'] ?? 0) <= 2 * 1024 * 1024)->keyBy(fn (array $a) => Str::lower((string) $a['cid']));

        return (string) preg_replace_callback('#(src\s*=\s*["\']?)'.preg_quote(InboundMails::CID_URL, '#').'([^"\'\s>]+)#i', function (array $m) use ($images): string {
            $a = $images->get(Str::lower(rawurldecode($m[2])));
            $bytes = $a !== null ? rescue(fn () => Storage::disk(InboundMail::DISK)->get($a['path']), null, report: false) : null;

            return $bytes !== null ? $m[1].'data:'.$a['type'].';base64,'.base64_encode($bytes) : $m[0];
        }, (string) $mail->html_body);
    }

    public static function assignAction(): Action
    {
        return Action::make('assign')->label(fn (InboundMail $record) => $record->assigned_to ? __('correo.accion.reasignar') : __('correo.accion.asignar'))
            ->icon('heroicon-m-user-plus')->color('gray')
            ->visible(fn (InboundMail $record) => InboundMailAccess::canAssign(auth()->user(), $record))
            ->fillForm(fn (InboundMail $record): array => ['user_id' => $record->assigned_to])
            ->schema([
                Select::make('user_id')->label(__('correo.campo.asignar_a'))->options(fn (InboundMail $record) => InboundMailAccess::assignableUsers($record->team_id))->searchable()->required()
                    ->helperText(__('correo.ayuda.asignar')),
                Textarea::make('note')->label(__('correo.campo.nota'))->rows(3)->maxLength(490),
            ])
            ->action(fn (InboundMail $record, array $data) => self::attempt(fn () => InboundMails::assign($record, User::query()->findOrFail((int) $data['user_id']), auth()->user(), $data['note'] ?? null), __('correo.aviso.asignado')));
    }

    /** «Pie de correo»: one's own; team administrators can also edit anyone's on the team. */
    private static function signatureAction(int|string $teamId): Action
    {
        $admin = InboundMailAccess::canEditSignatures(auth()->user(), $teamId);

        return Action::make('signature')->label(__('correo.pie.titulo'))->icon('heroicon-m-pencil-square')->color('gray')
            ->modalHeading(__('correo.pie.titulo'))->modalDescription(__('correo.pie.ayuda'))->modalWidth('3xl')
            ->fillForm(fn (): array => ['user_id' => auth()->id(), 'line' => MailSignature::line(auth()->user(), $teamId)])
            ->schema([
                Select::make('user_id')->label(__('correo.pie.persona'))->options(fn () => InboundMailAccess::assignableUsers($teamId))->visible($admin)->required($admin)->live()
                    ->afterStateUpdated(fn ($state, Set $set) => $set('line', ($u = User::query()->find($state)) ? MailSignature::line($u, $teamId) : '')),
                TextInput::make('line')->label(__('correo.pie.linea'))->helperText(__('correo.pie.linea_ayuda'))->maxLength(300)->live(debounce: 600),
                Html::make(fn (Get $get) => self::signatureCard(($admin && ($u = User::query()->find($get('user_id')))) ? $u : auth()->user(), $teamId, (string) $get('line'))),
            ])
            ->action(fn (array $data) => self::attempt(function () use ($data, $teamId, $admin): void {
                $target = $admin && filled($data['user_id'] ?? null) ? User::query()->findOrFail((int) $data['user_id']) : auth()->user();
                throw_unless(InboundMailAccess::isTeamStaff($target, $teamId), new \RuntimeException(__('correo.error.no_es_del_equipo')));
                MailSignature::store($target, $teamId, $data['line'] ?? null);
            }, __('correo.pie.guardado')));
    }

    /** The footer the message will carry, folded under the editor (it is added when sending, not written in the editor). */
    private static function signaturePreview(int|string $teamId): Section
    {
        return Section::make(__('correo.pie.al_enviar'))->schema([Html::make(fn () => self::signatureCard(auth()->user(), $teamId))])->collapsible()->collapsed()->compact();
    }

    /** On white, as the recipient sees it (the panel may be in dark mode). */
    private static function signatureCard(User $user, int|string $teamId, ?string $line = null): HtmlString
    {
        return new HtmlString('<div style="background:#fff;padding:4px 16px 16px;border-radius:.5rem;overflow-x:auto">'.MailSignature::html($user, $teamId, $line).'</div>');
    }

    /** Word-like editor: bold, italic, lists, links, tables (no file attachments). */
    private static function editor(string $name): RichEditor
    {
        return RichEditor::make($name)->toolbarButtons([
            ['bold', 'italic', 'underline', 'strike', 'link'], ['h2', 'h3'], ['bulletList', 'orderedList', 'blockquote'], ['table'], ['undo', 'redo'],
        ])->fileAttachments(false);
    }

    private function tray(): string
    {
        if (! InboundMailAccess::canView(auth()->user(), Filament::getTenant()?->getKey())) {
            return 'mios';
        }

        return isset(self::TRAYS[$this->bandeja]) ? $this->bandeja : 'revisar';
    }

    private static function attempt(\Closure $do, ?string $done = null): void
    {
        try {
            $do();
            Notification::make()->title($done ?? __('correo.aviso.hecho'))->success()->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /**
     * One attachment: a PDF or an image opens in the panel when its row is unfolded (loaded only then); everything can
     * also be downloaded. One not stored (over the size limit) is only named.
     *
     * @param  array{name: string, type?: string|null, size: int, path: ?string}  $file
     */
    private static function attachment(InboundMail $mail, array $file, int $index): string
    {
        $e = fn (?string $s) => e((string) $s);
        $label = '📎 '.$e($file['name']).' ('.number_format($file['size'] / 1024, 0, ',', '.').' KB)';
        if (! $file['path']) {
            return '<p>'.$label.' — '.__('correo.adjunto_omitido').'</p>';
        }
        $url = route('clarto.correo.adjunto', ['mail' => $mail->getKey(), 'index' => $index]);
        $download = '<a class="underline" href="'.$e($url.'?descargar=1').'">'.__('correo.adjunto.descargar').'</a>';
        $type = InboundMailAttachmentController::inlineType($file);
        if ($type === null) {
            return '<p>'.$label.' · '.$download.'</p>';
        }
        $view = $type === 'application/pdf'
            ? '<iframe src="'.$e($url).'" title="'.$e($file['name']).'" loading="lazy" style="width:100%;height:75vh;border:0;background:#fff"></iframe>'
            : '<img src="'.$e($url).'" alt="'.$e($file['name']).'" loading="lazy" style="max-width:100%;height:auto;margin:auto">';

        return '<details class="rounded border"><summary class="cursor-pointer p-2">'.$label.' · <span class="underline">'.__('correo.adjunto.ver').'</span></summary>'
            .'<div class="border-t p-2 space-y-2">'.$view.'<p class="text-right">'.$download.'</p></div></details>';
    }

    /** Header, attachments, assignment, the body (one view, formatted when the message has HTML) and what was sent from here. */
    private static function preview(InboundMail $mail): HtmlString
    {
        $e = fn (?string $s) => e((string) $s);
        $files = collect((array) $mail->attachments)->map(fn (array $a, int $i) => self::attachment($mail, $a, $i))->implode('');
        $html = '<div class="text-sm space-y-3"><p><strong>'.__('correo.campo.de').':</strong> '.$e($mail->sender()).'<br><strong>'.__('correo.campo.para').':</strong> '.$e($mail->to)
            .'<br><strong>'.__('correo.campo.fecha').':</strong> '.$e($mail->sent_at?->timezone('Europe/Madrid')->format('d/m/Y H:i')).'</p>'
            .($files !== '' ? '<div class="space-y-2"><p><strong>'.__('correo.campo.adjuntos').':</strong></p>'.$files.'</div>' : '')
            .($mail->assigned_to ? '<p><strong>'.__('correo.campo.asignado').':</strong> '.$e($mail->assignee?->name)
                .' · '.$e($mail->assigned_at?->timezone('Europe/Madrid')->format('d/m/Y H:i')).($mail->assignment_note ? ' — «'.$e($mail->assignment_note).'»' : '').'</p>' : '')
            .self::body($mail, '60vh');

        $replies = $mail->thread()->with('author:id,name')->oldest('id')->get();
        if ($replies->isNotEmpty()) {
            $html .= '<p><strong>'.__('correo.respuestas').'</strong></p>';
            foreach ($replies as $r) {
                $html .= '<div class="rounded border p-3"><p class="text-xs">'.($r->source === InboundMail::FORWARD_SOURCE ? $e(__('correo.reenvio.etiqueta')).' · ' : '')
                    .$e(($r->sent_at ?? $r->created_at)?->timezone('Europe/Madrid')->format('d/m/Y H:i'))
                    .' · '.$e($r->author?->name).' → '.$e($r->email).' · '.$e(__('correo.estado_envio.'.$r->status)).($r->error ? ' ('.$e($r->error).')' : '')
                    .'</p><pre style="white-space:pre-wrap;font-family:inherit">'.$e($r->body).'</pre></div>';
            }
        }

        return new HtmlString($html.'</div>');
    }
}
