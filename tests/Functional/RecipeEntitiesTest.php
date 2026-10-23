<?php

declare(strict_types=1);

namespace Tests\Functional;

use Doctrine\ORM\EntityManager;
use Domain\Entities\Ingredient;
use Domain\Entities\MenuItem;
use Domain\Entities\Recipe;
use Domain\Entities\Supply;
use Domain\Enums\RecipeKind;
use Tests\Support\DatabaseTestCase;

final class RecipeEntitiesTest extends DatabaseTestCase
{
    public static function makeRecipe(EntityManager $em, string $name, RecipeKind $kind, float $yield, string $yieldUnit): Recipe
    {
        $recipe = new Recipe();
        $recipe->setName($name);
        $recipe->setKind($kind);
        $recipe->setYield($yield);
        $recipe->setYieldUnit($yieldUnit);
        $em->persist($recipe);
        return $recipe;
    }

    public static function makeIngredient(EntityManager $em, Recipe $recipe, ?Supply $supply, ?Recipe $prep, float $quantity, string $unit): Ingredient
    {
        $ingredient = new Ingredient();
        $ingredient->setRecipe($recipe);
        $ingredient->setSupply($supply);
        $ingredient->setPreparation($prep);
        $ingredient->setQuantity($quantity);
        $ingredient->setUnit($unit);
        $recipe->getIngredients()->add($ingredient);
        $em->persist($ingredient);
        return $ingredient;
    }

    public function test_a_recipe_serves_several_menu_items(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Section');
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'Alpha', 5.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'Beta', 6.0, 2);
        $recipe = self::makeRecipe($this->em, 'Shared', RecipeKind::dish, 1.0, 'portion');
        $a->setRecipe($recipe);
        $b->setRecipe($recipe);
        $this->em->flush();
        [$recipeId, $aId, $bId] = [$recipe->getId(), $a->getId(), $b->getId()];
        $this->em->clear();

        $reloaded = $this->em->find(Recipe::class, $recipeId);
        $ids = array_map(fn(MenuItem $i) => $i->getId(), $reloaded->getMenuItems()->toArray());
        $this->assertSame([$aId, $bId], $ids);
        $this->assertSame($recipeId, $this->em->find(MenuItem::class, $aId)->getRecipe()->getId());
    }

    public function test_kind_and_yield_round_trip(): void
    {
        $recipe = self::makeRecipe($this->em, 'Stock', RecipeKind::prep, 900.0, 'g');
        $this->em->flush();
        $id = $recipe->getId();
        $this->em->clear();

        $reloaded = $this->em->find(Recipe::class, $id);
        $this->assertSame(RecipeKind::prep, $reloaded->getKind());
        $this->assertSame(900.0, $reloaded->getYield());
        $this->assertSame('g', $reloaded->getYieldUnit());
    }

    public function test_supply_cost_per_base(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, 'Group ' . bin2hex(random_bytes(3)));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, 'Supply ' . bin2hex(random_bytes(3)), 9.0);
        $supply->setBaseUnit('pc');
        $supply->setBaseQuantity(30.0);
        $this->em->flush();
        $id = $supply->getId();
        $this->em->clear();

        $reloaded = $this->em->find(Supply::class, $id);
        $this->assertSame('pc', $reloaded->getBaseUnit());
        $this->assertSame(30.0, $reloaded->getBaseQuantity());
        $this->assertSame(0.3, $reloaded->costPerBase());

        $reloaded->setBaseQuantity(null);
        $this->assertNull($reloaded->costPerBase());
        $reloaded->setBaseQuantity(0.0);
        $this->assertNull($reloaded->costPerBase());
    }

    public function test_find_menu_item_recipes_is_keyed_by_menu_item_id(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Section');
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'Alpha', 5.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'Beta', 6.0, 2);
        $none = MenuEntitiesTest::makeItem($this->em, $section, 'Gamma', 7.0, 3);
        $recipe = self::makeRecipe($this->em, 'Shared', RecipeKind::dish, 1.0, 'portion');
        $a->setRecipe($recipe);
        $b->setRecipe($recipe);
        $this->em->flush();
        [$recipeId, $aId, $bId, $noneId] = [$recipe->getId(), $a->getId(), $b->getId(), $none->getId()];
        $this->em->clear();

        $map = $this->em->getRepository(Recipe::class)->findMenuItemRecipes();
        $this->assertSame($recipeId, $map[$aId]->getId());
        $this->assertSame($recipeId, $map[$bId]->getId());
        $this->assertArrayNotHasKey($noneId, $map);
    }
}
