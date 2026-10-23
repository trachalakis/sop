<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Ingredient;
use Domain\Entities\MenuItem;
use Domain\Entities\Recipe;
use Domain\Services\RecipeCost;

final class RecipeSerializer
{
    /** One row of the list; costs come from the service, never from the browser. */
    public static function summary(Recipe $recipe, RecipeCost $cost, int $menuItemCount, int $usedInCount): array
    {
        return [
            'id' => $recipe->getId(),
            'name' => $recipe->getName() ?? '',
            'kind' => $recipe->getKind()->value,
            'yield' => $recipe->getYield(),
            'yieldUnit' => $recipe->getYieldUnit(),
            'perUnitCost' => $cost->perUnit,
            'batchCost' => $cost->batch,
            'ingredientCount' => $recipe->getIngredients()->count(),
            'menuItemCount' => $menuItemCount,
            'usedInCount' => $usedInCount,
            'hasProblems' => $cost->problems !== [],
        ];
    }

    /**
     * The summary plus everything the editor shows.
     *
     * `problems` is this recipe's own: trouble inside a preparation arrives as `nested_problem` on the
     * line that uses it, and the detail stays in that preparation's own record.
     *
     * @param Ingredient[] $usedIn the ingredient rows that use this recipe as a preparation
     */
    public static function detail(Recipe $recipe, RecipeCost $cost, array $usedIn): array
    {
        // Only the items the page can show: the same active, non-archived set the list payload offers.
        $menuItems = array_values(array_filter(
            $recipe->getMenuItems()->toArray(),
            fn(MenuItem $item) => $item->getIsActive() && !$item->getIsArchived()
        ));
        $usedInRecipes = array_unique(array_map(fn(Ingredient $i) => $i->getRecipe()->getId(), $usedIn));

        $problemByLine = [];
        foreach ($cost->problems as $problem) {
            if ($problem['ingredientId'] !== null) {
                $problemByLine[$problem['ingredientId']] ??= $problem['kind'];
            }
        }

        $ingredients = $recipe->getIngredients()->toArray();
        usort($ingredients, fn(Ingredient $a, Ingredient $b) => $a->getId() <=> $b->getId());

        return self::summary($recipe, $cost, count($menuItems), count($usedInRecipes)) + [
            'method' => $recipe->getComments() ?? '',
            'ingredients' => array_map(
                fn(Ingredient $i) => IngredientSerializer::toArray(
                    $i,
                    $cost->lines[$i->getId()] ?? ['cost' => 0.0, 'shareOfBatch' => 0.0],
                    $problemByLine[$i->getId()] ?? null
                ),
                $ingredients
            ),
            'menuItems' => array_map(fn(MenuItem $item) => [
                'id' => $item->getId(),
                'name' => MenuItemRefSerializer::nameOf($item),
                'menuName' => $item->getMenuSection()->getMenu()->getName(),
                'price' => $item->getPrice(),
                'foodCost' => $item->getPrice() > 0 ? $cost->perUnit / $item->getPrice() : null,
            ], $menuItems),
            'usedIn' => array_map(fn(Ingredient $i) => [
                'recipeId' => $i->getRecipe()->getId(),
                'name' => $i->getRecipe()->getName() ?? '',
                'kind' => $i->getRecipe()->getKind()->value,
                'quantity' => $i->getQuantity(),
                'unit' => $i->getUnit(),
            ], $usedIn),
            'problems' => $cost->problems,
        ];
    }
}
