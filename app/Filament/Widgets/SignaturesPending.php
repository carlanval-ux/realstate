<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\FormTemplateResource;
use App\Filament\Resources\SignatureRequestResource;
use App\Signing\SignatureRequest;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Resumen» (dashboard): documents sent for signature that someone still has to sign — who and since when — with a
 * link to each one and to the whole follow-up. Added by ClartoServiceProvider (render hook, like the mail cards).
 */
final class SignaturesPending extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    /** Days after which a pending signature is shown as late. */
    public const LATE_DAYS = 3;

    public static function canView(): bool
    {
        return FormTemplateResource::staff();
    }

    /** Open requests of the current company (and the ones without a company). */
    public static function query(): Builder
    {
        $team = Filament::getTenant()?->getKey();

        return SignatureRequest::query()->open()->with('signers')
            ->where(fn (Builder $q) => $q->whereNull('team_id')->when($team, fn (Builder $q) => $q->orWhere('team_id', $team)));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(self::query())
            ->heading(fn (): string => __('Pending signatures: :n', ['n' => self::query()->count()]))
            ->defaultSort('sent_at')->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->emptyStateHeading(__('Nothing waiting for a signature.'))->emptyStateIcon('heroicon-o-check-badge')
            ->columns([
                TextColumn::make('title')->label(__('Document'))->limit(60)->wrap()
                    ->description(fn (SignatureRequest $r): ?string => SignatureRequestResource::counterpart($r)),
                TextColumn::make('waiting')->label(__('Waiting for'))
                    ->state(fn (SignatureRequest $r): string => ($w = $r->waitingSigner()) ? $w->name.' · '.__(\App\Signing\SignatureSigner::STATUSES[$w->status] ?? $w->status) : '—'),
                TextColumn::make('since')->label(__('Since'))
                    ->state(fn (SignatureRequest $r): string => $r->waitingSince()?->diffForHumans() ?? '—')
                    ->color(fn (SignatureRequest $r): ?string => $r->waitingSince()?->lt(now()->subDays(self::LATE_DAYS)) ? 'danger' : null),
            ])
            ->recordUrl(fn (SignatureRequest $r): string => SignatureRequestResource::getUrl('view', ['record' => $r]))
            ->headerActions([Action::make('all')->label(__('Open the follow-up'))->icon('heroicon-m-arrow-top-right-on-square')->color('gray')
                ->url(fn (): string => SignatureRequestResource::getUrl('index'))]);
    }
}
