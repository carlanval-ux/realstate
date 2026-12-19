<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

use App\Intelligence\Analytics\Finance\Residential\ResidentialMethodology;

/**
 * Qué metodología analiza cada tipología. Hoy solo la residencial; las demás
 * fallan con un mensaje claro en lugar de usar el modelo de vivienda.
 */
final class MethodologyRegistry
{
    /** @var array<string, InvestmentMethodology> */
    private array $methodologies = [];

    /**
     * @param  list<InvestmentMethodology>  $methodologies
     */
    public function __construct(array $methodologies = [])
    {
        foreach ($methodologies as $methodology) {
            $this->methodologies[$methodology->assetType()->value] = $methodology;
        }
    }

    public static function default(): self
    {
        return new self([new ResidentialMethodology()]);
    }

    public function has(AssetType $type): bool
    {
        return isset($this->methodologies[$type->value]);
    }

    public function for(AssetType $type): InvestmentMethodology
    {
        return $this->methodologies[$type->value] ?? throw MethodologyNotAvailable::for($type);
    }

    public function analyze(InvestmentInput $input): InvestmentResult
    {
        return $this->for($input->assetType())->analyze($input);
    }

    /**
     * @return list<AssetType>
     */
    public function available(): array
    {
        return array_values(array_filter(AssetType::cases(), fn (AssetType $type): bool => $this->has($type)));
    }
}
