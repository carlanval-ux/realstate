<?php

declare(strict_types=1);

namespace App\Filament\Intelligence\StudyResource\RelationManagers;

use App\Filament\Intelligence\StudyReport;
use App\Filament\Intelligence\StudyResource;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\Studies\StudyCalculator;
use App\Intelligence\Studies\StudyFlow;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * The comparables of a study (#188, #193): each observed offer or closing with its price, surface, €/m², date, source,
 * link and provenance. Whoever may manage them excludes one with a reason or includes it back; the study then returns
 * to «borrador» and must be recalculated. Nothing here is an estimate: block 4 shows observations only.
 */
final class ComparablesRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('inteligencia_pantallas.comparables.titulo');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Study && $ownerRecord->tipo !== 'inversion';
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.comparables.'.$key);
        $row = fn (StudyItem $item): ?Model => $item->listing ?? $item->transaction;
        $surface = fn (StudyItem $item): ?float => ($r = $row($item)) ? (float) ($r->superficie_construida ?? $r->superficie_util ?? 0) ?: null : null;
        $study = fn (): Study => $this->getOwnerRecord();
        $manage = fn (): bool => StudyResource::editable($study()) && StudyFlow::canManageComparables($study(), auth()->user());

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['listing.source', 'transaction.source']))
            ->columns([
                TextColumn::make('tipo')->label($t('tipo_col'))->badge()
                    ->state(fn (StudyItem $item): string => $item->listing_id ? $t('oferta') : $t('cierre'))
                    ->color(fn (StudyItem $item): string => $item->listing_id ? 'gray' : 'success'),
                TextColumn::make('precio')->label($t('precio'))
                    ->state(fn (StudyItem $item): string => StudyReport::euros($row($item)?->precio)),
                TextColumn::make('superficie')->label($t('superficie'))
                    ->state(fn (StudyItem $item): string => ($s = $surface($item)) ? number_format($s, 0, ',', '.').' m²' : '—')
                    ->description(fn (StudyItem $item): ?string => ($r = $row($item)) && $r->superficie_construida === null && $r->superficie_util !== null ? $t('util') : null),
                TextColumn::make('eur_m2')->label('€/m²')
                    ->state(fn (StudyItem $item): string => ($s = $surface($item)) && $row($item)?->precio ? number_format((float) $row($item)->precio / $s, 0, ',', '.').' €/m²' : '—'),
                TextColumn::make('fecha')->label($t('fecha'))
                    ->state(fn (StudyItem $item): string => ($d = $item->listing?->publicado_en ?? $item->transaction?->fecha_cierre) ? $d->format('d/m/Y') : '—'),
                TextColumn::make('fuente')->label($t('fuente'))->html()
                    ->state(fn (StudyItem $item): HtmlString => self::source($row($item))),
                TextColumn::make('procedencia')->label($t('procedencia'))->html()
                    ->state(fn (StudyItem $item): HtmlString => new HtmlString(StudyReport::provenanceBadge((string) ($row($item)?->procedencia?->value ?? 'observado')))),
                IconColumn::make('incluido')->label($t('incluido'))->boolean(),
                TextColumn::make('puntuacion')->label($t('similitud'))->placeholder('—')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 0, ',', '.').' / 100'),
                TextColumn::make('motivo')->label($t('motivo'))->wrap()->placeholder('—'),
                TextColumn::make('revisar')->label(__('inteligencia_pantallas.resultado.revisar'))->wrap()->placeholder('—')->color('warning')
                    ->state(fn (StudyItem $item): ?string => ($text = self::review($study(), $item)) !== null ? StudyReport::comparableNames($text) : null),
            ])
            ->filters([TernaryFilter::make('incluido')->label($t('incluido'))])
            ->recordActions([
                Action::make('excluir')->label($t('excluir'))->icon('heroicon-m-minus-circle')->color('danger')
                    ->visible(fn (StudyItem $record): bool => $record->incluido && $manage())
                    ->schema([Textarea::make('motivo')->label($t('motivo'))->required()->maxLength(500)->helperText($t('motivo_ayuda'))])
                    ->action(fn (StudyItem $record, array $data) => $this->toggle($record, false, $data['motivo'])),
                Action::make('incluir')->label($t('incluir'))->icon('heroicon-m-plus-circle')->color('success')
                    ->visible(fn (StudyItem $record): bool => ! $record->incluido && $manage()
                        && ! ($study()->tipo === 'valoracion' && StudyCalculator::withheldFromValue($record) !== null))
                    ->action(fn (StudyItem $record) => $this->toggle($record, true, null)),
            ])
            ->emptyStateHeading($t('vacio'))
            ->emptyStateDescription($t('vacio_ayuda'))
            ->defaultSort('id');
    }

    private function toggle(StudyItem $item, bool $included, ?string $reason): void
    {
        try {
            StudyFlow::toggleComparable($item, auth()->user(), $included, $reason);
        } catch (AuthorizationException|DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }
        Notification::make()->success()->title(__('inteligencia_pantallas.avisos.recalcular'))->send();
        $this->redirect(StudyResource::getUrl('edit', ['record' => $this->getOwnerRecord()]));
    }

    /** What the valuation engine (block 3) asks to check about this comparable (an €/m² far from the rest in a small sample), from the last calculation. */
    private static function review(Study $study, StudyItem $item): ?string
    {
        $row = collect((array) data_get($study->resultado, 'valoracion.comparables', []))->firstWhere('id', StudyCalculator::comparableId($item));

        return is_array($row) && is_string($row['revisar'] ?? null) ? $row['revisar'] : null;
    }

    /** «Idealista · ver anuncio» or «CLARTO (manual) · …»: the source and, when typed, the link to check it. */
    private static function source(?Model $row): HtmlString
    {
        if ($row === null) {
            return new HtmlString('—');
        }
        $name = data_get($row->atributos, 'fuente') ?: ($row->source?->nombre ?? '—');
        $manual = data_get($row->atributos, 'alta') === 'manual' ? ' <span class="text-xs text-gray-500">('.e(__('inteligencia_pantallas.comparables.manual')).')</span>' : '';
        $link = data_get($row->atributos, 'enlace');
        $link = is_string($link) && preg_match('#^https?://#i', $link)
            ? ' · <a href="'.e($link).'" target="_blank" rel="noopener noreferrer" class="text-primary-600 underline">'.e(__('inteligencia_pantallas.comparables.ver')).'</a>'
            : '';

        return new HtmlString(e((string) $name).$manual.$link);
    }
}
