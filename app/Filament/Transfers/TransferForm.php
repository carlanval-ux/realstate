<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

use App\Owners\Responsible;
use App\Transfers\Fees\Calculator;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use App\Transfers\Repricing;
use App\Transfers\TransferAccess;
use App\Transfers\TransferException;
use App\Transfers\Transfers;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * The form of a transfer: what is used every day first, the rest folded. Figures are kept as typed and handed over to
 * App\Transfers\Transfers as decimals. What somebody may not see is neither drawn nor put in the state of the form, which
 * travels to the browser; not being in it, it stays as it was when it is saved.
 */
final class TransferForm
{
    use InTransfers;

    private const PLAIN = ['nombre', 'estado', 'user_id', 'actividad', 'direccion', 'municipio', 'municipio_ine', 'provincia', 'razon_social', 'nif', 'cnae', 'procedencia', 'property_id', 'notas'];

    /** What only makes sense in rented premises. */
    private const LEASE = ['fin_contrato', 'renta', 'fianza', 'garantias', 'cesion'];

    public static function configure(Schema $schema): Schema
    {
        $two = ['default' => 1, 'sm' => 2];

        return $schema->columns(1)->components([
            Html::make(fn (?Transfer $record): ?View => $record === null ? null : view('traspasos::ficha', self::fees($record)))->visible(fn (?Transfer $record): bool => $record !== null),
            Section::make(__('traspasos_ficha.bloques.negocio'))->compact()->columns($two)->schema([
                TextInput::make('nombre')->label(self::label('nombre'))->maxLength(200)->required()->autofocus(fn (string $operation): bool => $operation === 'create'),
                TextInput::make('actividad')->label(self::label('actividad'))->maxLength(200),
                Select::make('estado')->label(self::label('estado'))->options(self::texts('estados', Transfer::STATES))->default('preparacion')->selectablePlaceholder(false)->required(),
                Select::make('user_id')->label(self::label('user_id'))->required()->searchable()->visible(fn (): bool => self::may(TransferAccess::ADJUST))
                    ->options(fn (?Transfer $record): array => self::people($record))->default(fn (): ?int => array_key_exists((int) auth()->id(), self::people(null)) ? (int) auth()->id() : null),
                ...QuoteForm::address(province: true),
            ]),
            Section::make(__('traspasos_ficha.bloques.precios'))->compact()->statePath('precios')->description(__('traspasos_ficha.ayudas.precios'))->columns($two)->schema(self::fields(Transfer::PRICES)),
            Section::make(__('traspasos_ficha.bloques.identificacion'))->compact()->collapsible()->collapsed()->columns($two)->schema([
                TextInput::make('razon_social')->label(self::label('razon_social'))->maxLength(200),
                QuoteForm::taxId('nif'),
                TextInput::make('cnae')->label(self::label('cnae'))->maxLength(20),
                Select::make('procedencia')->label(self::label('procedencia'))->options(self::texts('procedencias', Transfer::SOURCES)),
                self::property(),
                Textarea::make('notas')->label(self::label('notas'))->helperText(__('traspasos_ficha.ayudas.notas'))->rows(3)->maxLength(5000)->columnSpanFull(),
            ]),
            Section::make(__('traspasos_ficha.bloques.local'))->compact()->collapsible()->collapsed()->statePath('local')->columns($two)->schema(self::fields(Transfer::PREMISES)),
            Section::make(__('traspasos_ficha.bloques.economia'))->description(__('traspasos_ficha.ayudas.economia'))->compact()->collapsible()->collapsed()->statePath('economia')->columns($two)
                ->visible(fn (): bool => self::may(TransferAccess::FINANCE))->schema(array_map(self::graded(...), array_keys(Transfer::ECONOMY), Transfer::ECONOMY)),
            Section::make(__('traspasos_ficha.bloques.laboral'))->compact()->collapsible()->collapsed()->statePath('laboral')->columns($two)
                ->visible(fn (): bool => self::may(TransferAccess::FINANCE))->schema(self::fields(Transfer::STAFF)),
        ]);
    }

    /**
     * The state of the form for a transfer, with nothing this person may not see.
     *
     * @return array<string, mixed>
     */
    public static function fromTransfer(Transfer $transfer): array
    {
        $group = fn (string $name, array $fields): array => Arr::map($fields, fn (string|array $kind, string $field): ?string => self::shown($kind, $transfer->getAttribute($name)[$field] ?? null));
        $state = [...$transfer->only(self::PLAIN), 'precios' => $group('precios', Transfer::PRICES), 'local' => $group('local', Transfer::PREMISES)];
        if (! self::may(TransferAccess::FINANCE)) {
            return $state;
        }

        return [
            ...$state, 'laboral' => $group('laboral', Transfer::STAFF),
            'economia' => Arr::map(Transfer::ECONOMY, fn (string $kind, string $field): array => [
                'valor' => self::shown($kind, $transfer->economia[$field]['valor'] ?? null), 'grado' => $transfer->economia[$field]['grado'] ?? Transfer::GRADES[0],
            ]),
        ];
    }

    /**
     * What App\Transfers\Transfers::save() is given: only what came in the form.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function toSave(array $data): array
    {
        $saved = Arr::only($data, self::PLAIN);
        foreach (['precios' => Transfer::PRICES, 'local' => Transfer::PREMISES, 'laboral' => Transfer::STAFF] as $group => $fields) {
            if (isset($data[$group])) {
                $saved[$group] = Arr::map(array_intersect_key($data[$group], $fields), fn (mixed $typed, string $field): mixed => self::decimal($fields[$field], $typed));
            }
        }
        if (isset($data['economia'])) {
            $saved['economia'] = Arr::map(array_intersect_key($data['economia'], Transfer::ECONOMY), fn (array $typed, string $field): array => [
                ...Arr::only($typed, 'grado'), 'valor' => self::decimal(Transfer::ECONOMY[$field], $typed['valor'] ?? null),
            ]);
        }

        return $saved;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public static function texts(string $group, array $keys): array
    {
        return array_combine($keys, array_map(fn (string $key): string => __('traspasos_ficha.'.$group.'.'.$key), $keys));
    }

    /** @return array{vigente: ?Quote, venta: ?int, propuesta: ?array<string, mixed>} */
    private static function fees(Transfer $transfer): array
    {
        $current = Repricing::current($transfer, self::person());

        return ['vigente' => $current, 'venta' => $current === null ? null : Calculator::salePrice($current->resultado), 'propuesta' => TransferResource::proposal($transfer)];
    }

    private static function label(string $field): string
    {
        return __('traspasos_ficha.campos.'.$field);
    }

    /** @return array<int, string> the team and, if it is no longer in it, whoever carries it now */
    private static function people(?Transfer $transfer): array
    {
        return Responsible::options(self::team()) + ($transfer?->user === null ? [] : [$transfer->user->getKey() => $transfer->user->name]);
    }

    private static function property(): Select
    {
        $ours = fn () => Property::query()->where('team_id', self::team());
        $name = fn (Property $property): string => $property->reference().' · '.$property->title;

        return Select::make('property_id')->label(self::label('property_id'))->helperText(__('traspasos_ficha.ayudas.property_id'))->searchable()
            ->getSearchResultsUsing(fn (string $search): array => $ours()->where(fn ($query) => $query->where('title', 'like', '%'.$search.'%')->orWhere('address', 'like', '%'.$search.'%'))
                ->limit(30)->get()->mapWithKeys(fn (Property $property): array => [$property->getKey() => $name($property)])->all())
            ->getOptionLabelUsing(fn (mixed $value): ?string => ($property = $ours()->whereKey($value)->first()) === null ? null : $name($property));
    }

    /**
     * @param  array<string, string|list<string>>  $fields  name => kind, as in Transfer
     * @return list<Field>
     */
    private static function fields(array $fields): array
    {
        return array_map(self::field(...), array_keys($fields), $fields);
    }

    /** @param  string|list<string>  $kind */
    private static function field(string $name, string|array $kind): Field
    {
        $field = match (true) {
            is_array($kind) => Select::make($name)->options(self::texts($name, $kind))->live(),
            $kind === 'fecha' => DatePicker::make($name)->format('Y-m-d'),
            $kind === 'largo' => Textarea::make($name)->rows(2)->maxLength(2000)->columnSpanFull(),
            $kind === 'texto' => TextInput::make($name)->maxLength(300),
            default => self::figure($name, $kind),
        };

        return $field->label(self::label($name))->visible(fn (Get $get): bool => ! in_array($name, self::LEASE, true) || $get('tenencia') !== 'propiedad');
    }

    /** A figure and how far it can be relied on, side by side. */
    private static function graded(string $name, string $kind): FusedGroup
    {
        return FusedGroup::make([
            self::figure('valor', $kind)->label(self::label($name))->hiddenLabel(),
            Select::make('grado')->label(__('traspasos_ficha.ayudas.grado', ['dato' => self::label($name)]))->hiddenLabel()->options(self::texts('grados', Transfer::GRADES))->default(Transfer::GRADES[0])->selectablePlaceholder(false),
        ])->label(self::label($name))->statePath($name)->columns(['default' => 2]);
    }

    private static function figure(string $name, string $kind): TextInput
    {
        return TextInput::make($name)->inputMode($kind === 'saldo' ? 'text' : 'decimal')->suffix($kind === 'numero' ? null : '€')->maxLength(20)->autocomplete(false)
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($kind): void {
                try {
                    Transfers::value($kind, self::decimal($kind, $value));
                } catch (TransferException $e) {
                    $fail($e->getMessage());
                }
            });
    }

    /** @param  string|list<string>  $kind */
    private static function decimal(string|array $kind, mixed $typed): mixed
    {
        return match ($kind) {
            'importe', 'numero' => Figures::amount($typed),
            'saldo' => Figures::signed($typed),
            default => $typed,
        };
    }

    /** @param  string|list<string>  $kind */
    private static function shown(string|array $kind, ?string $value): ?string
    {
        return in_array($kind, ['importe', 'numero', 'saldo'], true) ? Figures::shown($value) : $value;
    }
}
