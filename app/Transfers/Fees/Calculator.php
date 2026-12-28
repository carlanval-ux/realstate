<?php

declare(strict_types=1);

namespace App\Transfers\Fees;

use App\Albaranes\AlbaranLine;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Transfers\TransferAccess;
use App\Transfers\TransferException;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;

/**
 * The fees of a transfer: one price for the service, whoever pays it, plus the independent review for whoever orders it.
 * Pure: no database and no floats. Amounts come in as decimal strings and go out as whole cents.
 *
 * @phpstan-type Split array{tipo: string, pagadores: list<array{clave: string, rol: string, valor: string}>}
 * @phpstan-type Adjustment array{sobre: string, signo: string, tipo: string, valor: string, concepto: string}
 * @phpstan-type Review array{nivel: string, precio: ?string, contrata: string, areas: list<string>, ejercicios: ?string, sociedades: ?string, centros: ?string, volumen: ?string, muestras: ?string, profesionales: ?string, plazo_dias: ?string, entregables: ?string, suplementos: list<string>}
 * @phpstan-type Request array{modalidad: ?string, precio: ?string, origen_precio: string, exclusiones: list<array{concepto: string, importe: string}>, suplementos: list<string>, ajustes: list<Adjustment>, revision: ?Review, iva: ?string, complejidad: array{factores: list<string>, notas: ?string}, reparto: Split}
 */
final class Calculator
{
    public const ROLES = ['vendedor', 'comprador'];

    /** Whose price it is: the one the client asks for, the one we recommend after valuing the business or the final one of the transfer. */
    public const ORIGINS = ['inicial', 'recomendado', 'definitivo'];

    public const EXCLUSIONS = ['fianza', 'inmueble', 'existencias', 'otro'];

    public const AREAS = ['juridica', 'financiera', 'fiscal', 'laboral', 'administrativa', 'contractual', 'licencias', 'activos'];

    /** To be thought about before quoting. They never change the price by themselves. */
    public const FACTORS = ['trabajadores', 'establecimientos', 'titulares', 'estructura_societaria', 'facturacion', 'documentacion', 'licencias', 'deudas',
        'contratos_pendientes', 'maquinaria_financiada', 'pagos_aplazados', 'garantias', 'arrendador', 'contingencias', 'urgencia', 'especialistas'];

    public const SPLITS = ['vendedor', 'comprador', 'mitades', 'porcentajes', 'importes'];

    public const MAX_PAYERS = 10;

    /** Rows in any other list: a form never has that many. */
    private const MAX_ROWS = 30;

    /**
     * @param  array<string, mixed>  $valores  of an approved fee schedule (TariffRules)
     * @param  array<string, mixed>  $entrada  as it comes from the form
     * @return array<string, mixed>
     *
     * @throws TransferException
     */
    public static function calculate(array $valores, array $entrada): array
    {
        if (TariffRules::problems($valores) !== []) {
            throw new TransferException('tarifa_no_valida');
        }
        $entrada = self::clean($entrada);
        $modality = $entrada['modalidad'];
        $asked = $entrada['revision'];
        if ($modality === null && $asked === null) {
            throw new TransferException('sin_servicio');
        }

        $price = Money::euros($entrada['precio'] ?? '0');
        if ($modality !== null && ! $price->isPositive()) {
            throw new TransferException('falta_precio');
        }
        $excluded = Money::zero()->plus(...array_map(fn (array $row): Money => Money::euros($row['importe']), $entrada['exclusiones']));
        if ($excluded->isPositive() && ! $price->isGreaterThan($excluded)) {
            throw new TransferException('exclusiones_superan');
        }
        $net = $price->minus($excluded);

        $adjustments = ['servicio' => [], 'revision' => []];
        $permissions = [];
        foreach ($entrada['ajustes'] as $adjustment) {
            if (($adjustment['sobre'] === 'servicio' ? $modality : $asked) === null) {
                throw new TransferException('ajuste_sin_destino', ['concepto' => $adjustment['concepto']]);
            }
            $adjustments[$adjustment['sobre']][] = $adjustment;
            $permissions[] = $adjustment['signo'] === 'suma' ? TransferAccess::ADJUST : TransferAccess::DISCOUNT;
        }

        $service = null;
        if ($modality !== null) {
            [$bracket, $gross, $formula] = $modality === 'A' ? self::commission($valores['A']['tramos'], $net) : self::startingPrice($valores['B']['tramos'], $net);
            $service = ['modalidad' => $modality, 'tramo' => $bracket, 'bruto' => $gross->cents,
                ...self::extras($valores, $modality, $gross, $entrada['suplementos'], $adjustments['servicio']), 'formula' => $formula];
        }

        $review = null;
        if ($asked !== null) {
            $level = array_find($valores['C']['niveles'], fn (array $level): bool => $level['clave'] === $asked['nivel']) ?? throw new TransferException('nivel_no_valido');
            if (($level['desde'] ?? null) === null) {
                $permissions[] = TransferAccess::ADJUST;
            }
            $gross = Money::euros($level['desde'] ?? $asked['precio'] ?? throw new TransferException('falta_precio_revision'));
            $review = ['nivel' => $level['clave'], 'nombre' => $level['nombre'], 'contrata' => $asked['contrata'], 'bruto' => $gross->cents,
                ...self::extras($valores, 'C', $gross, $asked['suplementos'], $adjustments['revision'])];
        }

        $rate = $entrada['iva'] ?? (string) $valores['iva'];
        $base = Money::fromCents(($service['base'] ?? 0) + ($review['base'] ?? 0));
        $vat = $base->times(Rate::percent($rate));
        [$payers, $orders] = self::payers($service['base'] ?? null, $review['base'] ?? null, $entrada['reparto'], $asked['contrata'] ?? null, $vat->cents);
        if ($review !== null) {
            $review['contrata'] = $orders;
        }
        $texts = fn (mixed $list): array => array_values((array) $list);

        return [
            'precio' => $price->cents, 'excluido' => $excluded->cents, 'base_calculo' => $net->cents,
            'servicio' => $service, 'revision' => $review,
            'base' => $base->cents, 'iva_porcentaje' => $rate, 'iva' => $vat->cents, 'total' => $base->plus($vat)->cents,
            'pagadores' => $payers,
            'permisos' => array_values(array_unique($permissions)),
            'hitos' => ['servicio' => $modality === null ? [] : $texts($valores['hitos'][$modality]), 'revision' => $review === null ? [] : $texts($valores['hitos']['C'])],
            'servicios' => [
                'vendedor' => $modality === null ? [] : $texts($valores['servicios'][$modality]['vendedor'] ?? []),
                'comprador' => $modality === null ? [] : $texts($valores['servicios'][$modality]['comprador'] ?? []),
                'revision' => $review === null ? [] : $texts($valores['servicios']['C'] ?? []),
            ],
            'exclusiones' => [
                'servicio' => $modality === null ? [] : $texts($valores['exclusiones'][$modality] ?? []),
                'revision' => $review === null ? [] : $texts($valores['exclusiones']['C'] ?? []),
            ],
            'vigencia_dias' => (int) $valores['vigencia_dias'],
        ];
    }

    /**
     * The same frozen price, shared in another way: base, VAT and total stay as they are and the review stays with whoever
     * ordered it (same payer or, when gone, the first one of that side).
     *
     * @param  array<string, mixed>  $resultado
     * @param  array<string, mixed>  $reparto
     * @return array<string, mixed>
     *
     * @throws TransferException
     */
    public static function redistribute(array $resultado, array $reparto): array
    {
        if (($resultado['servicio'] ?? null) === null) {
            throw new TransferException('sin_reparto');
        }
        $split = self::cleanSplit($reparto);
        $orders = $resultado['revision']['contrata'] ?? null;
        if ($orders !== null) {
            $role = array_column($resultado['pagadores'], 'rol', 'clave')[$orders];
            $orders = (array_column($split['pagadores'], 'rol', 'clave')[$orders] ?? null) === $role ? $orders : $role;
        }
        [$payers, $orders] = self::payers($resultado['servicio']['base'], $resultado['revision']['base'] ?? null, $split, $orders, $resultado['iva']);
        if ($orders !== null) {
            $resultado['revision']['contrata'] = $orders;
        }

        return [...$resultado, 'pagadores' => $payers];
    }

    /**
     * What the business is sold for: the price of the transfer plus the fees of the service, before VAT and without the
     * independent review. Only in A. It is never what the fees are calculated on.
     *
     * @param  array<string, mixed>  $resultado
     */
    public static function salePrice(array $resultado): ?int
    {
        return ($resultado['servicio']['modalidad'] ?? null) === 'A' ? $resultado['precio'] + $resultado['servicio']['base'] : null;
    }

    /**
     * The part of the fees that does not depend on the price, in cents and before VAT: the fixed amount of the bracket
     * contracted or, without one, its minimum. The same when the price is a closed one, and never more than the fees agreed.
     * Null when the bracket has neither, and out of A.
     *
     * @param  array<string, mixed>  $resultado
     */
    public static function fixedPart(array $resultado): ?int
    {
        $service = $resultado['servicio'] ?? null;
        $formula = $service['formula'] ?? [];
        $fixed = ($formula['fijo'] ?? 0) ?: ($formula['minimo'] ?? 0);

        return $fixed === 0 ? null : min($fixed, $service['base']);
    }

    /**
     * What the formula of a bracket gives for a price, in cents, whichever bracket that price falls in.
     *
     * @param  array{fijo: ?int, porcentaje: ?string, sobre: ?string, limite: int, minimo: ?int}  $formula
     */
    public static function applied(array $formula, int $price): int
    {
        $fee = Money::fromCents($formula['fijo'] ?? 0);
        if ($formula['porcentaje'] !== null) {
            $fee = $fee->plus(Money::fromCents(max(0, $price - $formula['limite']))->times(Rate::percent($formula['porcentaje'])));
        }

        return max($fee->cents, $formula['minimo'] ?? 0);
    }

    /**
     * What was asked for with every key in its place and nothing else: what is not known is dropped and what is badly
     * written is refused. Cleaning it twice changes nothing.
     *
     * @param  array<string, mixed>  $entrada
     * @return Request
     *
     * @throws TransferException
     */
    public static function clean(array $entrada): array
    {
        $review = $entrada['revision'] ?? null;
        $complexity = is_array($entrada['complejidad'] ?? null) ? $entrada['complejidad'] : [];
        $vat = $entrada['iva'] ?? null;

        return [
            'modalidad' => blank($entrada['modalidad'] ?? null) ? null : self::choice($entrada['modalidad'], ['A', 'B'], 'modalidad_no_valida'),
            'precio' => self::amount($entrada['precio'] ?? null, 'precio'),
            'origen_precio' => blank($entrada['origen_precio'] ?? null) ? self::ORIGINS[0] : self::choice($entrada['origen_precio'], self::ORIGINS, 'origen_no_valido'),
            'exclusiones' => array_map(fn (array $row): array => [
                'concepto' => self::choice($row['concepto'] ?? null, self::EXCLUSIONS, 'exclusion_no_valida'),
                'importe' => self::amount($row['importe'] ?? null, 'exclusion') ?? '0',
            ], self::rows($entrada['exclusiones'] ?? null)),
            'suplementos' => self::keys($entrada['suplementos'] ?? null),
            'ajustes' => array_map(fn (array $row): array => [
                'sobre' => self::choice($row['sobre'] ?? null, ['servicio', 'revision'], 'ajuste_no_valido'),
                'signo' => self::choice($row['signo'] ?? null, ['suma', 'descuento'], 'ajuste_no_valido'),
                'tipo' => $type = self::choice($row['tipo'] ?? null, ['importe', 'porcentaje'], 'ajuste_no_valido'),
                'valor' => ($type === 'porcentaje' ? self::percent($row['valor'] ?? null) : self::amount($row['valor'] ?? null, 'ajuste')) ?? throw new TransferException('ajuste_no_valido'),
                'concepto' => self::text($row['concepto'] ?? null, 200) ?? throw new TransferException('ajuste_sin_concepto'),
            ], self::rows($entrada['ajustes'] ?? null)),
            'revision' => blank($review) ? null : self::cleanReview(is_array($review) ? $review : throw new TransferException('datos_no_validos')),
            'iva' => blank($vat) ? null : self::choice(is_int($vat) ? (string) $vat : $vat, array_map(strval(...), AlbaranLine::VAT_RATES), 'iva_no_valido'),
            'complejidad' => [
                'factores' => array_values(array_intersect(self::FACTORS, self::keys($complexity['factores'] ?? null))),
                'notas' => self::text($complexity['notas'] ?? null, 2000),
            ],
            'reparto' => self::cleanSplit($entrada['reparto'] ?? null),
        ];
    }

    /** Free text, or null when there is none. */
    public static function text(mixed $value, int $max): ?string
    {
        if ($value !== null && ! is_string($value) && ! is_int($value)) {
            throw new TransferException('datos_no_validos');
        }
        $text = trim((string) $value);
        if (mb_strlen($text) > $max) {
            throw new TransferException('texto_largo', ['max' => $max]);
        }

        return $text === '' ? null : $text;
    }

    /**
     * @param  array<string, mixed>  $review
     * @return Review
     */
    private static function cleanReview(array $review): array
    {
        $text = fn (string $key): ?string => self::text($review[$key] ?? null, 1000);
        $orders = $review['contrata'] ?? null;

        return [
            'nivel' => self::text($review['nivel'] ?? null, 40) ?? throw new TransferException('nivel_no_valido'),
            'precio' => self::amount($review['precio'] ?? null, 'revision'),
            'contrata' => self::isKey($orders) ? $orders : throw new TransferException('contrata_no_valido'),
            'areas' => array_values(array_intersect(self::AREAS, self::keys($review['areas'] ?? null))),
            'ejercicios' => $text('ejercicios'), 'sociedades' => $text('sociedades'), 'centros' => $text('centros'), 'volumen' => $text('volumen'),
            'muestras' => $text('muestras'), 'profesionales' => $text('profesionales'), 'plazo_dias' => $text('plazo_dias'), 'entregables' => $text('entregables'),
            'suplementos' => self::keys($review['suplementos'] ?? null),
        ];
    }

    /**
     * Without a split, the seller engages it all: there may be no buyer yet.
     *
     * @return Split
     */
    private static function cleanSplit(mixed $split): array
    {
        if ($split !== null && ! is_array($split)) {
            throw new TransferException('reparto_no_valido');
        }
        $type = blank($split['tipo'] ?? null) ? 'vendedor' : self::choice($split['tipo'], self::SPLITS, 'reparto_no_valido');
        if (! in_array($type, ['porcentajes', 'importes'], true)) {
            return ['tipo' => $type, 'pagadores' => []];
        }
        $payers = [];
        foreach (self::rows($split['pagadores'] ?? null) as $row) {
            $key = $row['clave'] ?? null;
            $role = self::choice($row['rol'] ?? null, self::ROLES, 'pagador_no_valido');
            // A key that reads as a side can only be of that side, or the review could go to the other one.
            if (! self::isKey($key) || in_array($key, array_column($payers, 'clave'), true) || (in_array($key, self::ROLES, true) && $key !== $role)) {
                throw new TransferException('pagador_no_valido');
            }
            $value = $type === 'porcentajes' ? self::percent($row['valor'] ?? null) : self::amount($row['valor'] ?? null, 'reparto');
            $payers[] = ['clave' => $key, 'rol' => $role, 'valor' => $value ?? '0'];
        }

        return ['tipo' => $type, 'pagadores' => $payers];
    }

    /**
     * A: which bracket, its price and the formula of that bracket alone.
     *
     * @param  array<array<string, mixed>>  $brackets
     * @return array{int, Money, array{fijo: ?int, porcentaje: ?string, sobre: ?string, limite: int, minimo: ?int}}
     */
    private static function commission(array $brackets, Money $price): array
    {
        [$number, $bracket, $above] = self::bracket($brackets, $price);
        $fixed = isset($bracket['fijo']) ? Money::euros($bracket['fijo']) : null;
        $minimum = isset($bracket['minimo']) ? Money::euros($bracket['minimo']) : null;
        $percent = isset($bracket['porcentaje']) ? (string) $bracket['porcentaje'] : null;
        $over = $percent === null ? null : $bracket['sobre'];
        $formula = ['fijo' => $fixed?->cents, 'porcentaje' => $percent, 'sobre' => $over, 'limite' => $over === 'exceso' ? $above->cents : 0, 'minimo' => $minimum?->cents];

        return [$number, Money::fromCents(self::applied($formula, $price->cents)), $formula];
    }

    /**
     * B: the least it costs for that price.
     *
     * @param  array<array<string, mixed>>  $brackets
     * @return array{int, Money, null}
     */
    private static function startingPrice(array $brackets, Money $price): array
    {
        [$number, $bracket] = self::bracket($brackets, $price);

        return [$number, Money::euros($bracket['desde']), null];
    }

    /**
     * The one the price falls in, counted from 1, and the limit it starts from. Upper limits belong to their own bracket.
     *
     * @param  array<array<string, mixed>>  $brackets
     * @return array{int, array<string, mixed>, Money}
     */
    private static function bracket(array $brackets, Money $price): array
    {
        $above = Money::zero();
        foreach (array_values($brackets) as $i => $bracket) {
            $limit = isset($bracket['hasta']) ? Money::euros($bracket['hasta']) : null;
            if ($limit === null || ! $price->isGreaterThan($limit)) {
                return [$i + 1, $bracket, $above];
            }
            $above = $limit;
        }

        throw new TransferException('tarifa_no_valida');
    }

    /**
     * Supplements over the price of the schedule; adjustments, each of them, over that price with its supplements.
     *
     * @param  array<string, mixed>  $valores
     * @param  list<string>  $keys
     * @param  list<Adjustment>  $adjustments
     * @return array{suplementos: list<array{clave: string, nombre: string, importe: int}>, ajustes: list<array{concepto: string, importe: int}>, base: int}
     */
    private static function extras(array $valores, string $modality, Money $gross, array $keys, array $adjustments): array
    {
        $supplements = [];
        $subtotal = $gross;
        foreach ($keys as $key) {
            $supplement = array_find($valores['suplementos'] ?? [], fn (array $row): bool => $row['clave'] === $key);
            if ($supplement === null || ! in_array($modality, $supplement['modalidades'], true)) {
                throw new TransferException('suplemento_no_valido', ['clave' => $key]);
            }
            $amount = $supplement['tipo'] === 'porcentaje' ? $gross->times(Rate::percent($supplement['valor'])) : Money::euros($supplement['valor']);
            $supplements[] = ['clave' => $key, 'nombre' => $supplement['nombre'], 'importe' => $amount->cents];
            $subtotal = $subtotal->plus($amount);
        }

        $lines = [];
        $base = $subtotal;
        foreach ($adjustments as $adjustment) {
            $amount = $adjustment['tipo'] === 'porcentaje' ? $subtotal->times(Rate::percent($adjustment['valor'])) : Money::euros($adjustment['valor']);
            $amount = $adjustment['signo'] === 'descuento' ? $amount->negated() : $amount;
            $lines[] = ['concepto' => $adjustment['concepto'], 'importe' => $amount->cents];
            $base = $base->plus($amount);
        }
        if ($base->isNegative()) {
            throw new TransferException('descuento_excesivo');
        }

        return ['suplementos' => $supplements, 'ajustes' => $lines, 'base' => $base->cents];
    }

    /**
     * Who pays what, in cents that always add up to the single price, and the key of whoever ordered the review.
     *
     * @param  Split  $split
     * @return array{list<array{clave: string, rol: string, porcentaje: ?string, servicio: int, revision: int, base: int, iva: int, total: int}>, ?string}
     */
    private static function payers(?int $service, ?int $review, array $split, ?string $orders, int $vat): array
    {
        $shares = $service === null ? [] : self::share($service, $split);
        if ($review !== null) {
            $payer = array_find($shares, fn (array $share): bool => $share['clave'] === $orders) ?? array_find($shares, fn (array $share): bool => $share['rol'] === $orders);
            if ($payer === null) {
                // Not among those who pay the service, or nobody does: a payer of the review alone.
                $payer = in_array($orders, self::ROLES, true) ? ['clave' => $orders, 'rol' => $orders]
                    : array_find($split['pagadores'], fn (array $row): bool => $row['clave'] === $orders) ?? throw new TransferException('contrata_no_valido');
                $shares[] = ['clave' => $payer['clave'], 'rol' => $payer['rol'], 'porcentaje' => $service === null ? null : '0', 'servicio' => 0];
            }
            $orders = $payer['clave'];
        }

        $payers = array_map(fn (array $share): array => [...$share, 'revision' => $mine = $review !== null && $share['clave'] === $orders ? $review : 0, 'base' => $share['servicio'] + $mine], $shares);
        $taxes = self::allocate($vat, array_column($payers, 'base'));

        return [array_map(fn (array $payer, int $tax): array => [...$payer, 'iva' => $tax, 'total' => $payer['base'] + $tax], $payers, $taxes), $orders];
    }

    /**
     * @param  Split  $split
     * @return list<array{clave: string, rol: string, porcentaje: ?string, servicio: int}>
     */
    private static function share(int $service, array $split): array
    {
        $payers = match ($split['tipo']) {
            'mitades' => array_map(fn (string $role): array => ['clave' => $role, 'rol' => $role, 'valor' => '50'], self::ROLES),
            'vendedor', 'comprador' => [['clave' => $split['tipo'], 'rol' => $split['tipo'], 'valor' => '100']],
            default => $split['pagadores'],
        };
        if ($payers === [] || count($payers) > self::MAX_PAYERS) {
            throw new TransferException('pagadores_numero', ['max' => self::MAX_PAYERS]);
        }

        if ($split['tipo'] === 'importes') {
            $cents = array_map(fn (array $payer): int => Money::euros($payer['valor'])->cents, $payers);
            if (array_sum($cents) !== $service) {
                throw new TransferException('reparto_no_suma_base', ['suma' => self::euros(array_sum($cents)), 'base' => self::euros($service)]);
            }
        } else {
            // Ten-thousandths: percentages carry four decimals at most.
            $weights = array_map(fn (array $payer): int => BigDecimal::of($payer['valor'])->withPointMovedRight(4)->toInt(), $payers);
            if (array_sum($weights) !== 1_000_000) {
                throw new TransferException('reparto_no_suma_100', ['suma' => str_replace('.', ',', BigDecimal::ofUnscaledValue(array_sum($weights), 4)->strippedOfTrailingZeros()->toString())]);
            }
            $cents = self::allocate($service, $weights);
        }

        return array_map(fn (array $payer, int $share): array => [
            'clave' => $payer['clave'], 'rol' => $payer['rol'],
            'porcentaje' => $split['tipo'] === 'importes' ? null : BigDecimal::of($payer['valor'])->strippedOfTrailingZeros()->toString(),
            'servicio' => $share,
        ], $payers, $cents);
    }

    /**
     * Shares whole cents by weight, the odd ones for the largest remainders (a tie, for the first): the sum is always exact.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    private static function allocate(int $cents, array $weights): array
    {
        $whole = array_sum($weights);
        if ($whole === 0) {
            return array_map(fn (): int => 0, $weights);
        }
        $shares = [];
        $remainders = [];
        foreach ($weights as $weight) {
            $product = BigInteger::of($cents)->multipliedBy($weight);
            $shares[] = $product->quotient($whole)->toInt();
            $remainders[] = $product->remainder($whole)->toInt();
        }
        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, $cents - array_sum($shares)) as $i) {
            $shares[$i]++;
        }

        return array_values($shares);
    }

    private static function amount(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! TariffRules::isAmount($value)) {
            $text = is_int($value) || is_string($value) ? (string) $value : '';
            throw new TransferException(preg_match('/^\d+\.\d{3,}$/D', $text) === 1 ? 'importe_decimales' : 'importe_no_valido',
                ['valor' => mb_strimwidth($text, 0, 30, '…'), 'campo' => (string) __('traspasos_motivos.campos.'.$field)]);
        }

        return (string) $value;
    }

    private static function percent(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! TariffRules::isPercent($value)) {
            throw new TransferException('porcentaje_no_valido', ['valor' => is_int($value) || is_string($value) ? mb_strimwidth((string) $value, 0, 30, '…') : '']);
        }

        return (string) $value;
    }

    /** @param  list<string>  $allowed */
    private static function choice(mixed $value, array $allowed, string $reason): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : throw new TransferException($reason);
    }

    /** @phpstan-assert-if-true string $value */
    private static function isKey(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z0-9_-]{1,40}$/D', $value) === 1;
    }

    /** @return list<string> */
    private static function keys(mixed $value): array
    {
        $value ??= [];
        if (! is_array($value) || count($value) > self::MAX_ROWS || ! array_all($value, fn (mixed $key): bool => self::isKey($key))) {
            throw new TransferException('datos_no_validos');
        }

        return array_values(array_unique($value));
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        $value ??= [];
        if (! is_array($value) || count($value) > self::MAX_ROWS || ! array_all($value, fn (mixed $row): bool => is_array($row))) {
            throw new TransferException('datos_no_validos');
        }

        return array_values($value);
    }

    private static function euros(int $cents): string
    {
        return str_replace('.', ',', Money::fromCents($cents)->toString());
    }
}
