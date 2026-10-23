<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Recipes\CreateRecipe;
use Application\Actions\Admin\Api\Recipes\DeleteRecipe;
use Application\Actions\Admin\Api\Recipes\DuplicateRecipe;
use Application\Actions\Admin\Api\Recipes\GetRecipe;
use Application\Actions\Admin\Api\Recipes\ListRecipes;
use Application\Actions\Admin\Api\Recipes\UpdateRecipe;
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
        $body = $this->json($response);
        // The same pair every write answers with: the page swaps the summary into the list row it opened,
        // so a cost that moved since the page loaded is corrected by opening the recipe.
        $this->assertSame(['recipe', 'summary'], array_keys($body));
        $this->assertSame($dishId, $body['summary']['id']);
        $this->assertEqualsWithDelta(2.3, $body['summary']['perUnitCost'], 1e-9);
        $recipe = $body['recipe'];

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

    /**
     * `{id:[0-9]+}` matches a value past int4, which bound against an integer column makes PostgreSQL raise
     * 22003 and the action 500. Every Recipes action reads its route id through `RouteId::of()`, which caps
     * at the column's maximum, so such an id is simply a record that does not exist.
     */
    public function test_get_an_out_of_range_recipe_id_is_404_not_a_500(): void
    {
        $response = $this->call(GetRecipe::class, 'GET', '/admin/api/recipes/3000000000', null, ['id' => '3000000000']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not_found', $this->json($response)['error']['code']);
    }

    private function create(array $body): \Psr\Http\Message\ResponseInterface
    {
        return $this->call(CreateRecipe::class, 'POST', '/admin/api/recipes', $body);
    }

    private function update(int $id, array $body): \Psr\Http\Message\ResponseInterface
    {
        return $this->call(UpdateRecipe::class, 'PUT', "/admin/api/recipes/$id", $body, ['id' => (string) $id]);
    }

    public function test_create_defaults_by_kind(): void
    {
        $dish = $this->create(['name' => '  ' . $this->unique('Dish') . '  ', 'kind' => 'dish']);
        $this->assertSame(201, $dish->getStatusCode());
        $body = $this->json($dish);
        $this->assertSame(['recipe', 'summary'], array_keys($body));
        $this->assertSame('dish', $body['recipe']['kind']);
        $this->assertEquals(1.0, $body['recipe']['yield']);
        $this->assertSame('portion', $body['recipe']['yieldUnit']);
        $this->assertSame($body['recipe']['id'], $body['summary']['id']);
        $this->assertSame(trim($body['recipe']['name']), $body['recipe']['name']);

        $prep = $this->json($this->create(['name' => $this->unique('Prep'), 'kind' => 'prep']));
        $this->assertEquals(1000.0, $prep['recipe']['yield']);
        $this->assertSame('g', $prep['recipe']['yieldUnit']);

        $blank = $this->create(['name' => '   ', 'kind' => 'dish']);
        $this->assertSame(422, $blank->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($blank)['error']['fields']);

        $badKind = $this->create(['name' => 'X', 'kind' => 'soup']);
        $this->assertSame(422, $badKind->getStatusCode());
        $this->assertArrayHasKey('kind', $this->json($badKind)['error']['fields']);
    }

    public function test_update_rejects_a_mismatched_yield_unit(): void
    {
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Prep'), RecipeKind::prep, 1000.0, 'g');
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        $this->em->flush();

        $response = $this->update($prep->getId(), ['yieldUnit' => 'portion']);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('yieldUnit', $this->json($response)['error']['fields']);

        $response = $this->update($dish->getId(), ['yieldUnit' => 'g']);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('yieldUnit', $this->json($response)['error']['fields']);

        $response = $this->update($dish->getId(), ['kind' => 'prep', 'yieldUnit' => 'portion']);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('portion', $dish->getYieldUnit());
    }

    public function test_update_validates_present_keys_and_saves_the_rest(): void
    {
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Prep'), RecipeKind::prep, 1000.0, 'g');
        $this->em->flush();
        $id = $prep->getId();

        foreach ([['name' => null], ['name' => ''], ['yield' => 0], ['yield' => 'abc'], ['method' => 5], ['method' => str_repeat('x', 5001)]] as $bad) {
            $response = $this->update($id, $bad);
            $this->assertSame(422, $response->getStatusCode(), json_encode($bad));
            $this->assertArrayHasKey(array_key_first($bad), $this->json($response)['error']['fields']);
        }

        $response = $this->update($id, ['name' => ' Renamed ', 'yield' => 500, 'yieldUnit' => 'ml', 'method' => "Step 1\nStep 2"]);
        $this->assertSame(200, $response->getStatusCode());
        $recipe = $this->json($response)['recipe'];
        $this->assertSame('Renamed', $recipe['name']);
        $this->assertEquals(500.0, $recipe['yield']);
        $this->assertSame('ml', $recipe['yieldUnit']);
        $this->assertSame("Step 1\nStep 2", $recipe['method']);

        $cleared = $this->json($this->update($id, ['method' => null]))['recipe'];
        $this->assertSame('', $cleared['method']);
    }

    public function test_update_refuses_a_kind_change_while_used(): void
    {
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Prep'), RecipeKind::prep, 1000.0, 'g');
        $user = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Sauce user'), RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $user, null, $prep, 50.0, 'g');
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        $item = MenuEntitiesTest::makeItem($this->em, MenuEntitiesTest::makeSection($this->em, $this->menu(), 'Mains'), 'Archived Burger', 8.0);
        $item->setRecipe($dish);
        $item->setIsArchived(true);
        $this->em->flush();

        [$prepId, $dishId, $itemId, $userName] = [$prep->getId(), $dish->getId(), $item->getId(), $user->getName()];
        $this->em->clear();

        $response = $this->update($prepId, ['kind' => 'dish']);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('conflict', $this->json($response)['error']['code']);
        $this->assertSame('Χρησιμοποιείται σε: ' . $userName . ' — αφαιρέστε το από εκεί πρώτα', $this->json($response)['error']['message']);
        $this->assertSame(RecipeKind::prep, $this->em->find(Recipe::class, $prepId)->getKind());

        // The archived item still blocks: the guard reads every link, not the displayed ones.
        $response = $this->update($dishId, ['kind' => 'prep']);
        $this->assertSame(409, $response->getStatusCode());
        $itemName = $this->em->find(MenuItem::class, $itemId)->getTranslation('el')->getName();
        $this->assertStringContainsString('Archived Burger', $itemName);
        $this->assertSame('Συνδεδεμένο με: ' . $itemName . ' — αποσυνδέστε τα πρώτα', $this->json($response)['error']['message']);
        $this->assertSame(RecipeKind::dish, $this->em->find(Recipe::class, $dishId)->getKind());

        // Sending the unchanged kind is not a change.
        $this->assertSame(200, $this->update($dishId, ['kind' => 'dish', 'name' => 'Still fine'])->getStatusCode());
    }

    /**
     * `ingredients.unit` mirrors the preparation's yield unit, so re-batching a used preparation in
     * another unit would leave every line that consumes it labelled in the unit it no longer is.
     */
    /**
     * `recipes.yield` is double precision, so 1e-308 persists exactly and then makes batch / yield
     * overflow to INF, which JSON_THROW_ON_ERROR refuses — the detail GET, the list and every write to
     * that recipe would throw from then on, with no way back through the page. The floor matches the
     * NUMERIC(12,3) precision base quantities are stored at.
     */
    public function test_yield_has_a_floor_as_well_as_a_ceiling(): void
    {
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Prep'), RecipeKind::prep, 1000.0, 'g');
        $this->em->flush();
        $id = $prep->getId();

        foreach ([1.0E-308, 0.0009, '0.0005'] as $tiny) {
            $response = $this->update($id, ['yield' => $tiny]);
            $this->assertSame(422, $response->getStatusCode(), var_export($tiny, true));
            $this->assertArrayHasKey('yield', $this->json($response)['error']['fields']);
        }

        // The floor itself is a legal batch.
        $ok = $this->update($id, ['yield' => 0.001]);
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertEquals(0.001, $this->json($ok)['recipe']['yield']);
    }

    /** Data that predates the floor must still be readable, or the page is locked out of fixing it. */
    public function test_a_stored_yield_too_small_to_divide_by_still_renders(): void
    {
        $flour = $this->supply($this->unique('Group'), $this->unique('Flour'), 9.0, 'g', 1000.0);
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Legacy prep'), RecipeKind::prep, 1.0E-308, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $prep, $flour, null, 200.0, 'g');
        $this->em->flush();
        $id = $prep->getId();
        $this->em->clear();

        $detail = $this->call(GetRecipe::class, 'GET', "/admin/api/recipes/$id", null, ['id' => (string) $id]);
        $this->assertSame(200, $detail->getStatusCode());
        $this->assertEquals(0.0, $this->json($detail)['recipe']['perUnitCost']); // JSON carries 0.0 as 0
        $this->assertTrue($this->json($detail)['summary']['hasProblems']);

        $this->assertEquals(0.0, $this->byId($this->list()['recipes'], $id)['perUnitCost']);
    }

    public function test_update_refuses_a_yield_unit_change_while_used(): void
    {
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Prep'), RecipeKind::prep, 1000.0, 'g');
        $user = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Sauce user'), RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $user, null, $prep, 50.0, 'g');
        $this->em->flush();

        [$prepId, $prepName, $userName] = [$prep->getId(), $prep->getName(), $user->getName()];
        $this->em->clear();

        $response = $this->update($prepId, ['yieldUnit' => 'ml', 'name' => 'Renamed anyway']);
        $this->assertSame(409, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame('conflict', $body['error']['code']);
        $this->assertSame('Χρησιμοποιείται σε: ' . $userName . ' — αφαιρέστε το από εκεί πρώτα', $body['error']['message']);
        // The refusal is whole: neither the unit nor the name sent beside it is saved.
        $stored = $this->em->find(Recipe::class, $prepId);
        $this->assertSame('g', $stored->getYieldUnit());
        $this->assertSame($prepName, $stored->getName());
        $this->em->clear();

        // Sending the unit it already has is not a change, so the rest of the body still saves.
        $ok = $this->update($prepId, ['yieldUnit' => 'g', 'yield' => 500]);
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertEquals(500.0, $this->json($ok)['recipe']['yield']);
    }

    public function test_update_kind_change_resets_the_yield_to_the_new_kinds_default(): void
    {
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 4.0, 'portion');
        $this->em->flush();

        $recipe = $this->json($this->update($dish->getId(), ['kind' => 'prep']))['recipe'];

        $this->assertSame('prep', $recipe['kind']);
        $this->assertSame('g', $recipe['yieldUnit']);
        $this->assertEquals(1000.0, $recipe['yield']);
    }

    public function test_update_unknown_recipe_is_404(): void
    {
        $this->assertSame(404, $this->update(0, ['name' => 'X'])->getStatusCode());
    }

    public function test_delete_refuses_a_used_preparation_and_unlinks_a_dish(): void
    {
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Prep'), RecipeKind::prep, 1000.0, 'g');
        $user = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('User'), RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $user, null, $prep, 50.0, 'g');
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        $section = MenuEntitiesTest::makeSection($this->em, $this->menu(), 'Mains');
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'A', 5.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'B', 5.0, 2);
        $b->setIsArchived(true);
        $a->setRecipe($dish);
        $b->setRecipe($dish);
        $this->em->flush();
        [$prepId, $dishId, $aId, $bId] = [$prep->getId(), $dish->getId(), $a->getId(), $b->getId()];

        $refused = $this->call(DeleteRecipe::class, 'DELETE', "/admin/api/recipes/$prepId", null, ['id' => (string) $prepId]);
        $this->assertSame(409, $refused->getStatusCode());
        $this->assertSame('Χρησιμοποιείται σε: ' . $user->getName() . ' — αφαιρέστε το από εκεί πρώτα', $this->json($refused)['error']['message']);

        $deleted = $this->call(DeleteRecipe::class, 'DELETE', "/admin/api/recipes/$dishId", null, ['id' => (string) $dishId]);
        $this->assertSame(204, $deleted->getStatusCode());
        $this->em->clear();
        $this->assertNull($this->em->find(Recipe::class, $dishId));
        $this->assertNotNull($this->em->find(Recipe::class, $prepId));
        foreach ([$aId, $bId] as $itemId) {
            $item = $this->em->find(MenuItem::class, $itemId);
            $this->assertNotNull($item);
            $this->assertNull($item->getRecipe());
        }

        $missing = $this->call(DeleteRecipe::class, 'DELETE', "/admin/api/recipes/$dishId", null, ['id' => (string) $dishId]);
        $this->assertSame(404, $missing->getStatusCode());
    }

    public function test_duplicate_copies_rows_but_no_links(): void
    {
        $supply = $this->supply($this->unique('Group'), $this->unique('Flour'), 9.0, 'g', 1000.0);
        $prep = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Prep'), RecipeKind::prep, 1000.0, 'g');
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 2.0, 'portion');
        $dish->setComments('Bake it');
        RecipeEntitiesTest::makeIngredient($this->em, $dish, $supply, null, 200.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $dish, null, $prep, 50.0, 'g');
        $item = MenuEntitiesTest::makeItem($this->em, MenuEntitiesTest::makeSection($this->em, $this->menu(), 'Mains'), 'Burger', 8.0);
        $item->setRecipe($dish);
        $this->em->flush();
        $dishId = $dish->getId();
        $name = $dish->getName();

        $response = $this->call(DuplicateRecipe::class, 'POST', "/admin/api/recipes/$dishId/duplicate", null, ['id' => (string) $dishId]);

        $this->assertSame(201, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertNotSame($dishId, $body['recipe']['id']);
        $this->assertSame($name . ' (αντίγραφο)', $body['recipe']['name']);
        $this->assertSame('dish', $body['recipe']['kind']);
        $this->assertEquals(2.0, $body['recipe']['yield']);
        $this->assertSame('Bake it', $body['recipe']['method']);
        $this->assertCount(2, $body['recipe']['ingredients']);
        $this->assertSame(2, $body['summary']['ingredientCount']);
        $this->assertSame([], $body['recipe']['menuItems']);
        $this->assertSame(0, $body['summary']['menuItemCount']);

        $this->em->clear();
        $copy = $this->em->find(Recipe::class, $body['recipe']['id']);
        $this->assertCount(0, $copy->getMenuItems());
        $this->assertCount(2, $copy->getIngredients());
        $this->assertCount(2, $this->em->find(Recipe::class, $dishId)->getIngredients());
        $this->assertSame($dishId, $this->em->find(MenuItem::class, $item->getId())->getRecipe()->getId());
    }

    public function test_duplicate_unknown_recipe_is_404(): void
    {
        $this->assertSame(404, $this->call(DuplicateRecipe::class, 'POST', '/admin/api/recipes/0/duplicate', null, ['id' => '0'])->getStatusCode());
    }
}
