<?php

declare(strict_types=1);

namespace App\Filament\Owners;

use App\Owners\OwnerProfile;
use App\Owners\Responsible;
use App\Support\StatusLabel;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Persona responsable» in the panel (App\Owners\Responsible): the field and the quick assignment in the owner file, and
 * the «Responsable» column, filter and CSV export of the owners and properties lists (for statistics per person).
 */
final class ResponsibleUi
{
    private const NONE = 'sin_asignar';

    private static function teamId(): int|string|null
    {
        return Filament::getTenant()?->getKey() ?? auth()->user()?->current_team_id;
    }

    private static function fallbackName(): string
    {
        return (string) (Responsible::fallback(self::teamId())?->name ?? '—');
    }

    /** The select of the owner form (inside the clartoOwnerProfile relationship group). */
    public static function field(): Select
    {
        return Select::make('responsible_user_id')->label(__('propietarios.responsable.campo'))
            ->options(fn (): array => Responsible::options(self::teamId()))->searchable()->placeholder(__('propietarios.responsable.sin_asignar'))
            ->helperText(fn (): string => __('propietarios.responsable.ayuda', ['name' => self::fallbackName()]));
    }

    /** «Persona responsable» on the owner file's main tab, with its own «Asignar responsable». */
    public static function entry(): TextEntry
    {
        return TextEntry::make('s_responsible')->label(__('propietarios.responsable.campo'))
            ->state(fn (Party $record): string => self::name($record))
            ->hintAction(self::assignAction());
    }

    public static function assignAction(): Action
    {
        return Action::make('assign_responsible')->label(__('propietarios.responsable.asignar'))->icon('heroicon-m-user-circle')
            ->visible(fn (): bool => OwnerProfile::canAccess())
            ->fillForm(fn (Party $record): array => ['responsible_user_id' => OwnerProfile::query()->where('party_id', $record->getKey())->value('responsible_user_id')])
            ->schema([self::field()])
            ->action(function (array $data, Party $record): void {
                $id = filled($data['responsible_user_id'] ?? null) ? (int) $data['responsible_user_id'] : null;
                abort_if($id !== null && ! array_key_exists($id, Responsible::options($record->team_id)), 403);
                $profile = OwnerProfile::for($record);
                $profile->responsible_user_id = $id;
                if ($profile->isDirty('responsible_user_id')) {
                    $profile->save();
                    OwnerProfile::log($record, 'profile_updated', ['fields' => ['responsible_user_id']]);
                }
                Notification::make()->success()->title(__('propietarios.responsable.asignado'))->send();
            });
    }

    /** The assigned person, or the head of the department marked «(por defecto)». */
    public static function name(Party $party): string
    {
        $assigned = Responsible::assigned($party);

        return $assigned !== null ? (string) $assigned->name : __('propietarios.responsable.por_defecto', ['name' => self::fallbackName()]);
    }

    // ── Owners list ─────────────────────────────────────────────────────────────────────────────────────────────

    public static function ownerColumn(): TextColumn
    {
        return TextColumn::make('responsible')->label(__('propietarios.responsable.columna'))->state(fn (Party $record): string => self::name($record))->toggleable();
    }

    /** By person, as the notices go: a person's own clients and, for the head of the department, the unassigned ones too. */
    public static function ownerFilter(): SelectFilter
    {
        return SelectFilter::make('responsible')->label(__('propietarios.responsable.columna'))
            ->options(fn (): array => Responsible::options(self::teamId()) + [self::NONE => __('propietarios.responsable.sin_asignar')])
            ->query(function (Builder $query, array $data): Builder {
                $value = $data['value'] ?? null;
                if (blank($value)) {
                    return $query;
                }
                $assigned = OwnerProfile::query()->whereNotNull('responsible_user_id')->select('party_id');
                if ($value === self::NONE) {
                    return $query->whereNotIn('id', $assigned);
                }

                return $query->where(fn (Builder $q) => $q->whereIn('id', OwnerProfile::query()->where('responsible_user_id', $value)->select('party_id'))
                    ->when((int) $value === (int) Responsible::fallback(self::teamId())?->getKey(), fn (Builder $q) => $q->orWhereNotIn('id', $assigned)));
            });
    }

    public static function ownerExport(): BulkAction
    {
        $f = fn (string $k): string => __('propietarios.fields.'.$k);

        return self::export('propietarios', [$f('code'), $f('display_name'), $f('tax_id'), $f('email'), $f('phone'), __('propietarios.responsable.columna'), $f('active_mandates')],
            fn (Party $p): array => [$p->clartoOwnerProfile?->code(), $p->name, $p->clartoOwnerProfile?->displayTaxId(), $p->email, $p->phone, self::name($p),
                Instruction::query()->where('party_id', $p->getKey())->whereIn('status', OwnerProfile::ACTIVE_MANDATE)->count()]);
    }

    // ── Properties list (hooked in the module's PropertyResource) ─────────────────────────────────────────────────

    /** Effective responsible: the property's agent, else its owner's responsible, else the head of the department. */
    public static function propertyColumn(): TextColumn
    {
        return TextColumn::make('responsible')->label(__('propietarios.responsable.columna'))
            ->state(fn (Property $record): ?string => Responsible::forProperty($record)?->name)->toggleable();
    }

    public static function propertyFilter(): SelectFilter
    {
        return SelectFilter::make('responsible')->label(__('propietarios.responsable.columna'))
            ->options(fn (): array => Responsible::options(self::teamId()))
            ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null) ? $query
                : $query->whereRaw(Responsible::propertySql(self::teamId()).' = ?', [(int) $data['value']]));
    }

    public static function propertyExport(): BulkAction
    {
        $f = fn (string $k): string => __('filament.property.fields.'.$k);

        return self::export('inmuebles', [$f('reference'), $f('title'), $f('address'), $f('city_id'), $f('deal_type'), $f('status'), $f('price'), $f('agent_id'), __('propietarios.responsable.columna')],
            fn (Property $p): array => [$p->reference(), $p->title, $p->address, $p->city?->name, $p->deal_type?->value ?? $p->deal_type,
                StatusLabel::property($p->status), $p->price, $p->agent?->name, Responsible::forProperty($p)?->name]);
    }

    /**
     * «Exportar CSV» of the selected rows (semicolons and a BOM, so a Spanish Excel opens it as it is).
     *
     * @param  list<string>  $headers
     */
    private static function export(string $name, array $headers, \Closure $row): BulkAction
    {
        return BulkAction::make('export_csv')->label(__('propietarios.responsable.exportar'))->icon('heroicon-o-arrow-down-tray')
            ->action(fn (Collection $records): StreamedResponse => response()->streamDownload(function () use ($records, $headers, $row): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $headers, ';', '"', '');
                foreach ($records as $record) {
                    fputcsv($out, array_map(fn ($v): string => (string) $v, $row($record)), ';', '"', '');
                }
                fclose($out);
            }, $name.'-'.now('Europe/Madrid')->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=utf-8']));
    }
}
