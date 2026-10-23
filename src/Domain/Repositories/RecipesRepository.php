<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Doctrine\ORM\EntityRepository;
use Domain\Entities\Ingredient;
use Domain\Entities\MenuItem;
use Domain\Entities\Recipe;

class RecipesRepository extends EntityRepository
{
    /** @return array<int, Recipe> the recipe of every menu item that has one, keyed by menu-item id */
    public function findMenuItemRecipes(): array
    {
        $menuItems = $this->getEntityManager()->createQueryBuilder()
            ->select('mi', 'r', 'i', 's', 'ph')
            ->from(MenuItem::class, 'mi')
            ->join('mi.recipe', 'r')
            ->leftJoin('r.ingredients', 'i')
            ->leftJoin('i.supply', 's')
            ->leftJoin('s.priceHistory', 'ph')
            ->where('mi.recipe IS NOT NULL')
            ->getQuery()
            ->getResult();

        $recipes = [];
        foreach ($menuItems as $menuItem) {
            $recipes[$menuItem->getId()] = $menuItem->getRecipe();
        }
        return $recipes;
    }

    /**
     * Every recipe, ordered by name, with its ingredients and their supplies fetch-joined so the list
     * can be costed in memory. Nested preparations are recipes in this same result, so they resolve
     * from the identity map instead of costing a query each.
     *
     * @return Recipe[]
     */
    public function findAllForList(): array
    {
        return $this->getEntityManager()->createQuery(
            'SELECT r, i, s FROM ' . Recipe::class . ' r
             LEFT JOIN r.ingredients i
             LEFT JOIN i.supply s
             ORDER BY r.name ASC, r.id ASC, i.id ASC'
        )->getResult();
    }

    /** @return array<int, int> number of active, non-archived menu items linked to each recipe, keyed by recipe id */
    public function menuItemCounts(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT recipe_id, COUNT(*) AS n FROM menu_items WHERE recipe_id IS NOT NULL AND is_active AND NOT is_archived GROUP BY recipe_id'
        );
        return array_column(array_map(fn(array $r) => [(int) $r['recipe_id'], (int) $r['n']], $rows), 1, 0);
    }

    /** @return array<int, int> number of distinct recipes that use each preparation, keyed by preparation id */
    public function usedInCounts(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT preparation_id, COUNT(DISTINCT recipe_id) AS n FROM ingredients
             WHERE preparation_id IS NOT NULL GROUP BY preparation_id'
        );
        return array_column(array_map(fn(array $r) => [(int) $r['preparation_id'], (int) $r['n']], $rows), 1, 0);
    }

    /**
     * The ingredient rows that consume a preparation, ordered by the consuming recipe's name.
     *
     * @return Ingredient[]
     */
    public function ingredientsUsing(Recipe $preparation): array
    {
        return $this->getEntityManager()->createQuery(
            'SELECT i, r FROM ' . Ingredient::class . ' i JOIN i.recipe r
             WHERE i.preparation = :preparation ORDER BY r.name ASC, i.id ASC'
        )->setParameter('preparation', $preparation)->getResult();
    }

    public function persist(Recipe $recipe): void
    {
        $this->getEntityManager()->persist($recipe);
        $this->getEntityManager()->flush();
    }

    public function delete(Recipe $recipe): void
    {
        $this->getEntityManager()->remove($recipe);
        $this->getEntityManager()->flush();
    }
}
