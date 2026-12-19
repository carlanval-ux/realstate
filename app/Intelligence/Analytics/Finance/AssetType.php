<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

/**
 * Tipologías de activo (encargo §6). Cada una tendrá su metodología propia; el
 * modelo residencial no se aplica a las demás.
 */
enum AssetType: string
{
    case Residential = 'residencial';
    case Hotel = 'hotelero';
    case BuildingsAndPortfolios = 'edificios_carteras';
    case Retail = 'locales_comerciales';
    case LandAndDevelopment = 'suelo_promocion';
    case MortgageCreditAssignment = 'cesion_credito_hipotecario';
    case AuctionAssignment = 'cesion_remate';

    public function label(): string
    {
        return match ($this) {
            self::Residential => 'Vivienda en alquiler',
            self::Hotel => 'Activos hoteleros',
            self::BuildingsAndPortfolios => 'Edificios y carteras inmobiliarias',
            self::Retail => 'Locales comerciales',
            self::LandAndDevelopment => 'Suelo y promoción',
            self::MortgageCreditAssignment => 'Cesiones de crédito hipotecario',
            self::AuctionAssignment => 'Cesiones de remate',
        };
    }
}
