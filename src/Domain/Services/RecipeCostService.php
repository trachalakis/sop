<?php

declare(strict_types=1);

namespace Domain\Services;

use DateTimeInterface;
use Domain\Entities\Ingredient;
use Domain\Entities\Recipe;

/**
 * Rolls a recipe's cost up from its supplies and from the preparations it uses.
 *
 * A supply line costs quantity * price / baseQuantity: the quantity is always in the supply's own
 * base unit, so the ingredient's unit label never enters the arithmetic.
 */
final class RecipeCostService
{
    public function costOf(Recipe $recipe, ?DateTimeInterface $at = null): RecipeCost
    {
        $memo = [];
        return $this->compute($recipe, $at, [], $memo);
    }

    /**
     * @param array<int, true> $visited recipe ids on the path from the root to this recipe
     * @param array<int, RecipeCost> $memo results already computed during this call
     */
    private function compute(Recipe $recipe, ?DateTimeInterface $at, array $visited, array &$memo): RecipeCost
    {
        $recipeId = $recipe->getId();
        if (isset($memo[$recipeId])) {
            return $memo[$recipeId];
        }
        $visited[$recipeId] = true;

        $costs = [];
        $problems = [];
        foreach ($recipe->getIngredients() as $ingredient) {
            $costs[$ingredient->getId()] = $this->lineCost($ingredient, $at, $visited, $memo, $problems);
        }

        $batch = array_sum($costs);
        $lines = [];
        foreach ($costs as $ingredientId => $cost) {
            $lines[$ingredientId] = ['cost' => $cost, 'shareOfBatch' => $batch > 0 ? $cost / $batch : 0.0];
        }

        $perUnit = 0.0;
        $yield = (float) $recipe->getYield();
        // A yield the API would now refuse (it floors it at 0.001) can still sit in older data, and
        // dividing by it overflows: INF cannot be JSON-encoded, so it would throw on every read of this
        // recipe instead of being shown as something to fix. Both unusable yields report the same way.
        $divided = $yield > 0 ? $batch / $yield : INF;
        if (is_finite($divided)) {
            $perUnit = $divided;
        } else {
            $problems[] = ['ingredientId' => null, 'kind' => 'zero_yield'];
        }

        $result = new RecipeCost((float) $batch, $perUnit, $lines, $this->unique($problems));
        // A result that was cut short by a cycle depends on where the walk started, so it is not reusable.
        if (!in_array('cycle', array_column($result->problems, 'kind'), true)) {
            $memo[$recipeId] = $result;
        }
        return $result;
    }

    /**
     * @param array<int, true> $visited
     * @param array<int, RecipeCost> $memo
     * @param list<array{ingredientId: ?int, kind: string}> $problems collects what this line could not cost
     */
    private function lineCost(Ingredient $ingredient, ?DateTimeInterface $at, array $visited, array &$memo, array &$problems): float
    {
        $supply = $ingredient->getSupply();
        if ($supply !== null) {
            $baseQuantity = $supply->getBaseQuantity();
            if ($baseQuantity === null || $baseQuantity == 0.0) {
                $problems[] = ['ingredientId' => $ingredient->getId(), 'kind' => 'missing_base_quantity'];
                return 0.0;
            }
            $price = $at !== null ? $supply->getPriceAt($at) : $supply->getPrice();
            return $ingredient->getQuantity() * ($price / $baseQuantity);
        }

        $preparation = $ingredient->getPreparation();
        if ($preparation === null) {
            $problems[] = ['ingredientId' => $ingredient->getId(), 'kind' => 'missing_record'];
            return 0.0;
        }
        if (isset($visited[$preparation->getId()])) {
            $problems[] = ['ingredientId' => $ingredient->getId(), 'kind' => 'cycle'];
            return 0.0;
        }

        $nested = $this->compute($preparation, $at, $visited, $memo);
        // Re-attribute what went wrong below to this recipe's own line, so every problem
        // resolves against `lines` and a parent never claims a nested recipe's fault as its own.
        // A cycle keeps its kind: this line leads into it.
        foreach ($nested->problems as $problem) {
            $problems[] = [
                'ingredientId' => $ingredient->getId(),
                'kind' => $problem['kind'] === 'cycle' ? 'cycle' : 'nested_problem',
            ];
        }
        return $ingredient->getQuantity() * $nested->perUnit;
    }

    /**
     * @param list<array{ingredientId: ?int, kind: string}> $problems
     * @return list<array{ingredientId: ?int, kind: string}>
     */
    private function unique(array $problems): array
    {
        $seen = [];
        $unique = [];
        foreach ($problems as $problem) {
            $key = ($problem['ingredientId'] ?? '') . ':' . $problem['kind'];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $unique[] = $problem;
            }
        }
        return $unique;
    }
}
