<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

use App\Albaranes\AlbaranLine;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\Tariff;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * One version of the fee schedule as a form: figures as they are written in Spain and one service per line. It is only
 * reached by whoever may see the fees. What is wrong with it is said by TariffRules, and does not stop saving a draft.
 */
final class TariffForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)
            ->disabled(fn (?Tariff $record): bool => $record === null || ! TariffResource::editable($record))
            ->components([
                Html::make(fn (Tariff $record): View => view('traspasos::tarifa', ['tarifa' => $record, 'problemas' => $record->estado === 'borrador' ? TariffRules::problems($record->valores) : []])),
                Section::make(__('traspasos.tarifa.general'))->compact()->columns(['default' => 1, 'sm' => 2])->schema([
                    Select::make('iva')->label(__('traspasos.campos.iva'))->options(array_combine(AlbaranLine::VAT_RATES, array_map(fn (int|string $rate): string => $rate.' %', AlbaranLine::VAT_RATES)))->required(),
                    TextInput::make('vigencia_dias')->label(__('traspasos.tarifa.vigencia_dias'))->integer()->minValue(1)->maxValue(365)->required(),
                ]),
                self::modality('A', [
                    self::rows('A.tramos', 'tramos')->helperText(__('traspasos.tarifa.tramos_ayuda'))->schema([
                        self::figure('hasta')->placeholder(__('traspasos.tarifa.sin_limite')),
                        self::figure('fijo'),
                        self::figure('porcentaje', '%'),
                        Select::make('sobre')->label(__('traspasos.tarifa.sobre'))->options(['exceso' => __('traspasos.tarifa.sobre_exceso'), 'total' => __('traspasos.tarifa.sobre_total')]),
                        self::figure('minimo'),
                    ])->columns(['default' => 1, 'sm' => 2, 'lg' => 5]),
                ]),
                self::modality('B', [
                    self::rows('B.tramos', 'tramos')->helperText(__('traspasos.tarifa.tramos_ayuda'))->schema([
                        self::figure('hasta')->placeholder(__('traspasos.tarifa.sin_limite')),
                        self::figure('desde')->required(),
                    ])->columns(['default' => 1, 'sm' => 2]),
                ]),
                self::modality('C', [
                    self::rows('C.niveles', 'niveles')->schema([
                        Hidden::make('clave'),
                        self::name(),
                        self::figure('desde')->placeholder(__('traspasos.ayudas.a_medida')),
                    ])->columns(['default' => 1, 'sm' => 2]),
                ]),
                Section::make(__('traspasos.campos.suplementos'))->compact()->collapsible()->schema([
                    self::rows('suplementos', 'suplementos')->schema([
                        Hidden::make('clave'),
                        self::name(),
                        Select::make('tipo')->label(__('traspasos.campos.tipo'))->options(['fijo' => __('traspasos.tarifa.fijo'), 'porcentaje' => __('traspasos.tarifa.porcentaje')])->default('fijo')->selectablePlaceholder(false)->required(),
                        self::figure('valor', null)->required(),
                        CheckboxList::make('modalidades')->label(__('traspasos.tarifa.modalidades'))->options(array_combine(TariffRules::MODALITIES, array_map(fn (string $m): string => __('traspasos.modalidades_cortas.'.$m), TariffRules::MODALITIES)))->required(),
                    ])->columns(['default' => 1, 'sm' => 2, 'lg' => 4]),
                ]),
            ]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function fromValues(array $values): array
    {
        $figures = fn (mixed $rows, array $percents = []): array => array_map(
            fn (array $row): array => Arr::map($row, fn (mixed $value, string $key): mixed => match (true) {
                in_array($key, $percents, true) => Figures::shownPercent($value),
                in_array($key, ['hasta', 'fijo', 'minimo', 'desde'], true) => Figures::shown($value),
                default => $value,
            }),
            array_values((array) $rows),
        );
        $lines = fn (mixed $list): string => implode("\n", (array) $list);

        return [
            'iva' => $values['iva'] ?? null, 'vigencia_dias' => $values['vigencia_dias'] ?? null,
            'A' => ['tramos' => $figures($values['A']['tramos'] ?? [], ['porcentaje'])],
            'B' => ['tramos' => $figures($values['B']['tramos'] ?? [])],
            'C' => ['niveles' => $figures($values['C']['niveles'] ?? [])],
            'suplementos' => array_map(fn (array $row): array => [...$row, 'valor' => ($row['tipo'] ?? null) === 'porcentaje' ? Figures::shownPercent($row['valor'] ?? null) : Figures::shown($row['valor'] ?? null)], array_values((array) ($values['suplementos'] ?? []))),
            'hitos' => Arr::mapWithKeys(TariffRules::MODALITIES, fn (string $m): array => [$m => $figures($values['hitos'][$m] ?? [], ['porcentaje'])]),
            'servicios' => [
                'A' => ['vendedor' => $lines($values['servicios']['A']['vendedor'] ?? []), 'comprador' => $lines($values['servicios']['A']['comprador'] ?? [])],
                'B' => ['vendedor' => $lines($values['servicios']['B']['vendedor'] ?? []), 'comprador' => $lines($values['servicios']['B']['comprador'] ?? [])],
                'C' => $lines($values['servicios']['C'] ?? []),
            ],
            'exclusiones' => Arr::mapWithKeys(TariffRules::MODALITIES, fn (string $m): array => [$m => $lines($values['exclusiones'][$m] ?? [])]),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function toValues(array $data): array
    {
        $rows = fn (mixed $rows, callable $row): array => array_map($row, array_values((array) $rows));
        $lines = fn (mixed $text): array => array_values(array_filter(array_map(trim(...), preg_split('/\R/u', (string) $text) ?: []), fn (string $line): bool => $line !== ''));
        $named = fn (array $row): array => ['clave' => filled($row['clave'] ?? null) ? $row['clave'] : self::key((string) ($row['nombre'] ?? '')), 'nombre' => trim((string) ($row['nombre'] ?? ''))];

        return [
            'iva' => (string) ($data['iva'] ?? ''), 'vigencia_dias' => (int) ($data['vigencia_dias'] ?? 0),
            'A' => ['tramos' => $rows($data['A']['tramos'] ?? [], fn (array $row): array => [
                'hasta' => Figures::amount($row['hasta'] ?? null), 'fijo' => Figures::amount($row['fijo'] ?? null), 'porcentaje' => $percent = Figures::percent($row['porcentaje'] ?? null),
                'sobre' => $percent === null ? null : ($row['sobre'] ?? null), 'minimo' => Figures::amount($row['minimo'] ?? null),
            ])],
            'B' => ['tramos' => $rows($data['B']['tramos'] ?? [], fn (array $row): array => ['hasta' => Figures::amount($row['hasta'] ?? null), 'desde' => Figures::amount($row['desde'] ?? null)])],
            'C' => ['niveles' => $rows($data['C']['niveles'] ?? [], fn (array $row): array => [...$named($row), 'desde' => Figures::amount($row['desde'] ?? null)])],
            'suplementos' => $rows($data['suplementos'] ?? [], fn (array $row): array => [...$named($row), 'tipo' => $row['tipo'] ?? null,
                'valor' => ($row['tipo'] ?? null) === 'porcentaje' ? Figures::percent($row['valor'] ?? null) : Figures::amount($row['valor'] ?? null), 'modalidades' => array_values((array) ($row['modalidades'] ?? []))]),
            'hitos' => Arr::mapWithKeys(TariffRules::MODALITIES, fn (string $m): array => [$m => $rows($data['hitos'][$m] ?? [], fn (array $row): array => ['nombre' => trim((string) ($row['nombre'] ?? '')), 'porcentaje' => Figures::percent($row['porcentaje'] ?? null)])]),
            'servicios' => [
                'A' => ['vendedor' => $lines($data['servicios']['A']['vendedor'] ?? null), 'comprador' => $lines($data['servicios']['A']['comprador'] ?? null)],
                'B' => ['vendedor' => $lines($data['servicios']['B']['vendedor'] ?? null), 'comprador' => $lines($data['servicios']['B']['comprador'] ?? null)],
                'C' => $lines($data['servicios']['C'] ?? null),
            ],
            'exclusiones' => Arr::mapWithKeys(TariffRules::MODALITIES, fn (string $m): array => [$m => $lines($data['exclusiones'][$m] ?? null)]),
        ];
    }

    /** @return array<string, mixed> a schedule still to be filled in: this repository is public and has no figures */
    public static function blank(): array
    {
        return self::toValues(['iva' => '21', 'vigencia_dias' => 30]);
    }

    /**
     * What changed from one version to the next.
     *
     * @return list<array{donde: string, antes: ?string, ahora: ?string}>
     */
    public static function differences(Tariff $before, Tariff $now): array
    {
        [$old, $new] = [self::flat($before->valores), self::flat($now->valores)];
        $rows = [];
        foreach (array_keys($old + $new) as $path) {
            if (($old[$path] ?? null) !== ($new[$path] ?? null)) {
                $rows[] = ['donde' => self::path($path), 'antes' => $old[$path] ?? null, 'ahora' => $new[$path] ?? null];
            }
        }

        return $rows;
    }

    /**
     * What each modality has of its own and, in all of them, how it is paid and what goes in its papers.
     *
     * @param  list<Component>  $prices
     */
    private static function modality(string $m, array $prices): Section
    {
        $list = fn (string $name, string $label): Textarea => Textarea::make($name)->label(__('traspasos.tarifa.'.$label))->rows(4)->maxLength(5000);

        return Section::make(__('traspasos.modalidades.'.$m))->compact()->collapsible()->schema([
            ...$prices,
            self::rows('hitos.'.$m, 'hitos')->helperText(__('traspasos.tarifa.hitos_ayuda'))->schema([self::name(), self::figure('porcentaje', '%')->required()])->columns(['default' => 1, 'sm' => 2]),
            Group::make([
                ...($m === 'C' ? [$list('servicios.C', 'servicios')] : [$list('servicios.'.$m.'.vendedor', 'servicios_vendedor'), $list('servicios.'.$m.'.comprador', 'servicios_comprador')]),
                $list('exclusiones.'.$m, 'exclusiones'),
            ])->columns(['default' => 1, 'lg' => $m === 'C' ? 2 : 3]),
        ]);
    }

    private static function rows(string $path, string $label): Repeater
    {
        return Repeater::make($path)->label(__('traspasos.tarifa.'.$label))->defaultItems(0)->maxItems(30)->reorderableWithButtons()->reorderableWithDragAndDrop(false)->addActionLabel(__('traspasos.tarifa.anadir'));
    }

    private static function name(): TextInput
    {
        return TextInput::make('nombre')->label(__('traspasos.tarifa.nombre'))->maxLength(200)->required();
    }

    private static function figure(string $name, ?string $unit = '€'): TextInput
    {
        return TextInput::make($name)->label(__('traspasos.tarifa.'.$name))->inputMode('decimal')->suffix($unit)->maxLength(20);
    }

    private static function key(string $name): string
    {
        $slug = Str::slug($name, '_');

        return Str::limit(preg_match('/^[a-z]/', $slug) === 1 ? $slug : 'n_'.$slug, 40, '');
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    private static function flat(array $values): array
    {
        return array_map(strval(...), array_filter(Arr::dot($values), fn (mixed $value): bool => is_scalar($value)));
    }

    /** «A.tramos.2.porcentaje» → «Comercialización · Tramos · 3 · Porcentaje». */
    private static function path(string $path): string
    {
        return implode(' · ', array_map(fn (string $step): string => match (true) {
            ctype_digit($step) => (string) ((int) $step + 1),
            in_array($step, TariffRules::MODALITIES, true) => __('traspasos.modalidades_cortas.'.$step),
            in_array($step, ['vendedor', 'comprador'], true) => __('traspasos.partes.'.$step),
            default => __('traspasos.tarifa.'.$step),
        }, explode('.', $path)));
    }
}
