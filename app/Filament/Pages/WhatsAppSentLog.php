<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Collaborators\Collaborator;
use App\Documents\ClientFiles;
use App\Filament\Owners\OwnerResource;
use App\Models\Communication;
use App\WhatsApp\Waha;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\PartiesFilament\Resources\PartyResource;

/**
 * «WhatsApp enviados»: every WhatsApp the panel sent (valuation reports, nurture, lead closing, weekly report, the
 * client record…), like an SMS outbox. Read from the shared log (clarto_communications); the inbound conversation is
 * GoHighLevel's.
 */
final class WhatsAppSentLog extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-paper-airplane';

    protected static ?string $slug = 'whatsapp-enviados';

    protected static ?int $navigationSort = 2;

    public static function getNavigationLabel(): string
    {
        return __('chat_whatsapp.enviados.title');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_groups.people_relationships');
    }

    public function getTitle(): string
    {
        return __('chat_whatsapp.enviados.title');
    }

    public static function canAccess(): bool
    {
        return filled(auth()->user()?->current_team_id);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('chat_whatsapp.enviados.'.$key);
        $origins = (array) __('chat_whatsapp.enviados.origins');
        $statuses = (array) __('chat_whatsapp.enviados.statuses');

        return $table
            ->query(Communication::query()->with(['party', 'related', 'author:id,name'])
                ->where('team_id', auth()->user()?->current_team_id)->where('channel', 'whatsapp')->where('direction', Communication::OUT))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading($t('empty'))
            ->emptyStateDescription($t('empty_help'))
            ->columns([
                TextColumn::make('created_at')->label($t('date'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable(),
                TextColumn::make('recipient')->label($t('recipient'))
                    ->state(fn (Communication $record): string => self::recipientName($record) ?? (string) $record->phone)
                    ->description(fn (Communication $record): ?string => self::recipientName($record) !== null ? $record->phone : null)
                    ->url(fn (Communication $record): ?string => self::partyUrl($record->party))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q) => $q
                        ->where('phone', 'like', '%'.preg_replace('/\D+/', '', $search).'%')
                        ->orWhereHas('party', fn (Builder $p) => $p->where('name', 'like', '%'.$search.'%')))),
                TextColumn::make('source')->label($t('origin'))
                    ->formatStateUsing(fn (?string $state): string => $origins[$state] ?? (string) $state)
                    ->description(fn (Communication $record): ?string => $record->author ? __('chat_whatsapp.enviados.by', ['name' => $record->author->name]) : null)
                    ->url(fn (Communication $record): ?string => self::relatedUrl($record)),
                TextColumn::make('body')->label($t('text'))->limit(140)->wrap()->searchable()
                    ->tooltip(fn (Communication $record): string => (string) $record->body),
                TextColumn::make('status')->label($t('status'))->badge()
                    ->formatStateUsing(fn (string $state): string => $statuses[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'error' => 'danger', 'pendiente' => 'warning', 'leido', 'entregado' => 'success', default => 'info',
                    })
                    ->description(fn (Communication $record): ?string => $record->status !== 'error' ? null
                        : (Waha::notOnWhatsApp($record->error) ? $t('no_whatsapp') : $record->error)),
            ])
            ->filters([
                SelectFilter::make('source')->label($t('origin'))->multiple()->options($origins),
                SelectFilter::make('status')->label($t('status'))->options($statuses),
                Filter::make('dates')->label($t('dates'))
                    ->schema([DatePicker::make('from')->label($t('from')), DatePicker::make('until')->label($t('until'))])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $d) => $q->where('created_at', '>=', Carbon::parse($d, 'Europe/Madrid')->startOfDay()->utc()))
                        ->when($data['until'] ?? null, fn (Builder $q, string $d) => $q->where('created_at', '<=', Carbon::parse($d, 'Europe/Madrid')->endOfDay()->utc()))),
            ]);
    }

    /** The client, or the person of the linked record (valuation contact, collaborator, partner…). */
    private static function recipientName(Communication $c): ?string
    {
        $r = $c->related;

        return $c->party?->name ?? data_get($r, 'contact.nombre') ?? data_get($r, 'collaborator.name') ?? data_get($r, 'user.name')
            ?? ($r instanceof Collaborator ? $r->name : null);
    }

    /** Owner 360 when the contact is an owner, else the contact's record. */
    private static function partyUrl(?Party $party): ?string
    {
        if ($party === null) {
            return null;
        }

        return ClientFiles::url(OwnerResource::getEloquentQuery()->whereKey($party->getKey())->exists() ? OwnerResource::class : PartyResource::class, $party);
    }

    private static function relatedUrl(Communication $c): ?string
    {
        $resource = $c->related ? Filament::getModelResource($c->related) : null;

        return $resource ? ClientFiles::url($resource, $c->related) : null;
    }
}
