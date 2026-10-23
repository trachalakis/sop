<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Doctrine\ORM\EntityRepository;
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
