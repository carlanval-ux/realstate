<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

use App\Albaranes\Albaran;
use App\Albaranes\AlbaranLine;
use App\Filament\MunicipalityField;
use App\Owners\SpanishIds;
use App\Transfers\Fees\Calculator;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Person;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Models\Transfer;
use App\Transfers\Quotes;
use App\Transfers\TransferAccess;
use App\Transfers\TransferException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;

/**
 * The calculator: its fields, what they mean for App\Transfers\Quotes and the summary beside them. What is typed is kept
 * flat and in Spanish figures; the price always comes from Quotes. Nothing of the fee schedule goes into the state of the
 * form, which travels to the browser: it is only written in the page of whoever may see it.
 */
final class QuoteForm
{
    use InTransfers;

    /** Only the independent review: in `entrada`, no modality. */
    public const ONLY_REVIEW = 'C';

    private const CUSTOM = ['porcentajes', 'importes'];

    private const CLIENT = ['party_id', 'nombre', 'nif', 'direccion', 'municipio', 'email', 'telefono', 'representante', 'representante_nif', 'facultades'];

    private const BUSINESS = ['nombre', 'actividad', 'titular', 'direccion', 'municipio', 'provincia', 'local', 'bienes', 'condiciones', 'fecha_limite'];

    private const SCOPE = ['ejercicios', 'sociedades', 'centros', 'volumen', 'muestras', 'profesionales', 'plazo_dias', 'entregables'];

    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(['default' => 1, 'xl' => 3])
            ->disabled(fn (?Quote $record): bool => $record?->editable() === false)
            ->components([
                Group::make([
                    Html::make(fn (?Quote $record): ?View => $record === null ? null : view('traspasos::situacion', self::situation($record)))->visible(fn (?Quote $record): bool => $record !== null),
                    self::price(),
                    Section::make(__('traspasos.bloques.pago'))->compact()->collapsible()->visible(fn (Get $get): bool => $get('modalidad') !== self::ONLY_REVIEW)->schema(self::payment()),
                    self::review(),
                    self::extras(),
                    self::complexity(),
                    self::parties(),
                ])->columnSpan(['default' => 1, 'xl' => 2]),
                Html::make(fn (CreateRecord|EditRecord $livewire, ?Quote $record): View => view('traspasos::resumen', self::summary((array) $livewire->data, $record)))
                    ->columnSpan(1),
            ]);
    }

    /**
     * What is needed to share the fees again once the quote is issued: who pays, their details and why.
     *
     * @return list<Component>
     */
    public static function resplit(): array
    {
        return [
            Hidden::make('modalidad'), Hidden::make('con_revision'), Hidden::make('revision.contrata'),
            ...self::payment(again: true),
            ...self::clientBlocks(),
            self::reason(),
        ];
    }

    /** @return list<Component> what is asked to say that there is no conflict of interest */
    public static function conflict(): array
    {
        return [
            ToggleButtons::make('sin_conflicto')->label(__('traspasos.campos.sin_conflicto'))->boolean(__('traspasos.campos.si_sin_conflicto'), __('traspasos.campos.no_sin_conflicto'))->inline()->required(),
            Textarea::make('nota')->label(__('traspasos.campos.conflicto_nota'))->rows(3)->maxLength(1000)->required(),
        ];
    }

    public static function reason(): Textarea
    {
        return Textarea::make('motivo')->label(__('traspasos.campos.motivo'))->helperText(__('traspasos.ayudas.motivo'))->rows(2)->maxLength(1000)->required();
    }

    /**
     * The details of one person, relative to wherever they are kept.
     *
     * @param  bool  $details  only what a paper asks for: who it is was already decided
     * @return list<Component>
     */
    public static function client(bool $details = false): array
    {
        return [
            ...($details ? [] : [
                self::contact()->placeholder(__('traspasos.ayudas.sin_contacto'))->live()->columnSpanFull()->afterStateUpdated(self::fromContact(...)),
                TextInput::make('nombre')->label(__('traspasos.campos.nombre'))->maxLength(200),
            ]),
            self::taxId('nif'),
            TextInput::make('email')->label(__('traspasos.campos.email'))->email()->maxLength(200),
            TextInput::make('telefono')->label(__('traspasos.campos.telefono'))->tel()->maxLength(40),
            ...self::address(),
            TextInput::make('representante')->label(__('traspasos.campos.representante'))->helperText(__('traspasos.ayudas.representante'))->maxLength(200),
            self::taxId('representante_nif'),
            TextInput::make('facultades')->label(__('traspasos.campos.facultades'))->helperText(__('traspasos.ayudas.facultades'))->maxLength(300)->columnSpanFull(),
        ];
    }

    /** Somebody of the CRM of this company, looked for by name or email: the list never travels whole. */
    public static function contact(string $name = 'party_id'): Select
    {
        return Select::make($name)->label(__('traspasos.campos.party_id'))->helperText(__('traspasos.ayudas.party_id'))->searchable()
            ->getSearchResultsUsing(fn (string $search): array => Party::query()->where('team_id', self::team())
                ->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'))->orderBy('name')->limit(30)->pluck('name', 'id')->all())
            ->getOptionLabelUsing(fn (mixed $value): ?string => self::party($value)?->name);
    }

    /** The contact with that number, if it is of this company. */
    public static function party(mixed $id): ?Party
    {
        return filled($id) ? Party::query()->where('team_id', self::team())->whereKey($id)->first() : null;
    }

    public static function taxId(string $name): TextInput
    {
        return TextInput::make($name)->label(__('traspasos.campos.'.$name))->maxLength(20)->live(onBlur: true)
            ->helperText(fn (?string $state): ?string => filled($state) && SpanishIds::taxIdType($state) === null ? __('traspasos.ayudas.nif_dudoso') : null);
    }

    /**
     * What App\Transfers\Quotes::save() is given.
     *
     * @param  array<string, mixed>  $data
     * @return array{titulo: ?string, entrada: array<string, mixed>, negocio: array<string, mixed>, clientes: array<string, array<string, mixed>>}
     */
    public static function toSave(array $data): array
    {
        return ['titulo' => $data['titulo'] ?? null, 'entrada' => self::entrada($data), 'negocio' => [...array_fill_keys(self::BUSINESS, null), ...Arr::only((array) ($data['negocio'] ?? []), self::BUSINESS)], 'clientes' => self::clients($data)];
    }

    /**
     * @param  array<string, mixed>  $data  of the form, as typed
     * @return array<string, mixed> as App\Transfers\Fees\Calculator reads it
     */
    public static function entrada(array $data): array
    {
        $modality = ($data['modalidad'] ?? null) === self::ONLY_REVIEW ? null : ($data['modalidad'] ?? null);
        $review = self::reviewed($data) ? (array) ($data['revision'] ?? []) : null;
        $type = $modality === null ? 'vendedor' : ($data['reparto_tipo'] ?? 'vendedor');   // not asked in A; the review is paid by whoever orders it

        return [
            'modalidad' => $modality,
            'precio' => $modality === null ? null : Figures::amount($data['precio'] ?? null),
            'origen_precio' => $modality === null ? null : $data['origen_precio'] ?? null,
            'exclusiones' => $modality === null ? [] : array_map(fn (array $row): array => ['concepto' => $row['concepto'] ?? null, 'importe' => Figures::amount($row['importe'] ?? null)], self::rows($data['exclusiones'] ?? null)),
            'suplementos' => $modality === null ? [] : array_values((array) ($data['suplementos'] ?? [])),
            'ajustes' => array_map(fn (array $row): array => [
                'sobre' => match (true) {
                    $review === null => 'servicio',
                    $modality === null => 'revision',
                    default => $row['sobre'] ?? 'servicio',
                },
                'signo' => $row['signo'] ?? null, 'tipo' => $row['tipo'] ?? null, 'concepto' => $row['concepto'] ?? null,
                'valor' => ($row['tipo'] ?? null) === 'porcentaje' ? Figures::percent($row['valor'] ?? null) : Figures::amount($row['valor'] ?? null),
            ], self::rows($data['ajustes'] ?? null)),
            'revision' => $review === null ? null : [
                ...Arr::only($review, [...self::SCOPE, 'nivel', 'contrata']),
                'precio' => Figures::amount($review['precio'] ?? null), 'areas' => array_values((array) ($review['areas'] ?? [])), 'suplementos' => array_values((array) ($review['suplementos'] ?? [])),
            ],
            'iva' => blank($data['iva'] ?? null) ? null : (string) $data['iva'],
            'complejidad' => ['factores' => array_values((array) ($data['factores'] ?? [])), 'notas' => $data['notas'] ?? null],
            'reparto' => ['tipo' => $type, 'pagadores' => ! in_array($type, self::CUSTOM, true) ? [] : array_map(fn (array $row): array => [
                'clave' => $row['clave'] ?? null, 'rol' => $row['rol'] ?? null, 'valor' => $type === 'porcentajes' ? Figures::percent($row['valor'] ?? null) : Figures::amount($row['valor'] ?? null),
            ], self::rows($data['pagadores'] ?? null))],
        ];
    }

    /**
     * Who is behind each payer: those of the list have their details in their row, the others in the block of their side.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, mixed>>
     */
    public static function clients(array $data): array
    {
        $person = fn (mixed $typed): array => [...array_fill_keys(self::CLIENT, null), ...Arr::only((array) $typed, self::CLIENT)];
        $clients = [];
        foreach (self::listed($data) as $row) {
            $clients[(string) ($row['clave'] ?? '')] = $person($row['cliente'] ?? null);
        }
        foreach (self::sides($data) as $side) {
            $clients[$side] = $person($data['clientes'][$side] ?? null);
        }

        return $clients;
    }

    /**
     * The state of the form for a quote. Only what was typed: neither its result nor its fees.
     *
     * @return array<string, mixed>
     */
    public static function fromQuote(Quote $quote): array
    {
        $asked = $quote->entrada;
        $review = $asked['revision'] ?? null;
        $split = $quote->shared() && ! self::sharing($quote) ? ['tipo' => 'vendedor'] : $asked['reparto'] ?? [];
        $payers = $quote->payers->keyBy('clave');
        $rows = array_map(fn (array $row): array => [
            'clave' => $row['clave'], 'rol' => $row['rol'], 'cliente' => self::fromPayer($payers->get($row['clave'])),
            'valor' => $split['tipo'] === 'porcentajes' ? Figures::shownPercent($row['valor']) : Figures::shown($row['valor']),
        ], $split['pagadores'] ?? []);

        return [
            'titulo' => $quote->titulo,
            'modalidad' => $asked['modalidad'] ?? self::ONLY_REVIEW,
            'precio' => Figures::shown($asked['precio'] ?? null),
            'origen_precio' => $asked['origen_precio'] ?? Calculator::ORIGINS[0],
            'con_revision' => $review !== null && ($asked['modalidad'] ?? null) !== null,
            'reparto_tipo' => $split['tipo'] ?? 'vendedor',
            'pagadores_en' => in_array($split['tipo'] ?? null, self::CUSTOM, true) ? $split['tipo'] : null,
            'pagadores' => $rows,
            'revision' => [
                ...array_fill_keys(self::SCOPE, null), 'nivel' => null, 'areas' => [], ...($review ?? []), 'suplementos' => self::kept($review['suplementos'] ?? [], self::ONLY_REVIEW, $quote),
                'precio' => Figures::shown($review['precio'] ?? null), 'contrata' => self::orderer($review['contrata'] ?? 'comprador', $rows),
            ],
            'suplementos' => self::kept($asked['suplementos'] ?? [], (string) ($asked['modalidad'] ?? self::ONLY_REVIEW), $quote),
            'exclusiones' => array_map(fn (array $row): array => [...$row, 'importe' => Figures::shown($row['importe'])], $asked['exclusiones'] ?? []),
            'ajustes' => array_map(fn (array $row): array => [...$row, 'valor' => $row['tipo'] === 'porcentaje' ? Figures::shownPercent($row['valor']) : Figures::shown($row['valor'])], $asked['ajustes'] ?? []),
            'iva' => $asked['iva'] ?? null,
            'factores' => $asked['complejidad']['factores'] ?? [],
            'notas' => $asked['complejidad']['notas'] ?? null,
            'negocio' => [...array_fill_keys(self::BUSINESS, null), ...($quote->negocio ?? []), 'municipio_ine' => null],
            'clientes' => array_map(fn (string $side): array => self::fromPayer($payers->get($side) ?? $quote->payers->firstWhere('rol', $side)), array_combine(Calculator::ROLES, Calculator::ROLES)),
        ];
    }

    /**
     * What the file of a transfer already knows, to start a quote from it.
     *
     * @return array{precio: ?string, origen_precio: string, negocio: array<string, ?string>, clientes: array<string, array<string, mixed>>}
     */
    public static function fromTransfer(Transfer $transfer): array
    {
        $basis = $transfer->basis();
        $people = $transfer->people()->with('party')->get()->filter(fn (Person $person): bool => $person->party !== null);

        return [
            'precio' => Figures::shown($basis['precio'] ?? null),
            'origen_precio' => $basis['origen'] ?? Calculator::ORIGINS[0],
            'negocio' => [
                ...array_fill_keys(self::BUSINESS, null), ...$transfer->only(['nombre', 'actividad', 'direccion', 'municipio', 'municipio_ine', 'provincia']), 'titular' => $transfer->razon_social,
                'local' => ($transfer->local['tenencia'] ?? null) === 'propiedad' ? 'propiedad' : null,   // rented, it may be taken over or a new lease
            ],
            // ponytail: the first of each side; with several, the others are added as payers by hand.
            'clientes' => array_map(function (string $side) use ($people): array {
                $person = $people->firstWhere('rol', $side);
                $agent = $person === null ? null : $people->first(fn (Person $one): bool => $one->rol === 'representante' && (int) $one->representa_id === (int) $person->getKey());
                $signs = $agent === null ? null : self::details($agent->party);

                return [...($person === null ? self::fromPayer(null) : self::details($person->party)), 'representante' => $signs['nombre'] ?? null, 'representante_nif' => $signs['nif'] ?? null];
            }, array_combine(Calculator::ROLES, Calculator::ROLES)),
        ];
    }

    /**
     * A contact as the client of a paper. What it does not have comes empty.
     *
     * @return array<string, mixed>
     */
    private static function details(Party $party): array
    {
        $known = Albaran::clientDataFor($party);

        return [...self::fromPayer(null), 'party_id' => $party->getKey(), 'nombre' => $known['client_name'], 'nif' => $known['client_tax_id'], 'email' => $known['client_email'],
            'telefono' => $known['client_phone'], 'direccion' => $known['client_address']];
    }

    /**
     * The supplements its fees still have: one that is gone has no box to untick, and nothing could be calculated.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private static function kept(array $keys, string $modality, Quote $quote): array
    {
        return $quote->editable() ? array_values(array_intersect($keys, array_keys(self::supplements($modality, $quote)))) : $keys;
    }

    /** @return array<string, mixed> */
    public static function fromPayer(?Payer $payer): array
    {
        return [...array_fill_keys(self::CLIENT, null), ...($payer?->cliente ?? []), 'party_id' => $payer?->party_id, 'municipio_ine' => null];
    }

    /**
     * What the summary says. The bracket and the formula never leave here for whoever may not see the fees.
     *
     * @param  array<string, mixed>  $data
     * @return array{resultado: ?array<string, mixed>, aviso: ?string, grave: bool, falta: ?string, nombres: array<string, string>, aprobacion: bool, sin_tarifa: bool, tarifas: ?string}
     */
    public static function summary(array $data, ?Quote $quote): array
    {
        $said = ['resultado' => null, 'aviso' => null, 'grave' => false, 'falta' => null, 'nombres' => [], 'aprobacion' => false, 'sin_tarifa' => false, 'tarifas' => null];
        if ($quote?->editable() === false) {
            return [...$said, 'resultado' => self::redact($quote->resultado), 'nombres' => self::payerNames($quote)];
        }

        $asked = self::entrada($data);
        if (self::tariff($quote) === null) {
            return [...$said, 'sin_tarifa' => true, 'aviso' => __('traspasos.vacio.'.(self::may(TransferAccess::RATES) ? 'tarifa_admin' : 'tarifa_comercial')),
                'tarifas' => self::may(TransferAccess::RATES) ? TariffResource::getUrl() : null];
        }
        if ($asked['modalidad'] !== null && $asked['precio'] === null) {
            return [...$said, 'aviso' => __('traspasos.resumen.escribe_precio')];
        }
        $had = $quote?->entrada ?? [];
        if ($quote !== null && (self::kept($had['suplementos'] ?? [], (string) ($had['modalidad'] ?? self::ONLY_REVIEW), $quote) !== ($had['suplementos'] ?? [])
            || self::kept($had['revision']['suplementos'] ?? [], self::ONLY_REVIEW, $quote) !== ($had['revision']['suplementos'] ?? []))) {
            $said['aviso'] = __('traspasos.resumen.suplemento_retirado');
        }
        if ($asked['revision'] !== null && blank($asked['revision']['nivel'] ?? null)) {
            $said['aviso'] = __('traspasos.resumen.elige_nivel');
            if ($asked['modalidad'] === null) {
                return $said;
            }
            $asked['revision'] = null;   // the price of the service meanwhile
        }
        $asked['ajustes'] = self::typed($asked);
        $said['falta'] = self::missing($asked['reparto'], $asked['reparto']['tipo'] === 'importes' ? self::base($data, $quote) : null);

        try {
            if ($said['falta'] === null) {
                $result = Quotes::preview(self::team(), $asked, $quote);
            } else {
                // The total does not depend on who pays: it is shown while the shares do not add up yet.
                $asked['reparto'] = ['tipo' => 'vendedor', 'pagadores' => []];
                if ($asked['revision'] !== null) {
                    $asked['revision']['contrata'] = 'vendedor';
                }
                $result = [...Quotes::preview(self::team(), $asked, $quote), 'pagadores' => []];
            }
        } catch (TransferException $e) {
            return [...$said, 'aviso' => $e->getMessage(), 'grave' => true];
        }
        $clients = self::clients($data);

        return [...$said, 'resultado' => self::redact($result),
            'nombres' => self::names(array_map(fn (array $payer): array => ['clave' => $payer['clave'], 'rol' => $payer['rol'], 'nombre' => $clients[$payer['clave']]['nombre'] ?? null], $result['pagadores'])),
            'aprobacion' => self::lacksPermission($result) && ! in_array($quote?->aprobacion['estado'] ?? null, ['pendiente', 'aprobada'], true)];
    }

    /**
     * @param  ?array<string, mixed>  $result
     * @return ?array<string, mixed>
     */
    public static function redact(?array $result): ?array
    {
        if (is_array($result['servicio'] ?? null) && ! self::may(TransferAccess::RATES)) {
            unset($result['servicio']['tramo'], $result['servicio']['formula']);
        }

        return $result;
    }

    /**
     * It has something this person cannot authorize alone.
     *
     * @param  ?array<string, mixed>  $result
     */
    public static function lacksPermission(?array $result): bool
    {
        return ! array_all($result['permisos'] ?? [], fn (string $permission): bool => self::may($permission));
    }

    /** @return array<string, string> how to call each payer of a quote, by its key */
    public static function payerNames(Quote $quote): array
    {
        return self::names($quote->payers->map(fn (Payer $payer): array => ['clave' => $payer->clave, 'rol' => $payer->rol, 'nombre' => $payer->cliente['nombre'] ?? null])->values()->all());
    }

    /** The services of a quote in few words: «Comercialización + Revisión». */
    public static function services(Quote $quote): string
    {
        return implode(' + ', array_map(fn (string $service): string => __('traspasos.modalidades_cortas.'.$service),
            array_filter([$quote->entrada['modalidad'] ?? null, ($quote->entrada['revision'] ?? null) === null ? null : self::ONLY_REVIEW])));
    }

    /** @return array<string, mixed> */
    private static function situation(Quote $quote): array
    {
        return ['quote' => $quote, 'nombres' => self::payerNames($quote), 'falta_aprobacion' => $quote->editable() && self::lacksPermission($quote->resultado),
            'propuesta' => TransferResource::repriced($quote) ? TransferResource::proposal($quote->transfer) : null];
    }

    private static function price(): Section
    {
        return Section::make(__('traspasos.bloques.servicio'))->compact()->schema([
            ToggleButtons::make('modalidad')->label(__('traspasos.campos.modalidad'))->options(self::texts('modalidades', ['A', 'B', self::ONLY_REVIEW]))->inline()->default('A')->required()->live()
                ->helperText(fn (?string $state): ?string => $state === null ? null : __('traspasos.modalidades_ayuda.'.$state))
                // A supplement of another service would leave it without a price.
                ->afterStateUpdated(function (?string $state, Get $get, Set $set, ?Quote $record): void {
                    $set('suplementos', array_values(array_intersect((array) $get('suplementos'), array_keys(self::supplements((string) $state, $record)))));
                    if ($state !== 'B' && ! self::sharing($record)) {
                        $set('reparto_tipo', 'vendedor');
                    }
                }),
            self::amount('precio')->label(__('traspasos.campos.precio'))->placeholder(__('traspasos.ayudas.precio_ejemplo'))->required()->autofocus(fn (string $operation): bool => $operation === 'create')
                ->visible(fn (Get $get): bool => $get('modalidad') !== self::ONLY_REVIEW),
            Select::make('origen_precio')->label(__('traspasos.campos.origen_precio'))->helperText(fn (Get $get): ?string => $get('modalidad') === 'A' ? __('traspasos.ayudas.origen_precio') : null)->options(self::texts('origenes', Calculator::ORIGINS))
                ->default(Calculator::ORIGINS[0])->selectablePlaceholder(false)->required()->visible(fn (Get $get): bool => $get('modalidad') !== self::ONLY_REVIEW),
        ]);
    }

    /** Whether how its fees are shared may be chosen or, once issued, seen: only when it was before (App\Transfers\Quotes). */
    public static function sharing(?Quote $quote): bool
    {
        return $quote?->editable() === false ? $quote->shared() : Quotes::mayShare($quote);
    }

    /** @return list<Component> */
    private static function payment(bool $again = false): array
    {
        $shared = fn (?Quote $record): bool => $again || self::sharing($record);
        $custom = fn (Get $get): bool => in_array($get('reparto_tipo'), self::CUSTOM, true);

        return [
            Hidden::make('pagadores_en')->dehydrated(false),
            Text::make(__('traspasos.ayudas.paga_vendedor'))->visible(fn (Get $get, ?Quote $record): bool => $get('modalidad') === 'A' && ! $shared($record)),
            ToggleButtons::make('reparto_tipo')->label(__('traspasos.campos.reparto_tipo'))->inline()->default('vendedor')->required()->live()
                ->helperText(fn (?Quote $record): ?string => $shared($record) ? __('traspasos.ayudas.reparto') : null)
                ->options(fn (?Quote $record): array => self::texts('repartos', $shared($record) ? Calculator::SPLITS : Calculator::ROLES))
                ->visible(fn (Get $get, ?Quote $record): bool => $get('modalidad') === 'B' || $shared($record))
                ->afterStateUpdated(self::changeSplit(...)),
            Repeater::make('pagadores')->label(__('traspasos.campos.pagadores'))->visible($custom)->minItems(1)->maxItems(Calculator::MAX_PAYERS)->defaultItems(0)->reorderable(false)->columns(['default' => 1, 'sm' => 2])
                ->addActionLabel(__('traspasos.acciones.otro_pagador'))
                ->itemLabel(fn (array $state): ?string => filled($state['cliente']['nombre'] ?? null) ? $state['cliente']['nombre'] : (in_array($state['rol'] ?? null, Calculator::ROLES, true) ? __('traspasos.partes.'.$state['rol']) : null))
                ->helperText(fn (Get $get, CreateRecord|EditRecord $livewire, ?Quote $record): string => self::missing(
                    self::entrada(['modalidad' => $get('modalidad'), 'reparto_tipo' => $get('reparto_tipo'), 'pagadores' => $get('pagadores')])['reparto'],
                    $get('reparto_tipo') === 'importes' ? self::base((array) $livewire->data, $record) : null,
                ) ?? __('traspasos.reparto.cuadra'))
                ->schema([
                    Hidden::make('clave')->default(fn (): string => self::newKey()),
                    Select::make('rol')->label(__('traspasos.campos.rol'))->options(self::texts('partes', Calculator::ROLES))->default('comprador')->selectablePlaceholder(false)->required()->live(),
                    TextInput::make('valor')->label(fn (Get $get): string => __('traspasos.campos.cuota_'.($get('../../reparto_tipo') === 'importes' ? 'importe' : 'porcentaje')))->inputMode('decimal')->maxLength(20)->required()->live(debounce: 500)
                        ->suffix(fn (Get $get): string => $get('../../reparto_tipo') === 'importes' ? '€' : '%')
                        ->rule(fn (Get $get): Closure => self::figure($get('../../reparto_tipo') !== 'importes')),
                    Section::make(__('traspasos.bloques.cliente'))->statePath('cliente')->compact()->collapsible()->collapsed()->columnSpanFull()->columns(['default' => 1, 'sm' => 2])->schema(self::client()),
                ]),
        ];
    }

    private static function review(): Section
    {
        $on = fn (Get $get): bool => $get('modalidad') === self::ONLY_REVIEW || (bool) $get('con_revision');

        return Section::make(__('traspasos.bloques.revision'))->description(__('traspasos.ayudas.revision'))->compact()->collapsible()->schema([
            Toggle::make('con_revision')->label(__('traspasos.campos.con_revision'))->live()->visible(fn (Get $get): bool => $get('modalidad') !== self::ONLY_REVIEW),
            Group::make([
                Radio::make('nivel')->label(__('traspasos.campos.nivel'))->required()->live()
                    ->options(fn (?Quote $record): array => array_column(self::levels($record), 'nombre', 'clave'))
                    ->descriptions(fn (?Quote $record): array => self::may(TransferAccess::RATES) ? array_map(self::from(...), array_column(self::levels($record), 'desde', 'clave')) : []),
                self::amount('precio')->label(__('traspasos.campos.revision_precio'))->helperText(__('traspasos.ayudas.revision_precio'))->required()
                    ->visible(fn (Get $get, ?Quote $record): bool => self::pricedByHand($get('nivel'), $record)),
                Select::make('contrata')->label(__('traspasos.campos.contrata'))->helperText(__('traspasos.ayudas.contrata'))->default('comprador')->selectablePlaceholder(false)->required()->live()
                    ->options(fn (Get $get): array => self::orderers(['modalidad' => $get('../modalidad'), 'reparto_tipo' => $get('../reparto_tipo'), 'pagadores' => $get('../pagadores')])),
                CheckboxList::make('suplementos')->label(__('traspasos.campos.suplementos'))->options(fn (?Quote $record): array => self::supplements(self::ONLY_REVIEW, $record))->live()
                    ->visible(fn (?Quote $record): bool => self::supplements(self::ONLY_REVIEW, $record) !== []),
                Section::make(__('traspasos.bloques.alcance'))->description(__('traspasos.ayudas.alcance'))->compact()->collapsible()->collapsed()->columns(['default' => 1, 'sm' => 2])->schema([
                    CheckboxList::make('areas')->label(__('traspasos.campos.areas'))->options(self::texts('areas', Calculator::AREAS))->columns(['default' => 1, 'sm' => 2])->columnSpanFull(),
                    ...array_map(fn (string $name): TextInput => TextInput::make($name)->label(__('traspasos.campos.'.$name))->maxLength(300), array_diff(self::SCOPE, ['entregables'])),
                    Textarea::make('entregables')->label(__('traspasos.campos.entregables'))->rows(2)->maxLength(1000)->columnSpanFull(),
                ]),
            ])->statePath('revision')->visible($on),
        ]);
    }

    private static function extras(): Section
    {
        $service = fn (Get $get): bool => $get('modalidad') !== self::ONLY_REVIEW;

        return Section::make(__('traspasos.bloques.extras'))->compact()->collapsible()->collapsed()->schema([
            CheckboxList::make('suplementos')->label(__('traspasos.campos.suplementos'))->options(fn (Get $get, ?Quote $record): array => self::supplements((string) $get('modalidad'), $record))->live()
                ->visible(fn (Get $get, ?Quote $record): bool => $service($get) && self::supplements((string) $get('modalidad'), $record) !== []),
            Repeater::make('exclusiones')->label(__('traspasos.campos.exclusiones'))->helperText(__('traspasos.ayudas.exclusiones'))->visible($service)->defaultItems(0)->maxItems(20)->reorderable(false)->columns(['default' => 1, 'sm' => 2])
                ->addActionLabel(__('traspasos.acciones.otra_exclusion'))->schema([
                    Select::make('concepto')->label(__('traspasos.campos.exclusion_concepto'))->options(self::texts('partidas', Calculator::EXCLUSIONS))->default('fianza')->selectablePlaceholder(false)->required(),
                    self::amount('importe')->label(__('traspasos.campos.importe'))->required(),
                ]),
            Repeater::make('ajustes')->label(__('traspasos.campos.ajustes'))->helperText(__('traspasos.ayudas.ajustes'))->defaultItems(0)->maxItems(20)->reorderable(false)->columns(['default' => 1, 'sm' => 2])
                ->addActionLabel(__('traspasos.acciones.otro_ajuste'))->schema([
                    Select::make('sobre')->label(__('traspasos.campos.sobre'))->options(self::texts('sobre', ['servicio', 'revision']))->default('servicio')->selectablePlaceholder(false)->required()->live()->columnSpanFull()
                        ->visible(fn (Get $get): bool => $get('../../modalidad') !== self::ONLY_REVIEW && (bool) $get('../../con_revision')),
                    Select::make('signo')->label(__('traspasos.campos.signo'))->options(self::texts('signos', ['descuento', 'suma']))->default('descuento')->selectablePlaceholder(false)->required()->live(),
                    Select::make('tipo')->label(__('traspasos.campos.tipo'))->options(self::texts('tipos', ['importe', 'porcentaje']))->default('importe')->selectablePlaceholder(false)->required()->live(),
                    TextInput::make('valor')->label(__('traspasos.campos.valor'))->inputMode('decimal')->maxLength(20)->required()->live(debounce: 500)
                        ->suffix(fn (Get $get): string => $get('tipo') === 'porcentaje' ? '%' : '€')->rule(fn (Get $get): Closure => self::figure($get('tipo') === 'porcentaje')),
                    TextInput::make('concepto')->label(__('traspasos.campos.concepto'))->helperText(__('traspasos.ayudas.concepto'))->maxLength(200)->required()->live(onBlur: true),
                ]),
            Select::make('iva')->label(__('traspasos.campos.iva'))->placeholder(__('traspasos.ayudas.iva_tarifa'))->options(array_combine(AlbaranLine::VAT_RATES, array_map(fn (int|string $rate): string => $rate.' %', AlbaranLine::VAT_RATES)))->live(),
        ]);
    }

    private static function complexity(): Section
    {
        return Section::make(__('traspasos.bloques.complejidad'))->description(__('traspasos.ayudas.complejidad'))->compact()->collapsible()->collapsed()->schema([
            CheckboxList::make('factores')->label(__('traspasos.campos.factores'))->options(self::texts('factores', Calculator::FACTORS))->columns(['default' => 1, 'sm' => 2]),
            Textarea::make('notas')->label(__('traspasos.campos.notas'))->rows(2)->maxLength(2000),
        ]);
    }

    private static function parties(): Section
    {
        $long = fn (string $name): Textarea => Textarea::make($name)->label(__('traspasos.campos.'.$name))->rows(2)->maxLength(2000)->columnSpanFull();

        return Section::make(__('traspasos.bloques.negocio'))->description(__('traspasos.ayudas.negocio'))->compact()->collapsible()->collapsed()->schema([
            TextInput::make('titulo')->label(__('traspasos.campos.titulo'))->helperText(__('traspasos.ayudas.titulo'))->maxLength(160),
            Group::make([
                TextInput::make('nombre')->label(__('traspasos.campos.negocio_nombre'))->maxLength(200),
                TextInput::make('actividad')->label(__('traspasos.campos.actividad'))->maxLength(200),
                TextInput::make('titular')->label(__('traspasos.campos.titular'))->maxLength(200),
                Select::make('local')->label(__('traspasos.campos.local'))->options(self::texts('locales', ['cesion', 'nuevo', 'propiedad', 'otro'])),
                ...self::address(province: true),
                $long('bienes'), $long('condiciones'),
                DatePicker::make('fecha_limite')->label(__('traspasos.campos.fecha_limite'))->format('Y-m-d'),
            ])->statePath('negocio')->columns(['default' => 1, 'sm' => 2]),
            ...self::clientBlocks(),
        ]);
    }

    /** @return list<Section> */
    private static function clientBlocks(): array
    {
        return array_map(fn (string $side): Section => Section::make(__('traspasos.partes.'.$side))->statePath('clientes.'.$side)->compact()->collapsible()->columns(['default' => 1, 'sm' => 2])->schema(self::client())
            ->visible(fn (Get $get): bool => in_array($side, self::sides([
                'modalidad' => $get('modalidad'), 'con_revision' => $get('con_revision'), 'reparto_tipo' => $get('reparto_tipo'), 'pagadores' => $get('pagadores'), 'revision' => ['contrata' => $get('revision.contrata')],
            ]), true)), Calculator::ROLES);
    }

    /**
     * Street with Google's suggestions and the municipality of the INE, as everywhere in the panel.
     *
     * @return list<Field>
     */
    public static function address(bool $province = false): array
    {
        return [
            MunicipalityField::places(TextInput::make('direccion')->label(__('traspasos.campos.direccion'))->maxLength(300), ['ine' => 'municipio_ine']),
            MunicipalityField::make('municipio_ine', 'municipio', null, $province ? 'provincia' : null)->label(__('traspasos.campos.municipio')),
            MunicipalityField::name('municipio', 'municipio_ine'),
            ...($province ? [Hidden::make('provincia')] : []),
        ];
    }

    private static function amount(string $name): TextInput
    {
        return TextInput::make($name)->inputMode('decimal')->suffix('€')->maxLength(20)->autocomplete(false)->live(debounce: 500)->rule(fn (): Closure => self::figure(false));
    }

    /** The same figures the calculator takes, told before asking it. */
    private static function figure(bool $percent): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($percent): void {
            if (filled($value) && ! ($percent ? TariffRules::isPercent(Figures::percent($value)) : TariffRules::isAmount(Figures::amount($value)))) {
                $fail(__('traspasos.errores.'.($percent ? 'porcentaje' : 'importe')));
            }
        };
    }

    /** Everything from the contact, also what it does not have: the tax number of the previous one would end in a contract. */
    private static function fromContact(mixed $state, Set $set): void
    {
        $party = self::party($state);
        foreach ($party === null ? [] : Arr::except(self::details($party), 'party_id') as $field => $value) {
            $set($field, $value);
        }
    }

    /** Keeps what was typed when the way of sharing changes: the people, and the shares said the other way. */
    private static function changeSplit(?string $state, Get $get, Set $set, CreateRecord|EditRecord $livewire, ?Quote $record): void
    {
        $rows = self::rows($get('pagadores'));
        if (! in_array($state, self::CUSTOM, true)) {
            foreach (Calculator::ROLES as $side) {
                $first = array_find($rows, fn (array $row): bool => ($row['rol'] ?? null) === $side);
                if (blank($get('clientes.'.$side.'.nombre')) && filled($first['cliente']['nombre'] ?? null)) {
                    $set('clientes.'.$side, $first['cliente']);
                }
            }

            return;
        }

        $was = $get('pagadores_en') ?? 'porcentajes';
        if ($rows === []) {
            $rows = array_map(fn (string $side): array => ['clave' => self::newKey(), 'rol' => $side, 'valor' => '50', 'cliente' => [...self::fromPayer(null), ...(array) $get('clientes.'.$side)]], Calculator::ROLES);
            $was = 'porcentajes';
        }
        if ($was !== $state) {
            $rows = self::reshare($rows, $state, self::base((array) $livewire->data, $record));
        }
        $set('pagadores', array_combine(array_map(fn (): string => (string) Str::uuid(), $rows), $rows));
        $set('pagadores_en', $state);
    }

    /**
     * Percentages as amounts of that base, or the other way round. When they added up they still do: the last one takes
     * what is left. Without a price, or with something badly written, they are left to be filled in.
     *
     * @param  non-empty-list<array<string, mixed>>  $rows
     * @return non-empty-list<array<string, mixed>>
     */
    private static function reshare(array $rows, string $to, ?int $base): array
    {
        $amounts = $to === 'importes';
        $shares = array_map(fn (array $row): ?string => $amounts ? Figures::percent($row['valor'] ?? null) : Figures::amount($row['valor'] ?? null), $rows);
        if ($base === null || $base <= 0 || ! array_all($shares, fn (?string $share): bool => $amounts ? TariffRules::isPercent($share) : TariffRules::isAmount($share))) {
            return array_map(fn (array $row): array => [...$row, 'valor' => null], $rows);
        }
        $euros = BigDecimal::ofUnscaledValue($base, 2);
        [$from, $whole, $scale] = $amounts ? [BigDecimal::of(100), $euros, 2] : [$euros, BigDecimal::of(100), 4];
        $exact = array_reduce($shares, fn (BigDecimal $sum, string $share): BigDecimal => $sum->plus($share), BigDecimal::zero())->isEqualTo($from);
        $left = $whole;
        foreach ($shares as $i => $share) {
            $value = $exact && $i === count($shares) - 1 ? $left : $whole->multipliedBy($share)->dividedBy($from, $scale, RoundingMode::Down);
            $left = $left->minus($value);
            $text = $value->strippedOfTrailingZeros()->toString();
            $rows[$i]['valor'] = $amounts ? Figures::shown($text) : Figures::shownPercent($text);
        }

        return $rows;
    }

    /**
     * What the shares lack to add up, in words; null when they do or are not written one by one.
     *
     * @param  array{tipo: ?string, pagadores: list<array<string, mixed>>}  $split
     */
    private static function missing(array $split, ?int $base): ?string
    {
        $percent = $split['tipo'] === 'porcentajes';
        if (! in_array($split['tipo'], self::CUSTOM, true)) {
            return null;
        }
        $sum = BigDecimal::zero();
        foreach ($split['pagadores'] as $payer) {
            $share = $payer['valor'] ?? '0';
            if (! ($percent ? TariffRules::isPercent($share) : TariffRules::isAmount($share))) {
                return __('traspasos.reparto.mal_escrito');
            }
            $sum = $sum->plus($share);
        }
        if (! $percent && $base === null) {
            return __('traspasos.reparto.sin_base');
        }
        $left = ($percent ? BigDecimal::of(100) : BigDecimal::ofUnscaledValue((int) $base, 2))->minus($sum);
        if ($left->isZero()) {
            return null;
        }
        $much = $percent ? Figures::shownPercent($left->abs()->strippedOfTrailingZeros()->toString()).' %' : Figures::euros($left->abs()->withPointMovedRight(2)->toInt());

        return __('traspasos.reparto.'.($left->isNegative() ? 'sobra' : 'falta'), ['valor' => $much]);
    }

    /**
     * What there is to share, in cents: the service with its supplements and adjustments, before VAT.
     *
     * @param  array<string, mixed>  $data
     */
    private static function base(array $data, ?Quote $quote): ?int
    {
        if ($quote?->editable() === false) {
            return $quote->resultado['servicio']['base'] ?? null;
        }
        $asked = [...self::entrada([...$data, 'reparto_tipo' => 'vendedor']), 'revision' => null];
        try {
            return Quotes::preview(self::team(), [...$asked, 'ajustes' => self::typed($asked)], $quote)['servicio']['base'] ?? null;
        } catch (TransferException) {
            return null;
        }
    }

    /**
     * The adjustments already typed and of what is being priced: a row just added does not hide the total.
     *
     * @param  array<string, mixed>  $asked
     * @return list<array<string, mixed>>
     */
    private static function typed(array $asked): array
    {
        $rows = array_filter($asked['ajustes'], fn (array $row): bool => $row['valor'] !== null && $asked[$row['sobre'] === 'revision' ? 'revision' : 'modalidad'] !== null);

        return array_values(array_map(fn (array $row): array => [...$row, 'concepto' => filled($row['concepto']) ? $row['concepto'] : '…'], $rows));
    }

    /** @param  array<string, mixed>  $data */
    private static function reviewed(array $data): bool
    {
        return ($data['modalidad'] ?? null) === self::ONLY_REVIEW || (bool) ($data['con_revision'] ?? false);
    }

    /**
     * The payers written one by one, when that is how it is shared.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private static function listed(array $data): array
    {
        return ($data['modalidad'] ?? null) !== self::ONLY_REVIEW && in_array($data['reparto_tipo'] ?? null, self::CUSTOM, true) ? self::rows($data['pagadores'] ?? null) : [];
    }

    /**
     * The sides that pay something and are not in the list, whose details go in a block of their own.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function sides(array $data): array
    {
        $rows = self::listed($data);
        $type = $data['reparto_tipo'] ?? 'vendedor';
        $sides = match (true) {
            $rows !== [], ($data['modalidad'] ?? null) === self::ONLY_REVIEW => [],
            $type === 'mitades' => Calculator::ROLES,
            default => array_values(array_intersect(Calculator::ROLES, [$type])),
        };
        $orders = self::reviewed($data) ? ($data['revision']['contrata'] ?? null) : null;
        if (in_array($orders, Calculator::ROLES, true) && ! in_array($orders, [...$sides, ...array_column($rows, 'rol')], true)) {
            $sides[] = $orders;
        }

        return $sides;
    }

    /**
     * Who may order the review: a side means the first payer of that side, so only the others are listed by name.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private static function orderers(array $data): array
    {
        $rows = array_values(array_filter(self::listed($data), fn (array $row): bool => in_array($row['rol'] ?? null, Calculator::ROLES, true) && filled($row['clave'] ?? null)));
        $names = self::names(array_map(fn (array $row): array => ['clave' => $row['clave'], 'rol' => $row['rol'], 'nombre' => $row['cliente']['nombre'] ?? null], $rows));
        $options = self::texts('partes', Calculator::ROLES);
        foreach ($rows as $row) {
            $side = self::orderer($row['clave'], $rows);
            $options[$side] = $names[$row['clave']];
        }

        return $options;
    }

    /**
     * How the form calls whoever orders the review: the side for its first payer, the key for the rest.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private static function orderer(string $key, array $rows): string
    {
        $row = array_find($rows, fn (array $row): bool => $row['clave'] === $key);
        $first = $row === null ? null : array_find($rows, fn (array $one): bool => $one['rol'] === $row['rol']);

        return $first !== null && $first['clave'] === $key ? $first['rol'] : $key;
    }

    /**
     * @param  list<array{clave: string, rol: string, nombre: ?string}>  $payers
     * @return array<string, string>
     */
    private static function names(array $payers): array
    {
        $all = array_count_values(array_column($payers, 'rol'));
        $seen = [];
        $names = [];
        foreach ($payers as $payer) {
            $seen[$payer['rol']] = ($seen[$payer['rol']] ?? 0) + 1;
            $side = __('traspasos.partes.'.$payer['rol']).($all[$payer['rol']] > 1 ? ' '.$seen[$payer['rol']] : '');
            $names[$payer['clave']] = filled($payer['nombre']) ? $side.' · '.$payer['nombre'] : $side;
        }

        return $names;
    }

    /** The schedule the options come from: the one the price will be calculated with (see App\Transfers\Quotes). */
    private static function tariff(?Quote $quote): ?Tariff
    {
        if ($quote?->editable() === false) {
            return $quote->tariff;
        }
        for ($former = $quote?->replaces; $former !== null; $former = $former->replaces) {
            if ($former->aceptado_at !== null) {
                return $former->tariff ?? Tariff::current(self::team());
            }
        }

        return Tariff::current(self::team());
    }

    /** @return list<array{clave: string, nombre: string, desde: ?string}> */
    private static function levels(?Quote $quote): array
    {
        return self::tariff($quote)->valores['C']['niveles'] ?? [];
    }

    private static function pricedByHand(mixed $level, ?Quote $quote): bool
    {
        $found = array_find(self::levels($quote), fn (array $row): bool => $row['clave'] === $level);

        return $found !== null && ($found['desde'] ?? null) === null;
    }

    /** @return array<string, string> the supplements of that service, with what they cost only for whoever may know it */
    private static function supplements(string $modality, ?Quote $quote): array
    {
        $rows = array_filter(self::tariff($quote)->valores['suplementos'] ?? [], fn (array $row): bool => in_array($modality, $row['modalidades'], true));
        $rates = self::may(TransferAccess::RATES);

        return array_column(array_map(fn (array $row): array => [
            'clave' => $row['clave'],
            'texto' => $row['nombre'].($rates ? ' ('.($row['tipo'] === 'porcentaje' ? Figures::shownPercent($row['valor']).' %' : Figures::shown($row['valor']).' €').')' : ''),
        ], $rows), 'texto', 'clave');
    }

    private static function from(?string $euros): string
    {
        return $euros === null ? __('traspasos.ayudas.a_medida') : __('traspasos.ayudas.desde', ['importe' => Figures::shown($euros).' €']);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private static function texts(string $group, array $keys): array
    {
        return array_combine($keys, array_map(fn (string $key): string => __('traspasos.'.$group.'.'.$key), $keys));
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    private static function newKey(): string
    {
        return 'p'.Str::lower(Str::random(12));
    }
}
