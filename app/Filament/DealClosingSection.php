<?php

declare(strict_types=1);

namespace App\Filament;

use App\Models\DealClosing;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Support\HtmlString;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource;

/**
 * «Cierre de la operación» on the property's «Detalles» tab: arras, deed or rental contract, final price and the fees
 * charged to each side, plus «Arras perdidas» (sale mandate, clause 2.3). Saved by its own buttons, never by the
 * property form, so it does not depend on saving the rest of the card. Earlier attempts are listed, never edited.
 */
final class DealClosingSection
{
    public static function section(): Section
    {
        return Section::make(__('estadisticas.cierre.titulo'))->description(__('estadisticas.cierre.ayuda'))
            ->visible(fn (?Property $record): bool => $record !== null)
            ->schema([
                Text::make(fn (?Property $record): HtmlString => self::summary($record)),
                Actions::make([self::editAction(), self::forfeitAction()])->key('clarto_cierre'),
            ]);
    }

    public static function editAction(): Action
    {
        $x = fn (string $key): string => __('estadisticas.cierre.'.$key);
        $isSale = fn (?Property $record): bool => $record !== null && DealClosing::operationFor($record) === DealClosing::SALE;
        $euros = fn (string $name, string $label) => TextInput::make($name)->label($label)->numeric()->minValue(0)->maxValue(999999999)->suffix('€');

        return Action::make('clarto_deal_closing')->label($x('registrar'))->icon('heroicon-o-flag')
            ->modalHeading($x('titulo'))->modalDescription($x('modal_ayuda'))
            ->fillForm(fn (Property $record): array => DealClosing::current($record)?->only(['deposit_on', 'completion_on', 'final_price', 'fee_owner', 'fee_buyer', 'notes'])
                ?? ['final_price' => $record->price, 'fee_owner' => DealClosing::resaleOwnerFee($record)['due'] ?? null])
            ->schema(fn (Property $record): array => [
                DatePicker::make('deposit_on')->label($x('arras'))->native(false)->displayFormat('d/m/Y')->visible($isSale($record))->helperText($x('arras_ayuda')),
                DatePicker::make('completion_on')->label($isSale($record) ? $x('escritura') : $x('contrato'))->native(false)->displayFormat('d/m/Y'),
                $euros('final_price', $x('precio_final')),
                $euros('fee_owner', $x('honorarios_propiedad'))->helperText(trim(self::resaleText($record).' '.$x('sin_iva'))),
                $euros('fee_buyer', $isSale($record) ? $x('honorarios_comprador') : $x('honorarios_inquilino'))->helperText($x('sin_iva')),
                Textarea::make('notes')->label($x('notas'))->rows(2)->maxLength(2000),
            ])
            ->action(function (array $data, Property $record): void {
                $closing = DealClosing::current($record) ?? new DealClosing(['team_id' => $record->team_id, 'property_id' => $record->getKey(),
                    'operation' => DealClosing::operationFor($record), 'listed_price' => $record->price, 'created_by' => auth()->id()]);
                $closing->fill($data + ['updated_by' => auth()->id()])->save();
                Notification::make()->success()->title(__('estadisticas.cierre.guardado'))->send();
            });
    }

    public static function forfeitAction(): Action
    {
        $x = fn (string $key): string => __('estadisticas.cierre.'.$key);

        return Action::make('clarto_deal_forfeit')->label($x('arras_perdidas'))->icon('heroicon-o-arrow-uturn-left')->color('danger')
            ->visible(fn (?Property $record): bool => $record !== null && ($c = DealClosing::current($record)) !== null && $c->deposit_on !== null && $c->completion_on === null)
            ->modalHeading($x('arras_perdidas'))->modalDescription($x('arras_perdidas_ayuda'))
            ->fillForm(fn (Property $record): array => ['forfeited_on' => now()->toDateString(), 'owner_refund' => DealClosing::suggestedRefund(DealClosing::current($record))])
            ->schema([
                DatePicker::make('forfeited_on')->label($x('fecha_perdida'))->native(false)->displayFormat('d/m/Y')->required()->maxDate(now()),
                TextInput::make('owner_refund')->label($x('devolucion'))->numeric()->minValue(0)->suffix('€')->helperText($x('devolucion_ayuda')),
            ])
            ->action(function (array $data, Property $record): void {
                DealClosing::current($record)?->forfeit(CarbonImmutable::parse($data['forfeited_on']), is_numeric($data['owner_refund'] ?? null) ? (float) $data['owner_refund'] : null, auth()->id());
                Notification::make()->success()->title(__('estadisticas.cierre.perdidas_guardado'))->send();
            });
    }

    /** After «Vendido» or «Alquilado» from the panel: a reminder to fill in the closing when it is missing (never required). */
    public static function suggest(Property $property): void
    {
        $status = $property->status instanceof \BackedEnum ? $property->status->value : (string) $property->status;
        if (! in_array($status, ['sold', 'let'], true) || ! auth()->check() || Filament::getCurrentPanel()?->getId() !== 'admin'
            || DealClosing::current($property)?->completion_on !== null) {
            return;
        }
        Notification::make()->warning()->persistent()->title(__('estadisticas.cierre.sugerencia'))->body(__('estadisticas.cierre.sugerencia_ayuda'))
            ->actions([Action::make('abrir')->label(__('estadisticas.cierre.registrar'))->button()
                ->url(rescue(fn () => PropertyResource::getUrl('edit', ['record' => $property]), '#', report: false))])
            ->send();
    }

    /** «Honorarios X − 50 % ya conservado Y = Z por cobrar» (clause 2.3), or '' when there is no discount. */
    public static function resaleText(?Property $record): string
    {
        $fee = $record === null || DealClosing::current($record) !== null ? null : DealClosing::resaleOwnerFee($record);
        $money = fn (float $v): string => number_format($v, 2, ',', '.').' €';

        return $fee === null ? '' : __('estadisticas.cierre.descuento_reventa', ['total' => $money($fee['full']), 'conservado' => $money($fee['kept']), 'cobrar' => $money($fee['due'])]);
    }

    private static function summary(?Property $record): HtmlString
    {
        $closings = $record === null ? collect() : DealClosing::query()->where('property_id', $record->getKey())->orderByDesc('id')->get();
        if ($closings->isEmpty()) {
            return new HtmlString('<p class="text-sm text-gray-500">'.e(__('estadisticas.cierre.ninguno')).'</p>');
        }
        $date = fn ($d): string => $d?->format('d/m/Y') ?? '—';
        $money = fn ($v): string => $v === null ? '—' : number_format((float) $v, 2, ',', '.').' €';
        $x = fn (string $key, array $r = []): string => __('estadisticas.cierre.'.$key, $r);

        $resale = self::resaleText($record);

        return new HtmlString(($resale === '' ? '' : '<p class="mb-2 text-sm font-medium">'.e($resale).'</p>').'<ul class="space-y-2 text-sm">'.$closings->map(fn (DealClosing $c): string => '<li'.($c->forfeited_on ? ' class="text-gray-500"' : '').'>'
            .'<span class="font-medium">'.e($c->forfeited_on ? $x('estado_perdidas', ['fecha' => $date($c->forfeited_on), 'importe' => $money($c->owner_refund)])
                : ($c->completion_on ? $x('estado_cerrada') : $x('estado_en_curso'))).'</span> · '
            .e(($c->operation === DealClosing::SALE ? $x('arras').': '.$date($c->deposit_on).' · '.$x('escritura') : $x('contrato')).': '.$date($c->completion_on)).' · '
            .e($x('precio_final').': '.$money($c->final_price).' · '.$x('honorarios_propiedad').': '.$money($c->fee_owner).' · '
                .($c->operation === DealClosing::SALE ? $x('honorarios_comprador') : $x('honorarios_inquilino')).': '.$money($c->fee_buyer))
            .'</li>')->implode('').'</ul>');
    }
}
