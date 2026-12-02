<?php

declare(strict_types=1);

namespace App\Filament\Communications;

use App\Collaborators\Collaborator;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Model;
use Liberu\RealEstate\Parties\Models\Party;

/**
 * Where the WhatsApp window (WhatsAppChat) goes: a section on a contact's record (EditParty), a tab on the owner 360
 * page (OwnerProfileSections) and a tab on the collaborator's record (CollaboratorResource). Client record = Party, or
 * Instruction (its owner), like CommunicationsUi.
 */
final class WhatsAppChatUi
{
    /** «WhatsApp» section below a contact's form. A page's content schema has no record: pass it. */
    public static function clientSection(?Model $for = null): Section
    {
        return Section::make(__('chat_whatsapp.title'))->icon('heroicon-o-chat-bubble-left-right')->collapsible()
            ->visible(fn (?Model $record): bool => self::subject(WhatsAppChat::CLIENT, $for ?? $record) !== null)
            ->schema([self::window(WhatsAppChat::CLIENT, $for)]);
    }

    /** «WhatsApp» tab of the owner 360 page. */
    public static function clientTab(): Tab
    {
        return self::tab(WhatsAppChat::CLIENT);
    }

    /** «WhatsApp» tab of the collaborator's record (edit only). */
    public static function collaboratorTab(): Tab
    {
        return self::tab(WhatsAppChat::COLLABORATOR)->id('whatsapp')->key('whatsapp', isInheritable: false)->visibleOn('edit');
    }

    private static function tab(string $kind): Tab
    {
        return Tab::make(__('chat_whatsapp.title'))->icon('heroicon-o-chat-bubble-left-right')
            ->badge(fn (?Model $record): ?int => ($who = self::subject($kind, $record)) && ($n = WhatsAppChat::unread($who)) > 0 ? $n : null)
            ->schema([self::window($kind)]);
    }

    private static function window(string $kind, ?Model $for = null): Livewire
    {
        return Livewire::make(WhatsAppChat::class, fn (?Model $record): array => ['kind' => $kind, 'recordId' => (int) self::subject($kind, $for ?? $record)?->getKey()])
            ->key(fn (?Model $record): string => 'whatsapp-chat-'.$kind.'-'.self::subject($kind, $for ?? $record)?->getKey())
            ->visible(fn (?Model $record): bool => self::subject($kind, $for ?? $record) !== null);
    }

    private static function subject(string $kind, ?Model $record): Party|Collaborator|null
    {
        if ($kind === WhatsAppChat::COLLABORATOR) {
            return $record instanceof Collaborator && $record->exists ? $record : null;
        }

        return CommunicationsUi::party($record);
    }
}
