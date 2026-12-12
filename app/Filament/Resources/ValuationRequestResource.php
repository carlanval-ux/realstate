<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\ValuationRequestResource\Pages\ManageValuationRequests;
use App\Modules\ClartoModules;
use App\Valuations\GhlValuationSync;
use App\Valuations\ProcessValuation;
use App\Valuations\ReportLinks;
use App\Valuations\ValuationDelivery;
use App\Valuations\ValuationDossier;
use App\Valuations\ValuationTeamNotice;
use App\Valuations\ValuationEngine;
use App\Valuations\ValuationRequest;
use App\Valuations\ValuationRun;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * «Valoraciones automáticas»: requests from the website with their reports, errors and history. Staff allowed by
 * ValuationAccess see their team's requests; «Recalcular» adds a run (history kept) and «Reintentar GHL» resyncs.
 */
final class ValuationRequestResource extends Resource
{
    protected static ?string $model = ValuationRequest::class;

    protected static ?string $slug = 'valoraciones';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function isScopedToTenant(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('clarto.valoraciones.grupo');
    }

    public static function getNavigationLabel(): string
    {
        return __('clarto.valoraciones.menu');
    }

    public static function getModelLabel(): string
    {
        return __('clarto.valoraciones.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('clarto.valoraciones.plural');
    }

    public static function canViewAny(): bool
    {
        return auth()->check();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('currentRun')->visibleTo(auth()->user());
        $tenant = Filament::getTenant();

        return $tenant === null ? $query : $query->where('team_id', $tenant->getKey());
    }

    /**
     * Recalculate, send, links, GHL. Never on an anonymised request (Retention): nobody to send to, nothing to sync. Checked
     * here and not in the gate, because Shield's Gate::before lets a super administrator through every gate.
     */
    public static function canManage(ValuationRequest $record): bool
    {
        return $record->anonymized_at === null && Gate::allows('manageValuation', $record);
    }

    public static function table(Table $table): Table
    {
        $eur = fn ($v): string => $v === null ? '—' : number_format((float) $v, 0, ',', '.').' €';

        return $table
            ->columns([
                TextColumn::make('reference')->label(__('clarto.valoraciones.campos.referencia'))->searchable()->sortable(),
                TextColumn::make('created_at')->label(__('clarto.valoraciones.campos.fecha'))->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('direccion')->label(__('clarto.valoraciones.campos.direccion'))->state(fn (ValuationRequest $record): string => $record->address())->limit(45)->wrap(),
                TextColumn::make('contact.nombre')->label(__('clarto.valoraciones.campos.contacto')),
                TextColumn::make('status')->label(__('clarto.valoraciones.campos.estado'))->badge()
                    ->formatStateUsing(fn (string $state): string => __('clarto.valoraciones.estados.'.$state))->color(fn (string $state): string => self::color($state)),
                TextColumn::make('currentRun.result.precio_central')->label(__('clarto.valoraciones.campos.precio'))->formatStateUsing(fn ($state): string => $eur($state)),
                IconColumn::make('currentRun.simulated')->label(__('clarto.valoraciones.campos.simulado'))->boolean(),
                TextColumn::make('envio_email')->label(__('clarto.valoraciones.envio.correo'))->badge()
                    ->state(fn (ValuationRequest $record): string => ValuationDelivery::emailStatus($record))
                    ->formatStateUsing(fn (string $state): string => __('clarto.valoraciones.envio.estados.'.$state))->color(fn (string $state): string => self::deliveryColor($state)),
                TextColumn::make('envio_whatsapp')->label(__('clarto.valoraciones.envio.whatsapp'))->badge()
                    ->state(fn (ValuationRequest $record): string => ValuationDelivery::state($record)['whatsapp']['estado'])
                    ->formatStateUsing(fn (string $state): string => __('clarto.valoraciones.envio.estados.'.$state))->color(fn (string $state): string => self::deliveryColor($state)),
                TextColumn::make('ghl_status')->label('GHL')->badge()->formatStateUsing(fn (string $state): string => __('clarto.valoraciones.ghl.'.$state))
                    ->color(fn (string $state): string => ['sincronizada' => 'success', 'error' => 'danger', 'sin_configurar' => 'warning'][$state] ?? 'gray'),
            ])
            ->filters([SelectFilter::make('status')->label(__('clarto.valoraciones.campos.estado'))->options(fn (): array => collect(['recibida', 'estimada', 'revision', 'error'])->mapWithKeys(fn ($s) => [$s => __('clarto.valoraciones.estados.'.$s)])->all())])
            ->recordActions([
                ViewAction::make(),
                // When the tool could not value it (or to correct it): the team's own valuation, same report PDF, sent only on request.
                Action::make('valorar_mano')->label('Valorar a mano')->icon('heroicon-o-pencil-square')->color('warning')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record) && $record->anonymized_at === null)
                    ->modalHeading(fn (ValuationRequest $record): string => 'Valoración del equipo · '.$record->reference)
                    ->modalDescription('Crea un cálculo nuevo con el precio del equipo y su informe PDF (el historial se conserva). No se envía nada al cliente salvo que lo marques; también puedes enviarlo después con «Enviar este cálculo al cliente». Si la herramienta no tenía datos de la zona, consulta a mano el precio medio de compraventa del municipio en el Portal Estadístico del Notariado (penotariado.com) y cítalo en «Método».')
                    ->schema([
                        \Filament\Schemas\Components\Grid::make(3)->schema([
                            \Filament\Forms\Components\TextInput::make('minimo')->label('Mínimo (€)')->numeric()->required()->minValue(1000),
                            \Filament\Forms\Components\TextInput::make('precio')->label('Precio estimado (€)')->numeric()->required()->minValue(1000),
                            \Filament\Forms\Components\TextInput::make('maximo')->label('Máximo (€)')->numeric()->required()->minValue(1000),
                        ]),
                        \Filament\Forms\Components\Select::make('suficiencia')->label('Fiabilidad')->required()->default('media')->selectablePlaceholder(false)
                            ->options(['alta' => 'Alta', 'media' => 'Media', 'baja' => 'Baja']),
                        \Filament\Forms\Components\Textarea::make('resumen')->label('Texto para el cliente (resumen del informe)')->required()->rows(5)->maxLength(1500),
                        \Filament\Forms\Components\Textarea::make('metodo')->label('Método y fuentes (sale en el informe)')->rows(3)->maxLength(600)
                            ->placeholder('Valoración del equipo de CLARTO a partir de los datos aportados y de operaciones comparables de la zona.'),
                        \Filament\Forms\Components\Toggle::make('enviar')->label('Enviarlo ya al cliente (correo con el PDF y WhatsApp)')->default(false),
                    ])
                    ->action(function (ValuationRequest $record, array $data): void {
                        abort_unless(self::canManage($record), 403);
                        try {
                            $run = app(ValuationEngine::class)->manual($record, $data, (int) auth()->id());
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }
                        (new GhlValuationSync)->sync($record->fresh());
                        if ($data['enviar'] ?? false) {
                            ProcessValuation::dispatch($record->getKey(), resend: true);
                        }
                        Notification::make()->title('Valoración del equipo guardada (cálculo n.º '.$run->number.')')
                            ->body(($data['enviar'] ?? false) ? __('clarto.valoraciones.envio.en_cola') : 'No se ha enviado al cliente.')->success()->send();
                    }),
                // «Valoración ajustada a mercado»: a manual valuation with this request's data (the request is only read).
                Action::make('pasar_manual')->label('Pasar a valoración manual')->icon('heroicon-o-clipboard-document-list')->color('gray')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record))
                    ->requiresConfirmation()->modalHeading('Pasar a valoración manual')
                    ->modalDescription('Crea una valoración manual (peritaje completo, propuesta de la IA y precio final del auditor) con la dirección, el Catastro, los datos del inmueble y el resultado de esta valoración automática. Esta solicitud no cambia ni se envía nada al cliente. Si ya hay una manual abierta desde aquí, se abre esa.')
                    ->action(function (ValuationRequest $record, $livewire): void {
                        abort_unless(self::canManage($record), 403);
                        $manual = \App\Valuations\MarketValuation::fromAutomatic($record, (int) auth()->id());
                        $livewire->redirect(MarketValuationResource::getUrl('edit', ['record' => $manual]));
                    }),
                ActionGroup::make([
                Action::make('ficha_pdf')->label('Ficha interna (PDF)')->icon('heroicon-o-identification')->color('gray')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record) && $record->anonymized_at === null)
                    ->action(fn (ValuationRequest $record) => response()->streamDownload(fn () => print (ValuationDossier::pdf($record)), 'ficha-'.$record->reference.'.pdf', ['Content-Type' => 'application/pdf'])),
                Action::make('avisar_responsable')->label('Avisar a la responsable')->icon('heroicon-o-bell-alert')->color('gray')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record) && $record->currentRun !== null && $record->anonymized_at === null)
                    ->requiresConfirmation()->modalDescription(fn (ValuationRequest $record): string => 'Envía de nuevo el aviso (correo con la ficha interna en PDF y aviso en el panel) a '.(ValuationTeamNotice::responsible($record->team_id)?->name ?? '—').'.')
                    ->action(function (ValuationRequest $record): void {
                        abort_unless(self::canManage($record), 403);
                        $ok = ValuationTeamNotice::notify($record, force: true);
                        Notification::make()->title($ok ? 'Aviso enviado' : 'No se ha podido enviar el aviso')->{$ok ? 'success' : 'danger'}()->send();
                    }),
                Action::make('informe')->label(__('clarto.valoraciones.acciones.informe'))->icon('heroicon-o-document-arrow-down')->color('gray')
                    ->visible(fn (ValuationRequest $record): bool => $record->currentRun?->pdf_path !== null)
                    ->url(fn (ValuationRequest $record): string => route('clarto.valoraciones.informe', ['valuationRequest' => $record->getKey()]), shouldOpenInNewTab: true),
                Action::make('recalcular')->label(__('clarto.valoraciones.acciones.recalcular'))->icon('heroicon-o-arrow-path')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record) && ClartoModules::enabled('valoraciones'))
                    ->requiresConfirmation()->modalDescription(__('clarto.valoraciones.acciones.recalcular_ayuda'))
                    ->action(function (ValuationRequest $record): void {
                        abort_unless(self::canManage($record), 403);
                        $run = app(ValuationEngine::class)->run($record, 'recalculo', auth()->id());
                        app(ValuationEngine::class)->improveSummary($run);
                        (new GhlValuationSync)->sync($record->fresh());
                        Notification::make()->title(__('clarto.valoraciones.acciones.recalculada', ['n' => $run->number, 'estado' => __('clarto.valoraciones.estados.'.$run->status)]))
                            ->{$run->status === 'error' ? 'danger' : 'success'}()->send();
                    }),
                Action::make('reenviar')->label(__('clarto.valoraciones.envio.reenviar'))->icon('heroicon-o-paper-airplane')->color('gray')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record) && ValuationDelivery::pending($record))
                    ->requiresConfirmation()->modalDescription(__('clarto.valoraciones.envio.reenviar_ayuda'))
                    ->action(function (ValuationRequest $record): void {
                        abort_unless(self::canManage($record), 403);
                        ProcessValuation::dispatch($record->getKey());
                        Notification::make()->title(__('clarto.valoraciones.envio.en_cola'))->success()->send();
                    }),
                Action::make('enviar_actual')->label(__('clarto.valoraciones.envio.enviar_actual'))->icon('heroicon-o-envelope')->color('gray')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record) && $record->currentRun !== null && ValuationDelivery::state($record)['run'] !== $record->currentRun->number)
                    ->requiresConfirmation()->modalDescription(__('clarto.valoraciones.envio.enviar_actual_ayuda'))
                    ->action(function (ValuationRequest $record): void {
                        abort_unless(self::canManage($record), 403);
                        ProcessValuation::dispatch($record->getKey(), resend: true);
                        Notification::make()->title(__('clarto.valoraciones.envio.en_cola'))->success()->send();
                    }),
                // Public report links (ReportLinks): a new one revokes the previous ones; shown once to copy, sent if asked.
                Action::make('enlace_nuevo')->label('Nuevo enlace del informe')->icon('heroicon-o-link')->color('gray')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record) && $record->currentRun?->pdf_path !== null)
                    ->modalDescription('Desactiva los enlaces anteriores de esta solicitud (también los firmados antiguos) y crea uno nuevo, válido '.ReportLinks::days().' días. Se actualiza en GoHighLevel.')
                    ->schema([\Filament\Forms\Components\Toggle::make('enviar')->label('Enviarlo también al cliente (correo y WhatsApp)')->default(false)])
                    ->action(function (ValuationRequest $record, array $data): void {
                        abort_unless(self::canManage($record), 403);
                        $issued = ReportLinks::regenerate($record, auth()->id());
                        if ($issued === null) {
                            Notification::make()->title('Esta solicitud no tiene informe PDF.')->danger()->send();

                            return;
                        }
                        // Same process: GHL and the messages share the code just issued (ReportLinks keeps it in memory).
                        (new GhlValuationSync)->sync($record->fresh());
                        if ($data['enviar'] ?? false) {
                            ValuationDelivery::markForResend($record->fresh());
                            ProcessValuation::dispatchSync($record->getKey());
                        }
                        Notification::make()->title('Enlace nuevo, válido hasta el '.$issued['expires_at']->copy()->timezone('Europe/Madrid')->format('d/m/Y'))
                            ->body($issued['url'].' — se muestra solo ahora: cópialo si vas a enviarlo a mano.')->persistent()->success()->send();
                    }),
                Action::make('enlaces_revocar')->label('Revocar enlaces del informe')->icon('heroicon-o-no-symbol')->color('danger')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record) && $record->currentRun?->pdf_path !== null)
                    ->requiresConfirmation()->modalDescription('Los enlaces enviados (cortos y firmados antiguos) dejarán de funcionar y se vacía el enlace en GoHighLevel. Nada se volverá a enviar con enlace hasta crear uno nuevo.')
                    ->action(function (ValuationRequest $record): void {
                        abort_unless(self::canManage($record), 403);
                        $n = ReportLinks::revoke($record, auth()->id());
                        (new GhlValuationSync)->sync($record->fresh());
                        Notification::make()->title("Enlaces revocados ({$n} activos).")->success()->send();
                    }),
                Action::make('ghl')->label(__('clarto.valoraciones.acciones.reintentar_ghl'))->icon('heroicon-o-arrow-up-tray')->color('gray')
                    ->visible(fn (ValuationRequest $record): bool => self::canManage($record) && $record->ghl_status !== 'sincronizada')
                    ->action(function (ValuationRequest $record): void {
                        abort_unless(self::canManage($record), 403);
                        (new GhlValuationSync)->sync($record);
                        $record->refresh();
                        Notification::make()->title(__('clarto.valoraciones.ghl.'.$record->ghl_status))->body($record->ghl_error)
                            ->{$record->ghl_status === 'sincronizada' ? 'success' : 'warning'}()->send();
                    }),
                ])->label('Más')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        $eur = fn ($v): string => $v === null ? '—' : number_format((float) $v, 0, ',', '.').' €';
        $rows = fn (string $section): \Closure => fn (ValuationRequest $record): HtmlString => self::rowsTable(ValuationDossier::sections($record)[$section] ?? []);

        // Tabs: request and client, dwelling, result, what the client got, links, GHL.
        return $schema->components([Tabs::make('ficha')->columnSpanFull()->tabs([
            Tab::make(__('clarto.valoraciones.secciones.solicitud'))->icon('heroicon-m-user')->schema([
                Section::make(__('clarto.valoraciones.secciones.solicitud'))->columns(3)->schema([
                    TextEntry::make('reference')->label(__('clarto.valoraciones.campos.referencia')),
                    TextEntry::make('status')->label(__('clarto.valoraciones.campos.estado'))->badge()
                        ->formatStateUsing(fn (string $state): string => __('clarto.valoraciones.estados.'.$state))->color(fn (string $state): string => self::color($state)),
                    TextEntry::make('created_at')->label(__('clarto.valoraciones.campos.fecha'))->dateTime('d/m/Y H:i'),
                    TextEntry::make('direccion')->label(__('clarto.valoraciones.campos.direccion'))->state(fn (ValuationRequest $record): string => $record->address())->columnSpan(2),
                    TextEntry::make('catastro.rc')->label(__('clarto.valoraciones.campos.rc'))->placeholder(fn (ValuationRequest $record): string => (string) ($record->catastro['error'] ?? '—')),
                    TextEntry::make('last_error')->label(__('clarto.valoraciones.campos.error'))->columnSpanFull()->color('danger')->visible(fn (ValuationRequest $record): bool => filled($record->last_error)),
                ]),
                Section::make('Cliente')->schema([TextEntry::make('cliente')->hiddenLabel()->html()->state($rows('Cliente'))
                    ->placeholder(fn (ValuationRequest $record): string => $record->anonymized_at !== null ? 'Datos personales eliminados el '.$record->anonymized_at->timezone('Europe/Madrid')->format('d/m/Y').' (plazo de conservación)' : '—')]),
                Section::make('Consentimientos y origen')->collapsed()->schema([TextEntry::make('origen')->hiddenLabel()->html()->state($rows('Consentimientos y origen'))->placeholder('—')]),
            ]),
            Tab::make(__('clarto.valoraciones.secciones.inmueble'))->icon('heroicon-m-home')->schema([
                Section::make(__('clarto.valoraciones.secciones.inmueble'))->schema([TextEntry::make('inmueble')->hiddenLabel()->html()->state($rows('Inmueble'))->placeholder('—')]),
                Section::make('Catastro')->collapsible()->schema([TextEntry::make('catastro_datos')->hiddenLabel()->html()->state($rows('Catastro'))->placeholder('Sin datos de Catastro.')]),
            ]),
            Tab::make(__('clarto.valoraciones.secciones.resultado'))->icon('heroicon-m-calculator')->schema([
                Section::make(__('clarto.valoraciones.secciones.resultado'))->schema([TextEntry::make('resultado')->hiddenLabel()->html()->state($rows('Resultado del cálculo'))]),
                RepeatableEntry::make('runs')->label(__('clarto.valoraciones.secciones.historial'))->columnSpanFull()->schema([
                    TextEntry::make('resumen')->hiddenLabel()->html()->state(function (ValuationRun $record) use ($eur): HtmlString {
                        $r = (array) $record->result;
                        $line = e('#'.$record->number.' · '.$record->created_at?->format('d/m/Y H:i').' · '.__('clarto.valoraciones.estados.'.$record->status)
                            .' · '.($record->provider ?? '—').($record->simulated ? ' (SIMULADO)' : '').' · v'.$record->version.' · '.__('clarto.valoraciones.disparadores.'.$record->trigger));
                        if ($record->status === 'estimada') {
                            $line .= ' · <strong>'.e($eur($r['precio_central'] ?? null)).'</strong> ('.e($eur($r['intervalo']['min'] ?? null)).' – '.e($eur($r['intervalo']['max'] ?? null)).', '.e((string) ($r['suficiencia'] ?? '')).')'
                                .' · '.e(__('clarto.valoraciones.campos.resumen').': '.$record->summary_source.' · '.($record->pdf_pages ?? '—').' pág.');
                        }
                        $link = $record->pdf_path ? ' · <a class="underline" target="_blank" href="'.e(route('clarto.valoraciones.informe', ['valuationRequest' => $record->valuation_request_id, 'run' => $record->number])).'">PDF</a>' : '';
                        $errors = collect((array) $record->provider_errors)->map(fn (array $e): string => e($e['nombre'].': '.$e['error']))->implode('<br>');

                        return new HtmlString($line.$link.($record->message ? '<br>'.e($record->message) : '').($errors ? '<br><span style="color:#b91c1c">'.$errors.'</span>' : ''));
                    }),
                ]),
            ]),
            Tab::make(__('clarto.valoraciones.secciones.enviado'))->icon('heroicon-m-paper-airplane')->schema([
                Section::make(__('clarto.valoraciones.envio.titulo'))->columns(3)->schema([
                    TextEntry::make('envio_correo')->label(__('clarto.valoraciones.envio.correo'))
                        ->state(fn (ValuationRequest $record): string => self::deliveryLine(ValuationDelivery::state($record)['email'])
                            .(($opened = ValuationDelivery::openedLine($record)) !== null ? ' · '.$opened : '')),
                    TextEntry::make('envio_whatsapp')->label(__('clarto.valoraciones.envio.whatsapp'))
                        ->state(fn (ValuationRequest $record): string => self::deliveryLine(ValuationDelivery::state($record)['whatsapp'])),
                    TextEntry::make('envio_calculo')->label(__('clarto.valoraciones.envio.calculo'))->state(fn (ValuationRequest $record): string => (string) (ValuationDelivery::state($record)['run'] ?? '—')),
                    TextEntry::make('equipo_avisado')->label('Aviso a la responsable')->columnSpanFull()
                        ->state(fn (ValuationRequest $record): string => $record->team_notified_at ? 'Enviado el '.$record->team_notified_at->timezone('Europe/Madrid')->format('d/m/Y H:i').' a '.(ValuationTeamNotice::responsible($record->team_id)?->name ?? '—') : 'Sin enviar'),
                ]),
                // The exact messages, as the communications register keeps them (report links shortened).
                TextEntry::make('mensajes')->hiddenLabel()->columnSpanFull()->html()
                    ->state(fn (ValuationRequest $record): HtmlString => new HtmlString(collect(self::sentMessages($record))->map(fn (array $m): string => '<div class="rounded border p-3 mb-3"><p class="text-sm"><strong>'.e($m['canal']).'</strong> a '.e($m['a']).' · '.e($m['fecha']).' · '.e($m['estado'])
                        .($m['asunto'] !== '' ? '<br><strong>Asunto:</strong> '.e($m['asunto']) : '').'</p><pre style="white-space:pre-wrap;font-family:inherit" class="text-sm mt-2">'.e($m['texto']).'</pre></div>')->implode('') ?: '<p class="text-sm">Todavía no se le ha enviado nada al cliente.</p>')),
            ]),
            Tab::make(__('clarto.valoraciones.secciones.enlaces'))->icon('heroicon-m-link')->schema([
                TextEntry::make('enlaces')->hiddenLabel()->extraAttributes(['style' => 'white-space: pre-line'])
                    ->state(fn (ValuationRequest $record): string => $record->reportLinks()->with('run')->limit(20)->get()
                        ->map(fn (\App\Valuations\ReportLink $l): string => '#'.$l->getKey().' · cálculo n.º '.$l->run?->number.' · '.$l->state().' · creado '.$l->created_at?->timezone('Europe/Madrid')->format('d/m/Y H:i')
                            .' ('.$l->origin.') · caduca '.$l->expires_at->timezone('Europe/Madrid')->format('d/m/Y').' · aperturas '.$l->opens
                            .($l->ghl_at ? ' · en GHL' : '').($l->revoked_at ? ' · revocado '.$l->revoked_at->timezone('Europe/Madrid')->format('d/m/Y H:i') : '')
                            .' · huella '.substr($l->code_hash, 0, 8))
                        ->implode("\n") ?: 'Sin enlaces cortos todavía.'),
            ]),
            Tab::make('GoHighLevel')->icon('heroicon-m-arrow-up-tray')->schema([
                Section::make('GoHighLevel')->columns(3)->schema([
                    TextEntry::make('ghl_status')->label(__('clarto.valoraciones.campos.estado'))->formatStateUsing(fn (string $state): string => __('clarto.valoraciones.ghl.'.$state)),
                    TextEntry::make('ghl_opportunity_id')->label(__('clarto.valoraciones.campos.oportunidad'))->placeholder('—'),
                    TextEntry::make('ghl_synced_at')->label(__('clarto.valoraciones.campos.sincronizada'))->dateTime('d/m/Y H:i')->placeholder('—'),
                    TextEntry::make('ghl_error')->label(__('clarto.valoraciones.campos.error'))->columnSpanFull()->color('danger')->visible(fn (ValuationRequest $record): bool => filled($record->ghl_error)),
                    // WhatsApp nurture of this contact (B.3 v2, sent by Liberu): plan and every planned message with its state.
                    TextEntry::make('nutricion_whatsapp')->label('Nutrición por WhatsApp')->columnSpanFull()->extraAttributes(['style' => 'white-space: pre-line'])
                        ->state(fn (ValuationRequest $record): string => \App\Acquisition\NurturePlan::query()->where('contact_id', (string) $record->ghl_contact_id)->latest('id')->limit(3)->get()
                            ->map(fn ($plan): string => 'Plan '.$plan->rama.' · '.$plan->estado.($plan->motivo ? ' ('.$plan->motivo.')' : '').' · desde '.$plan->started_at?->format('d/m/Y')."\n"
                                .$plan->slots->map(fn ($s): string => '   '.strtoupper(str_replace('_', '-', $s->codigo)).' · '.$s->send_after->timezone('Europe/Madrid')->format('d/m H:i').' · '.$s->estado.($s->motivo ? ' · '.$s->motivo : ''))->implode("\n"))
                            ->implode("\n") ?: '—'),
                ]),
            ]),
        ])]);
    }

    /**
     * What the client was sent for this request (e-mail and WhatsApp), newest first, as the communications register keeps it.
     *
     * @return list<array{canal: string, a: string, fecha: string, estado: string, asunto: string, texto: string}>
     */
    public static function sentMessages(ValuationRequest $request): array
    {
        return \App\Models\Communication::query()->withoutGlobalScopes()->where('related_type', $request->getMorphClass())->where('related_id', $request->getKey())
            ->where('direction', \App\Models\Communication::OUT)->latest('id')->limit(30)->get()
            ->map(fn ($c): array => [
                'canal' => $c->channel === 'email' ? 'Correo' : 'WhatsApp', 'a' => (string) ($c->channel === 'email' ? $c->email : $c->phone),
                'fecha' => (string) $c->created_at?->timezone('Europe/Madrid')->format('d/m/Y H:i'), 'estado' => (string) $c->status,
                'asunto' => (string) $c->subject, 'texto' => trim(strip_tags((string) $c->body)),
            ])->values()->all();
    }

    /** @param list<array{0: string, 1: string}> $rows */
    private static function rowsTable(array $rows): HtmlString
    {
        return new HtmlString($rows === [] ? '' : '<table class="w-full text-sm"><tbody>'.collect($rows)->map(fn (array $r): string => '<tr class="border-b"><th class="py-1 pr-4 text-left font-medium align-top" style="width:35%">'.e($r[0]).'</th><td class="py-1">'.nl2br(e($r[1])).'</td></tr>')->implode('').'</tbody></table>');
    }
    public static function getPages(): array
    {
        return ['index' => ManageValuationRequests::route('/')];
    }

    private static function deliveryColor(string $status): string
    {
        return ['enviado' => 'success', 'abierto' => 'success', 'error' => 'danger', 'rebotado' => 'danger', 'linea_no_vinculada' => 'warning', 'sin_whatsapp' => 'warning'][$status] ?? 'gray';
    }

    /** @param array<string, mixed> $channel */
    private static function deliveryLine(array $channel): string
    {
        return __('clarto.valoraciones.envio.estados.'.$channel['estado']).(filled($channel['fecha'] ?? null) ? ' · '.substr((string) $channel['fecha'], 0, 16) : '')
            .(($channel['intentos'] ?? 0) > 1 ? ' · '.$channel['intentos'].' intentos' : '').(filled($channel['error'] ?? null) ? ' · '.$channel['error'] : '');
    }

    private static function color(string $status): string
    {
        return ['estimada' => 'success', 'revision' => 'warning', 'error' => 'danger'][$status] ?? 'gray';
    }
}
