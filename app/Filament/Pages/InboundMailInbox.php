<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\InboundMail\InboundMail;
use App\InboundMail\InboundMailAccess;
use App\InboundMail\InboundMailRule;
use App\InboundMail\InboundMails;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use App\Models\User;
use App\InboundMail\MailSignature;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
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
    public const TRAYS = ['revisar' => ['revisar'], 'entrada' => ['entrada'], 'enrutado' => ['enrutado'], 'archivo' => ['archivado', 'atendido'], 'mios' => InboundMail::STATUSES];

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
        $n = InboundMail::query()->where('team_id', $teamId)->whereIn('status', ['revisar', 'entrada'])
            ->when(! InboundMailAccess::canView(auth()->user(), $teamId), fn ($q) => $q->where('assigned_to', auth()->id()))->count();

        return $n > 0 ? (string) $n : null;
    }

    protected function getHeaderActions(): array
    {
        $teamId = Filament::getTenant()?->getKey();
        $all = InboundMailAccess::canView(auth()->user(), $teamId);
        $actions = [];
        foreach ($all ? array_keys(self::TRAYS) : ['mios'] as $tray) {
            $n = self::trayQuery($tray, $teamId)->whereIn('status', ['revisar', 'entrada'])->count();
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

    /** @return \Illuminate\Database\Eloquent\Builder<InboundMail> */
    private static function trayQuery(string $tray, int|string|null $teamId): \Illuminate\Database\Eloquent\Builder
    {
        return InboundMail::query()->where('team_id', $teamId)->whereIn('status', self::TRAYS[$tray])
            ->when($tray === 'mios', fn ($q) => $q->where('assigned_to', auth()->id()));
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

        return $table
            ->query(self::trayQuery($this->tray(), $teamId)->with('assignee:id,name')->withCount('replies'))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(__('correo.vacio'))
            ->columns([
                TextColumn::make('created_at')->label(__('correo.campo.recibido'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable(),
                TextColumn::make('from_email')->label(__('correo.campo.de'))->state(fn (InboundMail $record) => $record->from_name ?: $record->from_email)
                    ->description(fn (InboundMail $record) => $record->from_name ? $record->from_email : null)->searchable(['from_email', 'from_name']),
                TextColumn::make('subject')->label(__('correo.campo.asunto'))->limit(90)->wrap()->searchable()
                    ->description(fn (InboundMail $record) => trim(($record->attachments ? '📎 '.count($record->attachments).'  ' : '')
                        .($record->replies_count > 0 ? '↩ '.trans_choice('correo.respondido', $record->replies_count, ['n' => $record->replies_count]) : '')) ?: null),
                TextColumn::make('assigned_to')->label(__('correo.campo.asignado'))->state(fn (InboundMail $record) => $record->assignee?->name ?? '—')
                    ->description(fn (InboundMail $record) => $record->assignment_note ? Str::limit($record->assignment_note, 60) : null),
                TextColumn::make('category')->label(__('correo.campo.categoria'))->badge()
                    ->state(fn (InboundMail $record) => $record->category ? $record->categoryLabel() : ($record->suggested_category ? __('correo.sugerido', ['c' => $record->categoryLabel($record->suggested_category)]) : '—'))
                    ->color(fn (InboundMail $record) => $record->category ? 'primary' : 'warning')
                    ->description(fn (InboundMail $record) => $record->areaLabel($record->area ?? $record->suggested_area)),
                TextColumn::make('method')->label(__('correo.campo.como'))
                    ->state(fn (InboundMail $record) => $record->method ? __('correo.metodo.'.$record->method).($record->confidence !== null ? ' · '.round($record->confidence * 100).' %' : '') : '—')
                    ->description(fn (InboundMail $record) => $record->reason ? __('correo.motivo.'.$record->reason) : ($record->route ? __('correo.ruta.'.$record->route) : null)),
            ])
            ->filters([
                SelectFilter::make('category')->label(__('correo.campo.categoria'))->options($categories),
                SelectFilter::make('area')->label(__('correo.campo.area'))->options($areas),
            ])
            ->recordActions([
                self::viewAction(), self::replyAction(), self::assignAction(),
                Action::make('confirm')->label(__('correo.accion.confirmar'))->icon('heroicon-m-check')->color('success')
                    ->visible(fn (InboundMail $record) => $all && $record->status === 'revisar' && filled($record->suggested_category))
                    ->requiresConfirmation()->modalDescription(fn (InboundMail $record) => __('correo.confirmar_texto', ['c' => $record->categoryLabel($record->suggested_category)]))
                    ->action(fn (InboundMail $record) => self::attempt(fn () => InboundMails::confirm($record, auth()->user()))),
                Action::make('correct')->label(fn (InboundMail $record) => $record->status === 'revisar' ? __('correo.accion.clasificar') : __('correo.accion.reclasificar'))
                    ->icon('heroicon-m-pencil-square')->visible(fn (InboundMail $record) => $all && $record->status !== 'enrutado')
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
                    ->visible(fn (InboundMail $record) => $record->status === 'entrada' && ($all || InboundMailAccess::isAssignee(auth()->user(), $record)))
                    ->action(fn (InboundMail $record) => InboundMails::markHandled($record, auth()->user())),
            ]);
    }

    /** Body, attachments, assignment and replies (also on the «Resumen» widget). */
    public static function viewAction(): Action
    {
        return Action::make('view')->label(__('correo.accion.ver'))->icon('heroicon-m-eye')->color('gray')
            ->visible(fn (InboundMail $record) => InboundMailAccess::canReadMail(auth()->user(), $record))
            ->modalHeading(fn (InboundMail $record) => (string) $record->subject ?: __('correo.sin_asunto'))
            ->modalContent(fn (InboundMail $record) => self::preview($record))->modalSubmitAction(false)->modalCancelActionLabel(__('Close'));
    }

    /** Rich-text reply with the writer's «pie de correo» already in place (also on the «Resumen» widget). */
    public static function replyAction(): Action
    {
        return Action::make('reply')->label(__('correo.accion.responder'))->icon('heroicon-m-arrow-uturn-left')->color('primary')
            ->visible(fn (InboundMail $record) => InboundMailAccess::canReply(auth()->user(), $record))
            ->modalHeading(fn (InboundMail $record) => __('correo.respuesta.titulo', ['de' => $record->sender()]))
            ->modalDescription(__('correo.respuesta.ayuda', ['desde' => (string) config('mail.from.address')]))
            ->modalSubmitActionLabel(__('correo.accion.enviar'))->modalWidth('4xl')
            ->fillForm(fn (InboundMail $record): array => ['body' => '<p></p><p></p>'.MailSignature::htmlFor(auth()->user(), $record->team_id)])
            ->schema([self::editor('body')->label(__('correo.campo.respuesta'))->required()->helperText(__('correo.respuesta.cita_ayuda'))])
            ->action(fn (InboundMail $record, array $data) => self::attempt(fn () => InboundMails::reply($record, auth()->user(), (string) $data['body']), __('correo.aviso.enviado')));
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
            ->fillForm(fn (): array => ['user_id' => auth()->id(), 'html' => MailSignature::htmlFor(auth()->user(), $teamId)])
            ->schema([
                Select::make('user_id')->label(__('correo.pie.persona'))->options(fn () => InboundMailAccess::assignableUsers($teamId))->visible($admin)->required($admin)->live()
                    ->afterStateUpdated(fn ($state, Set $set) => $set('html', ($u = User::query()->find($state)) ? MailSignature::htmlFor($u, $teamId) : '')),
                self::editor('html')->label(__('correo.pie.pie'))->required(),
            ])
            ->action(fn (array $data) => self::attempt(function () use ($data, $teamId, $admin): void {
                $target = $admin && filled($data['user_id'] ?? null) ? User::query()->findOrFail((int) $data['user_id']) : auth()->user();
                throw_unless(InboundMailAccess::isTeamStaff($target, $teamId), new \RuntimeException(__('correo.error.no_es_del_equipo')));
                MailSignature::store($target, $teamId, (string) $data['html']);
            }, __('correo.pie.guardado')));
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

    /** Body and attachments: text, and the sanitised HTML in a sandboxed frame (no scripts, no remote images). */
    private static function preview(InboundMail $mail): HtmlString
    {
        $e = fn (?string $s) => e((string) $s);
        $files = collect((array) $mail->attachments)->map(fn (array $a, int $i) => $a['path']
            ? '<a class="underline" href="'.$e(route('clarto.correo.adjunto', ['mail' => $mail->getKey(), 'index' => $i])).'">'.$e($a['name']).'</a> ('.number_format($a['size'] / 1024, 0, ',', '.').' KB)'
            : $e($a['name']).' — '.__('correo.adjunto_omitido'))->implode(' · ');
        $html = '<div class="text-sm space-y-3"><p><strong>'.__('correo.campo.de').':</strong> '.$e($mail->sender()).'<br><strong>'.__('correo.campo.para').':</strong> '.$e($mail->to)
            .'<br><strong>'.__('correo.campo.fecha').':</strong> '.$e($mail->sent_at?->timezone('Europe/Madrid')->format('d/m/Y H:i')).'</p>'
            .($files !== '' ? '<p><strong>'.__('correo.campo.adjuntos').':</strong> '.$files.'</p>' : '')
            .($mail->assigned_to ? '<p><strong>'.__('correo.campo.asignado').':</strong> '.$e($mail->assignee?->name)
                .' · '.$e($mail->assigned_at?->timezone('Europe/Madrid')->format('d/m/Y H:i')).($mail->assignment_note ? ' — «'.$e($mail->assignment_note).'»' : '').'</p>' : '')
            .'<pre style="white-space:pre-wrap;font-family:inherit" class="rounded border p-3">'.$e($mail->text_body).'</pre>';
        if (filled($mail->html_body)) {
            $html .= '<details><summary class="cursor-pointer">'.__('correo.ver_html').'</summary><iframe sandbox="" referrerpolicy="no-referrer" style="width:100%;height:28rem;border:1px solid #ddd;background:#fff" srcdoc="'
                .$e('<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:; style-src \'unsafe-inline\'">'.$mail->html_body).'"></iframe></details>';
        }

        $replies = $mail->replies()->with('author:id,name')->oldest('id')->get();
        if ($replies->isNotEmpty()) {
            $html .= '<p><strong>'.__('correo.respuestas').'</strong></p>';
            foreach ($replies as $r) {
                $html .= '<div class="rounded border p-3"><p class="text-xs">'.$e(($r->sent_at ?? $r->created_at)?->timezone('Europe/Madrid')->format('d/m/Y H:i'))
                    .' · '.$e($r->author?->name).' → '.$e($r->email).' · '.$e(__('correo.estado_envio.'.$r->status)).($r->error ? ' ('.$e($r->error).')' : '')
                    .'</p><pre style="white-space:pre-wrap;font-family:inherit">'.$e($r->body).'</pre></div>';
            }
        }

        return new HtmlString($html.'</div>');
    }
}
