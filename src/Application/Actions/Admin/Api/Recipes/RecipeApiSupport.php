<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Doctrine\ORM\EntityManager;
use Application\Serializers\RecipeSerializer;
use Domain\Entities\Recipe;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\RecipesRepository;
use Domain\Repositories\SuppliesRepository;
use Domain\Services\RecipeCostService;

/** Lookups, the cost service and the flush+cache-clear step shared by the recipes API actions. */
final class RecipeApiSupport
{
    public function __construct(
        private RecipesRepository $recipes,
        private SuppliesRepository $supplies,
        private MenuItemsRepository $menuItems,
        private RecipeCostService $cost,
        private EntityManager $em
    ) {
    }

    public function recipes(): RecipesRepository
    {
        return $this->recipes;
    }

    public function supplies(): SuppliesRepository
    {
        return $this->supplies;
    }

    public function menuItems(): MenuItemsRepository
    {
        return $this->menuItems;
    }

    /** The cost service. It keys on ids, so cost and serialize only after a flush. */
    public function cost(): RecipeCostService
    {
        return $this->cost;
    }

    /**
     * The `{recipe, summary}` pair every recipe write answers with: the recalculated detail and the list row.
     * The recipe must be flushed (the cost service keys on ids).
     *
     * @return array{recipe: array, summary: array}
     */
    public function pair(Recipe $recipe): array
    {
        $cost = $this->cost->costOf($recipe);
        $detail = RecipeSerializer::detail($recipe, $cost, $this->recipes->ingredientsUsing($recipe));
        return [
            'recipe' => $detail,
            'summary' => RecipeSerializer::summary($recipe, $cost, $detail['menuItemCount'], $detail['usedInCount']),
        ];
    }

    /** @return array<int, array{id: string, label: string}> the units a recipe or ingredient can be measured in */
    public function units(): array
    {
        return [
            ['id' => 'g', 'label' => 'Γραμμάρια'],
            ['id' => 'ml', 'label' => 'Μιλιλίτρα'],
            ['id' => 'pc', 'label' => 'Τεμάχια'],
            ['id' => 'portion', 'label' => 'Μερίδα'],
        ];
    }

    /** The recipe, or null when there is none with that id (the caller answers 404). */
    public function recipeOr404(int $id): ?Recipe
    {
        return $this->recipes->find($id);
    }

    public function em(): EntityManager
    {
        return $this->em;
    }

    public function flush(): void
    {
        $this->em->flush();
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }
}
