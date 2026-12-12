<?php

declare(strict_types=1);

namespace App\Filament;

use App\Albaranes\Albaran;
use App\Albaranes\CollectionNote;
use App\Filament\Resources\CollectionNoteResource;
use App\Filament\Resources\AlbaranResource;
use Filament\Actions\Action;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * «Prefactura» tab of the owner 360 page and of the property form: the notes (expected charges, «New note») and the
 * albaranes (statuses, invoice linked back, «New albarán»).
 */
final class AlbaranTabs
{
    public static function owner(): Tab
    {
        return self::tab('party', fn (Model $party): Collection => Albaran::query()->where('party_id', $party->getKey())->latest('service_date')->latest('id')->get(),
            fn (Model $party): Collection => CollectionNote::query()->where('party_id', $party->getKey())->latest('issued_on')->latest('id')->get());
    }

    public static function property(): Tab
    {
        return self::tab('property', fn (Model $property): Collection => Albaran::query()->where('property_id', $property->getKey())->latest('service_date')->latest('id')->get(),
            fn (Model $property): Collection => CollectionNote::query()->where('property_id', $property->getKey())->latest('issued_on')->latest('id')->get())
            ->visible(fn (?Property $record): bool => $record !== null);
    }

    /**
     * @param  callable(Model): Collection<int, Albaran>  $albaranes
     * @param  callable(Model): Collection<int, CollectionNote>  $notes
     */
    private static function tab(string $param, callable $albaranes, callable $notes): Tab
    {
        return Tab::make(__('albaranes.prefactura'))
            ->icon('heroicon-o-clipboard-document-list')
            ->schema([
                Text::make(__('albaranes.notas.plural'))->weight('bold'),
                Text::make(fn (?Model $record): HtmlString => self::notesTable($record ? $notes($record) : collect())),
                Actions::make([
                    Action::make('nota_new_'.$param)->label(__('albaranes.notas.acciones.nueva'))->icon('heroicon-m-plus')->color('gray')
                        ->url(fn (?Model $record): string => CollectionNoteResource::getUrl('create', array_filter([$param => $record?->getKey()]))),
                ]),
                Text::make(__('albaranes.plural'))->weight('bold'),
                Text::make(fn (?Model $record): HtmlString => self::table($record ? $albaranes($record) : collect())),
                Actions::make([
                    Action::make('albaran_new_'.$param)->label(__('albaranes.actions.new'))->icon('heroicon-m-plus')
                        ->url(fn (?Model $record): string => AlbaranResource::getUrl('create', array_filter([$param => $record?->getKey()]))),
                ]),
            ]);
    }

    /** @param Collection<int, CollectionNote> $notes */
    private static function notesTable(Collection $notes): HtmlString
    {
        if ($notes->isEmpty()) {
            return new HtmlString('<p class="text-sm text-gray-500">'.e(__('albaranes.notas.ninguna')).'</p>');
        }

        $colors = [CollectionNote::EXPECTED => '#b45309', CollectionNote::CONVERTED => '#15803d', CollectionNote::LOST => '#b91c1c'];
        $head = collect(['numero', 'fecha', 'concepto', 'importe', 'estado'])
            ->map(fn (string $f): string => '<th class="px-2 py-1 text-left">'.e(__('albaranes.notas.campos.'.$f)).'</th>')->implode('');
        $rows = $notes->map(fn (CollectionNote $n): string => '<tr class="border-t border-gray-200 dark:border-white/10">'
            .'<td class="px-2 py-1"><a class="text-primary-600 underline" href="'.e(CollectionNoteResource::getUrl('edit', ['record' => $n])).'">'.e($n->number).'</a></td>'
            .'<td class="px-2 py-1">'.e($n->issued_on?->format('d/m/Y')).'</td>'
            .'<td class="px-2 py-1">'.e($n->concept).'</td>'
            .'<td class="px-2 py-1">'.e($n->base_amount === null ? __('albaranes.notas.sin_importe') : number_format((float) $n->base_amount, 2, ',', '.').' € + IVA').'</td>'
            .'<td class="px-2 py-1" style="color:'.$colors[$n->status].';font-weight:600" title="'.e((string) $n->lost_reason).'">'.e(__('albaranes.notas.estados.'.$n->status)).'</td>'
            .'</tr>')->implode('');

        return new HtmlString('<table class="w-full text-sm"><thead><tr>'.$head.'</tr></thead><tbody>'.$rows.'</tbody></table>');
    }

    /** @param Collection<int, Albaran> $albaranes */
    private static function table(Collection $albaranes): HtmlString
    {
        if ($albaranes->isEmpty()) {
            return new HtmlString('<p class="text-sm text-gray-500">'.e(__('albaranes.none')).'</p>');
        }

        $colors = [Albaran::DRAFT => '#6b7280', Albaran::PENDING => '#b45309', Albaran::SENT => '#1d4ed8', Albaran::ERROR => '#b91c1c', Albaran::INVOICED => '#15803d'];
        $head = collect(['number', 'service_date', 'total', 'status', 'invoice_number', 'invoice_date'])
            ->map(fn (string $f): string => '<th class="px-2 py-1 text-left">'.e(__('albaranes.fields.'.$f)).'</th>')->implode('');
        $rows = $albaranes->map(fn (Albaran $a): string => '<tr class="border-t border-gray-200 dark:border-white/10">'
            .'<td class="px-2 py-1"><a class="text-primary-600 underline" href="'.e(AlbaranResource::getUrl('edit', ['record' => $a])).'">'.e($a->number).'</a></td>'
            .'<td class="px-2 py-1">'.e($a->service_date?->format('d/m/Y')).'</td>'
            .'<td class="px-2 py-1">'.e(number_format((float) $a->total, 2, ',', '.')).' €</td>'
            .'<td class="px-2 py-1" style="color:'.$colors[$a->status].';font-weight:600" title="'.e((string) $a->last_error).'">'.e($a->statusLabel()).'</td>'
            .'<td class="px-2 py-1">'.e($a->invoice_number ?? '—').'</td>'
            .'<td class="px-2 py-1">'.e($a->invoice_date?->format('d/m/Y') ?? '—').'</td>'
            .'</tr>')->implode('');

        return new HtmlString('<table class="w-full text-sm"><thead><tr>'.$head.'</tr></thead><tbody>'.$rows.'</tbody></table>');
    }
}
