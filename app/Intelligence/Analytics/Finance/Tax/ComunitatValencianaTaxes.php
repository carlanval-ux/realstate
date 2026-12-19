<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Tax;

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Traced;

/**
 * Impuestos de compra de vivienda en la Comunitat Valenciana para hechos
 * imponibles devengados desde el 1 de junio de 2026.
 *
 * Tipos comprobados el 19/12/2026 en los textos consolidados del BOE:
 * - Ley 13/1997 de la Generalitat (BOE-A-1998-8202, última actualización 10/08/2026):
 *   art. 13.Uno: ITP 9 %, y 11 % si el valor supera 1.000.000 € (redacción de la
 *   Ley 5/2025, art. 33, desde el 01/06/2026); art. 14: AJD 0,1 % en la primera
 *   copia de la escritura de vivienda habitual (Uno.a) y 1,4 % en los demás casos
 *   (Cuatro, redacción de la Ley 5/2025, art. 34, desde el 01/06/2026).
 * - Ley 37/1992 del IVA (BOE-A-1992-28740, última actualización 25/11/2026):
 *   art. 91.Uno.1.7º: 10 % en viviendas; art. 91.Dos.1.6º: 4 % en viviendas de
 *   protección oficial de régimen especial o promoción pública entregadas por el promotor.
 *
 * Base del ITP y del AJD: el mayor entre el precio y el valor de referencia del
 * Catastro (art. 10 del Real Decreto Legislativo 1/1993, en la redacción de la
 * Ley 11/2021). Base del IVA: el precio.
 *
 * No aplica los tipos reducidos del ITP (art. 13.Dos a Cinco: jóvenes, familias
 * numerosas, discapacidad, VPO…) porque dependen de quién compra. Si uno aplica,
 * se usa {@see CustomTaxRates} con el tipo como hipótesis del usuario.
 */
final readonly class ComunitatValencianaTaxes implements AcquisitionTaxPolicy
{
    public const string VERSION = 'cv-2026-06-01';

    public const string VALID_FROM = '2026-06-01';

    public const string CHECKED_ON = '2026-12-19';

    public const string SOURCE_ITP = 'Ley 13/1997 de la Generalitat, art. 13.Uno (redacción de la Ley 5/2025, art. 33; hechos imponibles desde el 01/06/2026). BOE-A-1998-8202, texto consolidado a 10/08/2026.';

    public const string SOURCE_AJD = 'Ley 13/1997 de la Generalitat, art. 14.Uno.a (vivienda habitual) y art. 14.Cuatro (redacción de la Ley 5/2025, art. 34; desde el 01/06/2026). BOE-A-1998-8202, texto consolidado a 10/08/2026.';

    public const string SOURCE_IVA = 'Ley 37/1992 del IVA, art. 91.Uno.1.7º (viviendas) y art. 91.Dos.1.6º (VPO de régimen especial o promoción pública). BOE-A-1992-28740, texto consolidado a 25/11/2026.';

    public const string ITP_GENERAL = '9';

    public const string ITP_OVER_THRESHOLD = '11';

    public const string ITP_THRESHOLD_EUROS = '1000000';

    public const string AJD_GENERAL = '1.4';

    public const string AJD_HABITUAL_RESIDENCE = '0.1';

    public const string VAT_HOUSING = '10';

    public const string VAT_PROTECTED_SPECIAL = '4';

    /**
     * @param  string|null  $accrualDate  Fecha prevista de la escritura (AAAA-MM-DD). Antes del 01/06/2026 regían otros tipos.
     * @param  bool  $protectedSpecialRegime  Vivienda de protección oficial de régimen especial o promoción pública (IVA 4 %).
     */
    public function __construct(
        public ?string $accrualDate = null,
        public bool $protectedSpecialRegime = false,
    ) {
        if ($accrualDate !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $accrualDate)) {
            throw new InvalidFinanceInput("«{$accrualDate}» no es una fecha AAAA-MM-DD.");
        }

        if ($accrualDate !== null && $accrualDate < self::VALID_FROM) {
            throw new InvalidFinanceInput('Estos tipos rigen para escrituras desde el 01/06/2026. Para una fecha anterior, indica los tipos a mano.');
        }
    }

    public function key(): string
    {
        return self::VERSION.($this->protectedSpecialRegime ? '+vpo-especial' : '');
    }

    public function assess(Money $price, ?Money $referenceValue, TransactionType $type, bool $habitualResidence): TaxAssessment
    {
        $warnings = [];
        $base = $referenceValue === null ? $price : Money::max($price, $referenceValue);

        if ($referenceValue === null) {
            $warnings[] = 'No has indicado el valor de referencia del Catastro: el ITP o el AJD se calculan sobre el precio. Si el valor de referencia es mayor, Hacienda liquida sobre él.';
        }

        if ($type === TransactionType::SecondHand) {
            $overThreshold = $base->isGreaterThan(Money::euros(self::ITP_THRESHOLD_EUROS));
            $rate = $this->verified($overThreshold ? self::ITP_OVER_THRESHOLD : self::ITP_GENERAL, self::SOURCE_ITP);
            $warnings[] = 'No se aplican los tipos reducidos del ITP (jóvenes, familias numerosas, discapacidad, VPO…) porque dependen de quién compra. Si te corresponde uno, indica el tipo a mano.';

            if ($habitualResidence) {
                $warnings[] = 'En segunda mano, que sea vivienda habitual no cambia el tipo general del ITP.';
            }

            return new TaxAssessment([
                TaxLine::apply('itp', 'Impuesto sobre Transmisiones Patrimoniales (ITP)', $base, $rate),
            ], $warnings);
        }

        $vat = $this->verified($this->protectedSpecialRegime ? self::VAT_PROTECTED_SPECIAL : self::VAT_HOUSING, self::SOURCE_IVA);
        $stamp = $this->verified($habitualResidence ? self::AJD_HABITUAL_RESIDENCE : self::AJD_GENERAL, self::SOURCE_AJD);

        return new TaxAssessment([
            TaxLine::apply('iva', 'Impuesto sobre el Valor Añadido (IVA)', $price, $vat),
            TaxLine::apply('ajd', 'Actos Jurídicos Documentados (AJD)', $base, $stamp),
        ], $warnings);
    }

    /**
     * @return Traced<Rate>
     */
    private function verified(string $percent, string $source): Traced
    {
        return Traced::verified(Rate::percent($percent), $source, self::CHECKED_ON);
    }
}
