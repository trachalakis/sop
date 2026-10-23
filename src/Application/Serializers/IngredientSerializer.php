<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Ingredient;

final class IngredientSerializer
{
    /**
     * @param array{cost: float, shareOfBatch: float} $line this ingredient's entry in RecipeCost::$lines
     * @param string|null $problem the kind of the problem RecipeCost reported on this line, if any
     */
    public static function toArray(Ingredient $ingredient, array $line, ?string $problem): array
    {
        $supply = $ingredient->getSupply();
        $preparation = $ingredient->getPreparation();
        // A line whose record is gone has neither: it reports `missing_record` and no kind, ref or name.
        $kind = $supply !== null ? 'supply' : ($preparation !== null ? 'preparation' : null);
        $ref = $supply ?? $preparation;
        return [
            'id' => $ingredient->getId(),
            'kind' => $kind,
            'refId' => $ref?->getId(),
            'name' => $ref?->getName(),
            'quantity' => $ingredient->getQuantity(),
            'unit' => $ingredient->getUnit(),
            'cost' => $line['cost'],
            'shareOfBatch' => $line['shareOfBatch'],
            'problem' => $problem,
        ];
    }
}
