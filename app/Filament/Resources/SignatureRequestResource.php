<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Collaborators\Collaborator;
use App\Filament\Collaborators\CollaboratorUi;
use App\Filament\Resources\SignatureRequestResource\Pages;
use App\Filament\Widgets\SignaturesPending;
use App\Models\User;
use App\Signing\FormTemplate;
use App\Signing\SignatureDocument;
use App\Signing\SignatureRequest;
use App\Signing\SignatureSigner;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/** Documents sent for signature: state per request and per signer, signed PDF and evidence (staff only). */
final class SignatureRequestResource extends Resource
{
    protected static ?string $model = SignatureRequest::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-pencil-square';

    protected static ?string $slug = 'firmas';

    protected static ?int $navigationSort = 41;

    public static function canViewAny(): bool
    {
        return FormTemplateResource::staff();
    }

    public static function canView(Model $record): bool
    {
        return FormTemplateResource::staff();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function isScopedToTenant(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_groups.instructions_media');
    }

    public static function getNavigationLabel(): string
    {
        return __('Signatures');
    }

    /** How many documents someone still has to sign (company of the panel). */
    public static function getNavigationBadge(): ?string
    {
        $n = SignaturesPending::query()->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getModelLabel(): string
    {
        return __('signature request');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Signatures');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Document'))->columns(3)->schema([
                TextEntry::make('title')->label(__('Title'))->columnSpan(2),
                TextEntry::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state): string => __(SignatureRequest::STATUSES[$state][0] ?? $state))
                    ->color(fn (string $state): string => SignatureRequest::STATUSES[$state][1] ?? 'gray'),
                TextEntry::make('template_key')->label(__('Form'))->placeholder(__('Attached PDF'))
                    ->formatStateUsing(fn (SignatureRequest $r): string => $r->template_key.' · v'.$r->template_version),
                TextEntry::make('signature_level')->label(__('Signature level'))->formatStateUsing(fn (string $state): string => __(FormTemplate::LEVELS[$state] ?? $state)),
                TextEntry::make('driver')->label(__('Provider'))->formatStateUsing(fn (SignatureRequest $r): string => $r->driver === 'simulado' ? __('Simulation (nothing was sent)') : 'DocuSeal · '.$r->environment.' · #'.$r->provider_submission_id),
                TextEntry::make('party_id')->label(__('Owner'))->formatStateUsing(fn ($state): string => Party::query()->find($state)?->name ?? '—')->placeholder('—'),
                TextEntry::make('property_id')->label(__('Property'))->formatStateUsing(fn ($state): string => Property::query()->find($state)?->reference() ?? '—')->placeholder('—'),
                TextEntry::make('instruction_id')->label(__('Mandate'))->formatStateUsing(fn ($state): string => '#'.$state)->placeholder('—'),
                TextEntry::make('collaborator_id')->label(__('Collaborator'))->formatStateUsing(fn ($state): string => Collaborator::query()->find($state)?->name ?? '—')->placeholder('—'),
                TextEntry::make('sent_at')->label(__('Sent'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->placeholder('—'),
                TextEntry::make('completed_at')->label(__('Signed'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->placeholder('—'),
                TextEntry::make('expires_at')->label(__('Expires'))->dateTime('d/m/Y', 'Europe/Madrid')->placeholder(__('Does not expire')),
                TextEntry::make('reminders')->label(__('Automatic reminders (DocuSeal)'))
                    ->state(fn (SignatureRequest $r): string => $r->sent_at === null || $r->isFinal() ? '—' : (collect((array) config('firma.docuseal.reminder_days', []))
                        ->map(fn ($d): string => $r->sent_at->copy()->addDays((int) $d)->timezone('Europe/Madrid')->format('d/m').($r->sent_at->copy()->addDays((int) $d)->isPast() ? ' ✓' : ''))
                        ->implode(' · ') ?: '—')),
                TextEntry::make('replaces_id')->label(__('Corrects the send'))->placeholder('—')
                    ->formatStateUsing(fn ($state): string => '#'.$state)->url(fn (SignatureRequest $r): ?string => $r->replaces_id ? self::getUrl('view', ['record' => $r->replaces_id]) : null),
                TextEntry::make('reconciled_at')->label(__('Last checked with the provider'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->placeholder('—'),
                TextEntry::make('document_sha256')->label(__('SHA-256 of the PDF sent'))->fontFamily('mono')->columnSpanFull(),
                TextEntry::make('template_snapshot.texto')->label(__('plantillas.texto_propio'))->columnSpanFull()->visible(fn (SignatureRequest $r): bool => filled($r->template_snapshot['texto'] ?? null))
                    ->state(fn (SignatureRequest $r): string => trans_choice('plantillas.texto_propio_n', count([...$r->template_snapshot['texto']['parrafo'], ...$r->template_snapshot['texto']['cabecera']]))
                        .(($who = User::query()->find($r->template_snapshot['texto']['por'] ?? null)?->name) === null ? '' : ' · '.$who)),
                TextEntry::make('last_error')->label(__('Error'))->color('danger')->columnSpanFull()->visible(fn (SignatureRequest $r): bool => filled($r->last_error)),
            ]),
            Section::make(__('Signers'))->schema([
                RepeatableEntry::make('signers')->hiddenLabel()->columns(4)->schema([
                    TextEntry::make('name')->label(__('Name'))->formatStateUsing(fn (SignatureSigner $s): string => $s->name.' · '.$s->role),
                    TextEntry::make('email')->label(__('Contact'))->formatStateUsing(fn (SignatureSigner $s): string => trim($s->email.' '.($s->phone ? '+'.$s->phone : '')))->placeholder('—'),
                    TextEntry::make('status')->label(__('Status'))->badge()->formatStateUsing(fn (string $state): string => __(SignatureSigner::STATUSES[$state] ?? $state))
                        ->color(fn (string $state): string => ['firmado' => 'success', 'visto' => 'warning', 'rechazado' => 'danger'][$state] ?? 'gray')
                        // When each step happened: sent, viewed, signed or declined.
                        ->helperText(fn (SignatureSigner $s): string => collect(['sent_at' => __('sent'), 'viewed_at' => __('viewed'), 'signed_at' => __('signed'), 'declined_at' => __('declined')])
                            ->filter(fn ($label, $col) => $s->{$col} !== null)
                            ->map(fn ($label, $col) => $label.' '.$s->{$col}->timezone('Europe/Madrid')->format('d/m H:i'))->implode(' · ')),
                    TextEntry::make('otp_verified_at')->label(__('Code by SMS (DocuSeal)'))->dateTime('d/m/Y H:i', 'Europe/Madrid')
                        ->placeholder(fn (SignatureSigner $s): string => $s->require_phone_2fa ? __('Requested, not confirmed yet') : __('Not requested')),
                    TextEntry::make('decline_reason')->label(__('Reason for declining'))->color('danger')->columnSpanFull()
                        ->visible(fn (SignatureSigner $s): bool => $s->status === 'rechazado')->placeholder(__('no reason given')),
                ]),
            ]),
            Section::make(__('Data sent'))->collapsed()->schema([
                KeyValueEntry::make('values')->hiddenLabel()->keyLabel(__('Field'))->valueLabel(__('Value')),
            ]),
            Section::make(__('Signed document and evidence'))->schema([
                RepeatableEntry::make('documents')->hiddenLabel()->columns(3)->placeholder(__('Available when everyone has signed.'))->schema([
                    TextEntry::make('kind')->label(__('Type'))->formatStateUsing(fn (string $state): string => __(SignatureDocument::KINDS[$state] ?? $state)),
                    TextEntry::make('name')->label(__('Name')),
                    TextEntry::make('sha256')->label('SHA-256')->fontFamily('mono'),
                ]),
            ]),
            Section::make(__('SMS'))->collapsed()->schema([
                RepeatableEntry::make('smsMessages')->hiddenLabel()->columns(4)->placeholder(__('No SMS sent.'))->schema([
                    TextEntry::make('created_at')->label(__('Date'))->dateTime('d/m/Y H:i', 'Europe/Madrid'),
                    TextEntry::make('kind')->label(__('Type'))->formatStateUsing(fn (string $state): string => $state === 'enlace' ? __('Signing link') : __('Reminder')),
                    TextEntry::make('to')->label(__('To'))->prefix('+'),
                    TextEntry::make('status')->label(__('Status'))->formatStateUsing(fn ($record): string => $record->status.($record->error ? ' · '.$record->error : '')),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->with(['signers', 'documents']))->columns([
            TextColumn::make('title')->label(__('Title'))->searchable()->wrap()
                ->description(fn (SignatureRequest $r): string => $r->template_key ? $r->template_key.' · v'.$r->template_version : __('Attached PDF')),
            TextColumn::make('counterpart')->label(__('With'))->state(fn (SignatureRequest $r): string => self::counterpart($r) ?? '—'),
            TextColumn::make('status')->label(__('Status'))->badge()
                ->formatStateUsing(fn (string $state): string => __(SignatureRequest::STATUSES[$state][0] ?? $state))
                ->color(fn (string $state): string => SignatureRequest::STATUSES[$state][1] ?? 'gray'),
            // Each party in signing order: «Colaborador: firmado · CLARTO: enviado».
            TextColumn::make('parties')->label(__('Each party'))->wrap()
                ->state(fn (SignatureRequest $r): string => $r->signers->map(fn (SignatureSigner $s): string => ($s->provider_role ?: $s->role).': '
                    .__(SignatureSigner::STATUSES[$s->status] ?? $s->status).($s->signed_at ? ' '.$s->signed_at->timezone('Europe/Madrid')->format('d/m H:i') : ''))->implode(' · ')),
            TextColumn::make('waiting')->label(__('Waiting for'))
                ->state(fn (SignatureRequest $r): string => $r->waitingSigner()?->name ?? '—')
                ->description(fn (SignatureRequest $r): ?string => $r->waitingSince() ? __('since :when', ['when' => $r->waitingSince()->diffForHumans()]) : null)
                ->color(fn (SignatureRequest $r): ?string => $r->waitingSince()?->lt(now()->subDays(SignaturesPending::LATE_DAYS)) ? 'danger' : null),
            TextColumn::make('sent_at')->label(__('Sent'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable(),
            TextColumn::make('completed_at')->label(__('Signed'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable()->placeholder('—'),
            TextColumn::make('driver')->label(__('Provider'))->formatStateUsing(fn (string $state): string => $state === 'simulado' ? __('simulation') : 'DocuSeal')
                ->toggleable(isToggledHiddenByDefault: true),
        ])->defaultSort('id', 'desc')
            ->filters([
                Filter::make('pending')->label(__('Only pending'))->toggle()
                    ->query(fn (Builder $query) => $query->open()),   // Filament injects by name: «$query»
                SelectFilter::make('status')->label(__('Status'))->multiple()->options(fn () => array_map(fn (array $s): string => __($s[0]), SignatureRequest::STATUSES)),
                SelectFilter::make('template_key')->label(__('Form'))
                    ->options(fn (): array => FormTemplate::query()->orderBy('name')->get()->unique('key')->pluck('name', 'key')->all()),
                SelectFilter::make('collaborator_id')->label(__('Collaborator'))
                    ->options(fn (): array => Collaborator::query()->where('team_id', CollaboratorUi::teamId())->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('signedPdf')->label(__('Signed PDF'))->icon('heroicon-m-document-check')->color('success')
                    ->visible(fn (SignatureRequest $r): bool => $r->documents->contains('kind', 'firmado'))
                    ->action(fn (SignatureRequest $r) => Storage::disk(config('firma.disk'))
                        ->download($r->documents->firstWhere('kind', 'firmado')->path, 'firmado-'.$r->getKey().'.pdf')),
            ]);
    }

    /** Who the document is with: the collaborator, otherwise the owner (and the property). */
    public static function counterpart(SignatureRequest $r): ?string
    {
        if (filled($r->collaborator_id)) {
            return Collaborator::query()->find($r->collaborator_id)?->name;
        }
        $owner = filled($r->party_id) ? Party::query()->find($r->party_id)?->name : null;
        $property = filled($r->property_id) ? Property::query()->find($r->property_id)?->reference() : null;

        return implode(' · ', array_filter([$owner, $property])) ?: null;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSignatureRequests::route('/'),
            'view' => Pages\ViewSignatureRequest::route('/{record}'),
        ];
    }
}
