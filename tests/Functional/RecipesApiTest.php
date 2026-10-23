<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Recipes\GetRecipe;
use Application\Actions\Admin\Api\Recipes\ListRecipes;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\Recipe;
use Domain\Entities\Supply;
use Domain\Enums\RecipeKind;
use Tests\Support\ApiTestCase;

final class RecipesApiTest extends ApiTestCase
{
    private function supply(string $groupName, string $name, float $price, ?string $baseUnit, ?float $baseQuantity): Supply
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $groupName);
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $name, $price);
        $supply->setBaseUnit($baseUnit);
        $supply->setBaseQuantity($baseQuantity);
        return $supply;
    }

    private function menu(): Menu
    {
        return MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
    }

    /** @return array<string, mixed> */
    private function list(): array
    {
        $response = $this->call(ListRecipes::class, 'GET', '/admin/api/recipes');
        $this->assertSame(200, $response->getStatusCode());
        return $this->json($response);
    }

    /** @return array<string, mixed>|null */
    private function byId(array $rows, int $id): ?array
    {
        foreach ($rows as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    public function test_list_returns_recipes_supplies_menu_items_and_units(): void
    {
        $groupName = $this->unique('Group');
        $flour = $this->supply($groupName, $this->unique('Flour'), 9.0, 'g', 1000.0);
        $crate = $this->supply($groupName, $this->unique('Eggs'), 12.0, null, null);
        $dish = RecipeEntitiesTest::makeRecipe($this->em, 'Zebra ' . $this->unique('dish'), RecipeKind::dish, 2.0, 'portion');
        $other = RecipeEntitiesTest::makeRecipe($this->em, 'Aardvark ' . $this->unique('prep'), RecipeKind::prep, 1000.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $dish, $flour, null, 200.0, 'g');
        $item = MenuEntitiesTest::makeItem($this->em, MenuEntitiesTest::makeSection($this->em, $this->menu(), 'Grill'), 'Burger', 8.0);
        $item->setRecipe($dish);
        $this->em->flush();
        [$dishId, $otherId, $flourId, $crateId] = [$dish->getId(), $other->getId(), $flour->getId(), $crate->getId()];
        $this->em->clear();

        $data = $this->list();

        $this->assertSame(['recipes', 'supplies', 'menuItems', 'units'], array_keys($data));
        $summary = $this->byId($data['recipes'], $dishId);
        $this->assertEqualsWithDelta([
            'id' => $dishId,
            'name' => $dish->getName(),
            'kind' => 'dish',
            'yield' => 2.0,
            'yieldUnit' => 'portion',
            'perUnitCost' => 0.9,
            'batchCost' => 1.8,
            'ingredientCount' => 1,
            'menuItemCount' => 1,
            'usedInCount' => 0,
            'hasProblems' => false,
        ], $summary, 1e-9);
        $this->assertSame('dish', $summary['kind']);
        $this->assertFalse($summary['hasProblems']);

        $empty = $this->byId($data['recipes'], $otherId);
        $this->assertSame(0, $empty['ingredientCount']);
        $this->assertEquals(0.0, $empty['batchCost']); // JSON carries 0.0 as 0

        $ids = array_column($data['recipes'], 'id');
        $this->assertLessThan(array_search($dishId, $ids, true), array_search($otherId, $ids, true), 'recipes are ordered by name');

        $flourRef = $this->byId($data['supplies'], $flourId);
        $this->assertEqualsWithDelta([
            'id' => $flourId,
            'name' => $flour->getName(),
            'groupName' => $groupName,
            'price' => 9.0,
            'priceUnit' => 'kg',
            'baseUnit' => 'g',
            'baseQuantity' => 1000.0,
            'costPerBase' => 0.009,
        ], $flourRef, 1e-9);
        $crateRef = $this->byId($data['supplies'], $crateId);
        $this->assertNull($crateRef['costPerBase']);
        $this->assertNull($crateRef['baseUnit']);
        $this->assertNull($crateRef['baseQuantity']);

        $this->assertSame([
            ['id' => 'g', 'label' => 'Γραμμάρια'],
            ['id' => 'ml', 'label' => 'Μιλιλίτρα'],
            ['id' => 'pc', 'label' => 'Τεμάχια'],
            ['id' => 'portion', 'label' => 'Μερίδα'],
        ], $data['units']);
    }

    public function test_list_menu_items_are_active_and_carry_is_drink(): void
    {
        $menu = $this->menu();
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Bar');
        $archived = MenuEntitiesTest::makeItem($this->em, $section, 'Archived', 4.0, 1);
        $archived->setIsArchived(true);
        $inactive = MenuEntitiesTest::makeItem($this->em, $section, 'Inactive', 4.0, 2);
        $inactive->setIsActive(false);
        $drink = MenuEntitiesTest::makeItem($this->em, $section, 'Beer', 4.5, 3);
        $drink->setIsDrink(true);
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        $food = MenuEntitiesTest::makeItem($this->em, $section, 'Salad', 7.0, 4);
        $food->setRecipe($dish);
        $this->em->flush();
        [$archivedId, $inactiveId, $drinkId, $foodId, $dishId] = [$archived->getId(), $inactive->getId(), $drink->getId(), $food->getId(), $dish->getId()];
        $menuName = $menu->getName();
        $this->em->clear();

        $items = $this->list()['menuItems'];

        $this->assertNull($this->byId($items, $archivedId));
        $this->assertNull($this->byId($items, $inactiveId));
        $this->assertEquals(
            ['id' => $drinkId, 'name' => 'Beer el', 'menuName' => $menuName, 'price' => 4.5, 'recipeId' => null, 'isDrink' => true],
            $this->byId($items, $drinkId)
        );
        $this->assertEquals(
            ['id' => $foodId, 'name' => 'Salad el', 'menuName' => $menuName, 'price' => 7.0, 'recipeId' => $dishId, 'isDrink' => false],
            $this->byId($items, $foodId)
        );
    }

    public function test_detail_carries_ingredients_links_used_in_and_problems(): void
    {
        $group = $this->unique('Group');
        $flour = $this->supply($group, $this->unique('Flour'), 9.0, 'g', 1000.0);
        $salt = $this->supply($group, $this->unique('Salt'), 5.0, 'g', 1000.0);
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Sauce'), RecipeKind::prep, 1000.0, 'g');
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Pie'), RecipeKind::dish, 1.0, 'portion');
        $dish->setComments('Bake it');
        RecipeEntitiesTest::makeIngredient($this->em, $prep, $salt, null, 1000.0, 'g');
        $supplyLine = RecipeEntitiesTest::makeIngredient($this->em, $dish, $flour, null, 200.0, 'g');
        $prepLine = RecipeEntitiesTest::makeIngredient($this->em, $dish, null, $prep, 100.0, 'g');
        $menu = $this->menu();
        $item = MenuEntitiesTest::makeItem($this->em, MenuEntitiesTest::makeSection($this->em, $menu, 'Mains'), 'Pie', 10.0);
        $item->setRecipe($dish);
        $this->em->flush();
        $ids = [$dish->getId(), $prep->getId(), $flour->getId(), $supplyLine->getId(), $prepLine->getId(), $item->getId()];
        [$dishId, $prepId, $flourId, $supplyLineId, $prepLineId, $itemId] = $ids;
        [$dishName, $prepName, $flourName, $menuName] = [$dish->getName(), $prep->getName(), $flour->getName(), $menu->getName()];
        $this->em->clear();

        $response = $this->call(GetRecipe::class, 'GET', "/admin/api/recipes/$dishId", null, ['id' => (string) $dishId]);
        $this->assertSame(200, $response->getStatusCode());
        $recipe = $this->json($response)['recipe'];

        // 200 g of flour at 0.009/g = 1.8, plus 100 g of a sauce at 0.005/g = 0.5.
        $this->assertSame($dishId, $recipe['id']);
        $this->assertSame('Bake it', $recipe['method']);
        $this->assertEqualsWithDelta(2.3, $recipe['perUnitCost'], 1e-9);
        $this->assertEqualsWithDelta(2.3, $recipe['batchCost'], 1e-9);
        $this->assertSame(2, $recipe['ingredientCount']);
        $this->assertSame(1, $recipe['menuItemCount']);
        $this->assertSame([], $recipe['problems']);
        $this->assertFalse($recipe['hasProblems']);
        $this->assertEqualsWithDelta([
            [
                'id' => $supplyLineId, 'kind' => 'supply', 'refId' => $flourId, 'name' => $flourName,
                'quantity' => 200.0, 'unit' => 'g', 'cost' => 1.8, 'shareOfBatch' => 1.8 / 2.3, 'problem' => null,
            ],
            [
                'id' => $prepLineId, 'kind' => 'preparation', 'refId' => $prepId, 'name' => $prepName,
                'quantity' => 100.0, 'unit' => 'g', 'cost' => 0.5, 'shareOfBatch' => 0.5 / 2.3, 'problem' => null,
            ],
        ], $recipe['ingredients'], 1e-9);
        $this->assertCount(1, $recipe['menuItems']);
        $this->assertSame(['id', 'name', 'menuName', 'price', 'foodCost'], array_keys($recipe['menuItems'][0]));
        $this->assertEquals([$itemId, 'Pie el', $menuName, 10.0], array_slice(array_values($recipe['menuItems'][0]), 0, 4));
        $this->assertEqualsWithDelta(2.3 / 10.0, $recipe['menuItems'][0]['foodCost'], 1e-9);
        $this->assertSame([], $recipe['usedIn']);

        $prepResponse = $this->call(GetRecipe::class, 'GET', "/admin/api/recipes/$prepId", null, ['id' => (string) $prepId]);
        $prepDetail = $this->json($prepResponse)['recipe'];
        $this->assertEquals([
            ['recipeId' => $dishId, 'name' => $dishName, 'kind' => 'dish', 'quantity' => 100.0, 'unit' => 'g'],
        ], $prepDetail['usedIn']);
        $this->assertSame(1, $prepDetail['usedInCount']);
        $this->assertSame([], $prepDetail['menuItems']);
    }

    public function test_detail_reports_problems_on_the_offending_line(): void
    {
        $unsized = $this->supply($this->unique('Group'), $this->unique('Crate'), 12.0, null, null);
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        $line = RecipeEntitiesTest::makeIngredient($this->em, $dish, $unsized, null, 3.0, 'pc');
        $this->em->flush();
        [$dishId, $lineId] = [$dish->getId(), $line->getId()];
        $this->em->clear();

        $recipe = $this->json($this->call(GetRecipe::class, 'GET', "/admin/api/recipes/$dishId", null, ['id' => (string) $dishId]))['recipe'];

        $this->assertSame([['ingredientId' => $lineId, 'kind' => 'missing_base_quantity']], $recipe['problems']);
        $this->assertTrue($recipe['hasProblems']);
        $this->assertSame('missing_base_quantity', $recipe['ingredients'][0]['problem']);
        $this->assertEquals(0.0, $recipe['ingredients'][0]['cost']);
    }

    public function test_list_leaves_out_an_inactive_supply_but_a_line_on_it_still_costs(): void
    {
        $retired = $this->supply($this->unique('Group'), $this->unique('Retired'), 9.0, 'g', 1000.0);
        $retired->setIsActive(false);
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        $line = RecipeEntitiesTest::makeIngredient($this->em, $dish, $retired, null, 200.0, 'g');
        $this->em->flush();
        [$retiredId, $dishId, $lineId, $retiredName] = [$retired->getId(), $dish->getId(), $line->getId(), $retired->getName()];
        $this->em->clear();

        $data = $this->list();
        $this->assertNull($this->byId($data['supplies'], $retiredId));
        $this->assertEqualsWithDelta(1.8, $this->byId($data['recipes'], $dishId)['batchCost'], 1e-9);

        $recipe = $this->json($this->call(GetRecipe::class, 'GET', "/admin/api/recipes/$dishId", null, ['id' => (string) $dishId]))['recipe'];
        $this->assertSame($lineId, $recipe['ingredients'][0]['id']);
        $this->assertSame($retiredName, $recipe['ingredients'][0]['name']);
        $this->assertSame($retiredId, $recipe['ingredients'][0]['refId']);
        $this->assertEqualsWithDelta(1.8, $recipe['ingredients'][0]['cost'], 1e-9);
        $this->assertSame([], $recipe['problems']);
    }

    public function test_menu_item_count_covers_only_active_non_archived_items(): void
    {
        $section = MenuEntitiesTest::makeSection($this->em, $this->menu(), 'Mains');
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        $live = MenuEntitiesTest::makeItem($this->em, $section, 'Live', 5.0, 1);
        $old = MenuEntitiesTest::makeItem($this->em, $section, 'Old', 5.0, 2);
        $old->setIsArchived(true);
        $off = MenuEntitiesTest::makeItem($this->em, $section, 'Off', 5.0, 3);
        $off->setIsActive(false);
        foreach ([$live, $old, $off] as $item) {
            $item->setRecipe($dish);
        }
        $this->em->flush();
        [$dishId, $liveId] = [$dish->getId(), $live->getId()];
        $this->em->clear();

        $this->assertSame(1, $this->byId($this->list()['recipes'], $dishId)['menuItemCount']);

        $recipe = $this->json($this->call(GetRecipe::class, 'GET', "/admin/api/recipes/$dishId", null, ['id' => (string) $dishId]))['recipe'];
        $this->assertSame(1, $recipe['menuItemCount']);
        $this->assertSame([$liveId], array_column($recipe['menuItems'], 'id'));
    }

    public function test_pair_returns_the_detail_and_the_matching_summary(): void
    {
        $supply = $this->supply($this->unique('Group'), $this->unique('Flour'), 9.0, 'g', 1000.0);
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Prep'), RecipeKind::prep, 1000.0, 'g');
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $prep, $supply, null, 100.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $dish, null, $prep, 50.0, 'g');
        $this->em->flush();
        [$prepId, $dishId] = [$prep->getId(), $dish->getId()];
        $this->em->clear();

        $pair = $this->container->get(\Application\Actions\Admin\Api\Recipes\RecipeApiSupport::class)
            ->pair($this->em->find(Recipe::class, $prepId));

        $this->assertSame(['recipe', 'summary'], array_keys($pair));
        $this->assertSame($prepId, $pair['summary']['id']);
        $this->assertSame(1, $pair['summary']['usedInCount']);
        $this->assertSame($dishId, $pair['recipe']['usedIn'][0]['recipeId']);
        foreach ($pair['summary'] as $key => $value) {
            $this->assertSame($value, $pair['recipe'][$key], "summary.$key matches the detail");
        }
    }

    public function test_detail_food_cost_is_null_for_a_zero_price_item(): void
    {
        $supply = $this->supply($this->unique('Group'), $this->unique('Flour'), 9.0, 'g', 1000.0);
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $dish, $supply, null, 100.0, 'g');
        $item = MenuEntitiesTest::makeItem($this->em, MenuEntitiesTest::makeSection($this->em, $this->menu(), 'Free'), 'Freebie', 0.0);
        $item->setRecipe($dish);
        $this->em->flush();
        $dishId = $dish->getId();
        $this->em->clear();

        $recipe = $this->json($this->call(GetRecipe::class, 'GET', "/admin/api/recipes/$dishId", null, ['id' => (string) $dishId]))['recipe'];

        $this->assertEquals(0.0, $recipe['menuItems'][0]['price']);
        $this->assertNull($recipe['menuItems'][0]['foodCost']);
    }

    public function test_get_unknown_recipe_is_404(): void
    {
        $response = $this->call(GetRecipe::class, 'GET', '/admin/api/recipes/0', null, ['id' => '0']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not_found', $this->json($response)['error']['code']);
    }
}
