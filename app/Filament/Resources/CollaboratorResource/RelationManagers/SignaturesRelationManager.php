<?php

declare(strict_types=1);

namespace App\Filament\Resources\CollaboratorResource\RelationManagers;

use App\Filament\Resources\FormTemplateResource;
use App\Filament\Resources\SignatureRequestResource;
use App\Signing\SignatureRequest;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * The collaborator's documents sent for signature (the collaboration agreement…), with the signed PDF and the audit
 * log at hand: they stay stored with the request, on the private disk, and are downloaded from here.
 */
final class SignaturesRelationManager extends RelationManager
{
    protected static string $relationship = 'signatureRequests';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return FormTemplateResource::staff();
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Signatures');
    }

    public function table(Table $table): Table
    {
        $download = fn (string $kind, string $label, string $icon): Action => Action::make($kind)->label($label)->icon($icon)->color('gray')
            ->visible(fn (SignatureRequest $r): bool => $r->documents->contains('kind', $kind))
            ->action(fn (SignatureRequest $r) => Storage::disk(config('firma.disk'))->download($r->documents->firstWhere('kind', $kind)->path, $kind.'-'.$r->getKey().'.pdf'));

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['signers', 'documents']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('title')->label(__('Title'))->wrap(),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state): string => __(SignatureRequest::STATUSES[$state][0] ?? $state))
                    ->color(fn (string $state): string => SignatureRequest::STATUSES[$state][1] ?? 'gray'),
                TextColumn::make('waiting')->label(__('Waiting for'))->state(fn (SignatureRequest $r): string => $r->waitingSigner()?->name ?? '—'),
                TextColumn::make('sent_at')->label(__('Sent'))->dateTime('d/m/Y H:i', 'Europe/Madrid'),
                TextColumn::make('completed_at')->label(__('Signed'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->placeholder('—'),
            ])
            ->recordUrl(fn (SignatureRequest $r): string => SignatureRequestResource::getUrl('view', ['record' => $r]))
            ->recordActions([
                $download('firmado', __('Signed PDF'), 'heroicon-m-document-check'),
                $download('auditoria', __('Audit log'), 'heroicon-m-shield-check'),
            ]);
    }
}
