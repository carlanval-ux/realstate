<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Pages\InboundMailInbox;
use App\InboundMail\InboundMail;
use App\InboundMail\InboundMailAccess;
use App\InboundMail\InboundMails;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * «Resumen» (dashboard): e-mails waiting for an answer — the viewer's own, plus unassigned ones for whoever sees the
 * whole inbox — with «Ver», «Responder» and «Asignar» right there. Added by ClartoInboundMailServiceProvider.
 */
final class InboundMailPendingTable extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    /** Inbox module on and the viewer can open «Correo entrante» in the current company. */
    public static function shows(): bool
    {
        return InboundMails::refusal() === null && InboundMailAccess::canOpen(auth()->user(), Filament::getTenant()?->getKey());
    }

    public static function canView(): bool
    {
        return self::shows();
    }

    /** Where the counter and «Abrir la bandeja» go: the whole inbox, or one's own tray. */
    public static function inboxUrl(): string
    {
        return InboundMailInbox::getUrl(['bandeja' => InboundMailAccess::canView(auth()->user(), Filament::getTenant()?->getKey()) ? 'entrada' : 'mios']);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(InboundMails::pendingFor(auth()->user(), Filament::getTenant()?->getKey())->with('assignee:id,name'))
            ->heading(__('correo.resumen.titulo'))
            ->defaultSort('id', 'desc')->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->emptyStateHeading(__('correo.resumen.vacio'))->emptyStateIcon('heroicon-o-envelope-open')
            ->columns([
                TextColumn::make('from_email')->label(__('correo.campo.de'))->state(fn (InboundMail $record) => $record->from_name ?: $record->from_email)
                    ->description(fn (InboundMail $record) => $record->from_name ? $record->from_email : null),
                TextColumn::make('subject')->label(__('correo.campo.asunto'))->limit(70)->wrap()->placeholder(__('correo.sin_asunto')),
                TextColumn::make('created_at')->label(__('correo.campo.recibido'))->dateTime('d/m/Y H:i', 'Europe/Madrid'),
                TextColumn::make('assigned_to')->label(__('correo.campo.asignado'))->state(fn (InboundMail $record) => $record->assignee?->name ?? __('correo.resumen.sin_asignar')),
            ])
            ->headerActions([Action::make('inbox')->label(__('correo.resumen.ir'))->icon('heroicon-m-arrow-top-right-on-square')->color('gray')->url(fn () => self::inboxUrl())])
            ->recordAction('view')
            ->recordActions([InboundMailInbox::viewAction()->iconButton()->tooltip(__('correo.accion.ver')),
                InboundMailInbox::replyAction()->iconButton()->tooltip(__('correo.accion.responder')),
                InboundMailInbox::moreActions([InboundMailInbox::forwardAction(), InboundMailInbox::assignAction()])]);
    }
}
