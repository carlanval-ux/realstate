<?php

use App\Intelligence\Analytics\Finance\AssetType;
use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\InvestmentInput;
use App\Intelligence\Analytics\Finance\MethodologyNotAvailable;
use App\Intelligence\Analytics\Finance\MethodologyRegistry;
use App\Intelligence\Analytics\Finance\Residential\ResidentialMethodology;
use App\Intelligence\Analytics\Finance\Residential\ResidentialResult;
use Tests\Unit\Intelligence\Finance\Support\FinanceFixtures;

it('analyses residential investments through the registry', function () {
    $registry = MethodologyRegistry::default();
    $result = $registry->analyze(FinanceFixtures::secondHand());

    expect($result)->toBeInstanceOf(ResidentialResult::class)
        ->and($registry->available())->toBe([AssetType::Residential])
        ->and($registry->for(AssetType::Residential)->version())->toBe('residencial-1.0.0');
});

it('refuses the asset types that still need their own methodology instead of using the residential model', function (AssetType $type) {
    expect(MethodologyRegistry::default()->has($type))->toBeFalse()
        ->and(fn () => MethodologyRegistry::default()->for($type))
        ->toThrow(MethodologyNotAvailable::class, $type->label());
})->with([
    AssetType::Hotel,
    AssetType::BuildingsAndPortfolios,
    AssetType::Retail,
    AssetType::LandAndDevelopment,
    AssetType::MortgageCreditAssignment,
    AssetType::AuctionAssignment,
]);

it('only accepts a residential input in the residential methodology', function () {
    $other = new class() implements InvestmentInput
    {
        public function assetType(): AssetType
        {
            return AssetType::Hotel;
        }

        public function tracedInputs(): array
        {
            return [];
        }
    };

    expect(fn () => (new ResidentialMethodology())->analyze($other))->toThrow(InvalidFinanceInput::class)
        ->and(fn () => MethodologyRegistry::default()->analyze($other))->toThrow(MethodologyNotAvailable::class, 'Activos hoteleros');
});
