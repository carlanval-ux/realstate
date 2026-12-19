<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

enum Scenario: string
{
    case Pessimistic = 'pesimista';
    case Base = 'base';
    case Optimistic = 'optimista';

    public function label(): string
    {
        return match ($this) {
            self::Pessimistic => 'Pesimista',
            self::Base => 'Base',
            self::Optimistic => 'Optimista',
        };
    }
}
