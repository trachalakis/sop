<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Recipes\AddIngredient;
use Application\Actions\Admin\Api\Recipes\DeleteIngredient;
use Application\Actions\Admin\Api\Recipes\SetMenuItemRecipe;
use Application\Actions\Admin\Api\Recipes\UpdateIngredient;
use Domain\Entities\MenuItem;
use Domain\Entities\Recipe;
use Domain\Entities\Supply;
use Domain\Enums\RecipeKind;
use Tests\Support\ApiTestCase;

final class IngredientsApiTest extends ApiTestCase
{
    private function supply(string $name, float $price, ?string $baseUnit, ?float $baseQuantity): Supply
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $name, $price);
        $supply->setBaseUnit($baseUnit);
        $supply->setBaseQuantity($baseQuantity);
        return $supply;
    }

    private function prep(string $name, float $yield = 1000.0, string $unit = 'g'): Recipe
    {
        return RecipeEntitiesTest::makeRecipe($this->em, $this->unique($name), RecipeKind::prep, $yield, $unit);
    }

    private function dish(string $name): Recipe
    {
        return RecipeEntitiesTest::makeRecipe($this->em, $this->unique($name), RecipeKind::dish, 1.0, 'portion');
    }

    private function menuItem(string $name = 'Burger'): MenuItem
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        return MenuEntitiesTest::makeItem($this->em, MenuEntitiesTest::makeSection($this->em, $menu, 'Grill'), $name, 8.0);
    }

    /** @return array<string, mixed> */
    private function add(Recipe $recipe, array $body, int $expectedStatus = 201): array
    {
        $response = $this->call(AddIngredient::class, 'POST', '/admin/api/recipes/' . $recipe->getId() . '/ingredients', $body, ['id' => (string) $recipe->getId()]);
        $this->assertSame($expectedStatus, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response);
    }

    /** @return array<string, mixed> */
    private function link(MenuItem $item, array $body, int $expectedStatus = 200): array
    {
        $response = $this->call(SetMenuItemRecipe::class, 'PUT', '/admin/api/menu-items/' . $item->getId() . '/recipe', $body, ['id' => (string) $item->getId()]);
        $this->assertSame($expectedStatus, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response);
    }

    /** @return int[] */
    private function menuItemIds(array $payload): array
    {
        return array_column($payload['recipe']['menuItems'], 'id');
    }

    public function test_add_sets_the_unit_from_the_reference_and_defaults_the_quantity(): void
    {
        $flour = $this->supply($this->unique('Flour'), 9.0, 'g', 1000.0);
        $eggs = $this->supply($this->unique('Eggs'), 12.0, 'pc', 30.0);
        $stock = $this->prep('Stock', 2000.0, 'g');
        $dish = $this->dish('Soup');
        $this->em->flush();

        $first = $this->add($dish, ['kind' => 'supply', 'refId' => $flour->getId()]);
        $second = $this->add($dish, ['kind' => 'supply', 'refId' => $eggs->getId()]);
        $third = $this->add($dish, ['kind' => 'preparation', 'refId' => $stock->getId()]);

        $this->assertSame(1, count($first['recipe']['ingredients']));
        $this->assertSame(1, $first['summary']['ingredientCount']);
        $lines = $third['recipe']['ingredients'];
        $this->assertCount(3, $lines);
        $this->assertEquals(['supply', $flour->getId(), 100.0, 'g'], [$lines[0]['kind'], $lines[0]['refId'], $lines[0]['quantity'], $lines[0]['unit']]);
        $this->assertEquals(['supply', $eggs->getId(), 1.0, 'pc'], [$lines[1]['kind'], $lines[1]['refId'], $lines[1]['quantity'], $lines[1]['unit']]);
        $this->assertEquals(['preparation', $stock->getId(), 100.0, 'g'], [$lines[2]['kind'], $lines[2]['refId'], $lines[2]['quantity'], $lines[2]['unit']]);
        $this->assertEqualsWithDelta(100 * 9 / 1000 + 12 / 30, $third['summary']['batchCost'], 0.0001);
        $this->assertSame($second['recipe']['id'], $dish->getId());
    }

    public function test_add_takes_an_explicit_quantity_and_ignores_a_unit_in_the_body(): void
    {
        $flour = $this->supply($this->unique('Flour'), 9.0, 'g', 1000.0);
        $dish = $this->dish('Bread');
        $this->em->flush();

        $data = $this->add($dish, ['kind' => 'supply', 'refId' => $flour->getId(), 'quantity' => 250, 'unit' => 'ml']);

        $this->assertEquals([250.0, 'g'], [$data['recipe']['ingredients'][0]['quantity'], $data['recipe']['ingredients'][0]['unit']]);
    }

    public function test_add_rejects_a_present_but_invalid_body_key(): void
    {
        $flour = $this->supply($this->unique('Flour'), 9.0, 'g', 1000.0);
        $dish = $this->dish('Bread');
        $this->em->flush();

        $this->assertArrayHasKey('kind', $this->add($dish, ['kind' => 'dish', 'refId' => $flour->getId()], 422)['error']['fields']);
        $this->assertArrayHasKey('kind', $this->add($dish, ['refId' => $flour->getId()], 422)['error']['fields']);
        $this->assertArrayHasKey('refId', $this->add($dish, ['kind' => 'supply'], 422)['error']['fields']);
        $this->assertArrayHasKey('refId', $this->add($dish, ['kind' => 'supply', 'refId' => 'abc'], 422)['error']['fields']);
        foreach ([-1, 'abc', null, '', true, 2000000] as $quantity) {
            $fields = $this->add($dish, ['kind' => 'supply', 'refId' => $flour->getId(), 'quantity' => $quantity], 422)['error']['fields'];
            $this->assertArrayHasKey('quantity', $fields, var_export($quantity, true));
        }
        $this->assertCount(0, $dish->getIngredients());
    }

    public function test_add_rejects_a_supply_that_cannot_be_costed_in_a_unit(): void
    {
        $crate = $this->supply($this->unique('Crate'), 20.0, null, null);
        $retired = $this->supply($this->unique('Retired'), 5.0, 'g', 1000.0);
        $retired->setIsActive(false);
        $dish = $this->dish('Bread');
        $this->em->flush();

        $this->assertArrayHasKey('refId', $this->add($dish, ['kind' => 'supply', 'refId' => $crate->getId()], 422)['error']['fields']);
        $this->assertArrayHasKey('refId', $this->add($dish, ['kind' => 'supply', 'refId' => $retired->getId()], 422)['error']['fields']);
    }

    public function test_add_to_an_unknown_recipe_is_a_404(): void
    {
        $response = $this->call(AddIngredient::class, 'POST', '/admin/api/recipes/0/ingredients', ['kind' => 'supply', 'refId' => 1], ['id' => '0']);
        $this->assertSame(404, $response->getStatusCode());
    }

    public function test_add_rejects_itself_an_unknown_ref_and_a_cycle(): void
    {
        $top = $this->prep('Top');
        $middle = $this->prep('Middle');
        $bottom = $this->prep('Bottom');
        $unrelated = $this->prep('Unrelated');
        $shared = $this->prep('Shared');
        $dish = $this->dish('Plate');
        RecipeEntitiesTest::makeIngredient($this->em, $top, null, $middle, 10.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $middle, null, $bottom, 10.0, 'g');
        // A diamond: Top and Middle both use Shared, which must not be mistaken for a loop.
        RecipeEntitiesTest::makeIngredient($this->em, $top, null, $shared, 10.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $middle, null, $shared, 10.0, 'g');
        $this->em->flush();

        $self = $this->add($top, ['kind' => 'preparation', 'refId' => $top->getId()], 422);
        $this->assertArrayHasKey('refId', $self['error']['fields']);

        $missing = $this->add($top, ['kind' => 'preparation', 'refId' => 2147483000], 422);
        $this->assertArrayHasKey('refId', $missing['error']['fields']);
        $missingSupply = $this->add($top, ['kind' => 'supply', 'refId' => 2147483000], 422);
        $this->assertArrayHasKey('refId', $missingSupply['error']['fields']);

        // Directly: Middle already uses Bottom.
        $direct = $this->add($bottom, ['kind' => 'preparation', 'refId' => $middle->getId()], 422);
        $this->assertStringContainsString('Κυκλική', $direct['error']['fields']['refId']);

        // Through a chain two levels down: Top -> Middle -> Bottom, so Top cannot go into Bottom.
        $chain = $this->add($bottom, ['kind' => 'preparation', 'refId' => $top->getId()], 422)['error']['fields']['refId'];
        $this->assertStringContainsString('Κυκλική', $chain);
        foreach ([$bottom, $top, $middle] as $recipe) {
            $this->assertStringContainsString('«' . $recipe->getName() . '»', $chain);
        }
        $this->assertCount(0, $bottom->getIngredients());

        // Nothing loops here: an unrelated prep, and a dish used above the chain.
        $this->add($bottom, ['kind' => 'preparation', 'refId' => $unrelated->getId()]);
        $this->add($dish, ['kind' => 'preparation', 'refId' => $top->getId()]);
        $this->assertCount(1, $bottom->getIngredients());
    }

    public function test_add_rejects_a_dish_as_an_ingredient(): void
    {
        $dish = $this->dish('Plate');
        $other = $this->dish('Side');
        $this->em->flush();

        $this->assertArrayHasKey('refId', $this->add($dish, ['kind' => 'preparation', 'refId' => $other->getId()], 422)['error']['fields']);
    }

    public function test_update_quantity_rejects_a_negative_and_a_non_numeric(): void
    {
        $flour = $this->supply($this->unique('Flour'), 10.0, 'g', 1000.0);
        $dish = $this->dish('Bread');
        $line = RecipeEntitiesTest::makeIngredient($this->em, $dish, $flour, null, 100.0, 'g');
        $this->em->flush();
        $id = (string) $line->getId();

        $update = fn(array $body) => $this->call(UpdateIngredient::class, 'PUT', '/admin/api/ingredients/' . $id, $body, ['id' => $id]);

        foreach ([['quantity' => -1], ['quantity' => 'abc'], ['quantity' => null], []] as $body) {
            $response = $update($body);
            $this->assertSame(422, $response->getStatusCode(), json_encode($body));
            $this->assertArrayHasKey('quantity', $this->json($response)['error']['fields']);
        }
        $this->assertSame(100.0, $line->getQuantity());

        $ok = $update(['quantity' => 250.5]);
        $this->assertSame(200, $ok->getStatusCode());
        $data = $this->json($ok);
        $this->assertEquals(250.5, $data['recipe']['ingredients'][0]['quantity']);
        $this->assertEqualsWithDelta(2.505, $data['summary']['batchCost'], 0.0001);

        $zero = $update(['quantity' => 0]);
        $this->assertSame(200, $zero->getStatusCode());
        $this->assertEquals(0, $this->json($zero)['recipe']['ingredients'][0]['quantity']);

        $this->assertSame(404, $this->call(UpdateIngredient::class, 'PUT', '/admin/api/ingredients/0', ['quantity' => 1], ['id' => '0'])->getStatusCode());
    }

    public function test_delete_returns_the_recalculated_recipe(): void
    {
        $flour = $this->supply($this->unique('Flour'), 10.0, 'g', 1000.0);
        $oil = $this->supply($this->unique('Oil'), 8.0, 'ml', 1000.0);
        $dish = $this->dish('Bread');
        $a = RecipeEntitiesTest::makeIngredient($this->em, $dish, $flour, null, 200.0, 'g');
        $b = RecipeEntitiesTest::makeIngredient($this->em, $dish, $oil, null, 50.0, 'ml');
        $this->em->flush();
        [$aId, $bId] = [(string) $a->getId(), $b->getId()];

        $response = $this->call(DeleteIngredient::class, 'DELETE', '/admin/api/ingredients/' . $aId, null, ['id' => $aId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = $this->json($response);
        $this->assertCount(1, $data['recipe']['ingredients']);
        $this->assertSame($bId, $data['recipe']['ingredients'][0]['id']);
        $this->assertEqualsWithDelta(0.4, $data['summary']['perUnitCost'], 0.0001);
        $this->assertSame(1, $data['summary']['ingredientCount']);

        $this->em->clear();
        $this->assertNull($this->em->find(\Domain\Entities\Ingredient::class, (int) $aId));
        $this->assertSame(404, $this->call(DeleteIngredient::class, 'DELETE', '/admin/api/ingredients/' . $aId, null, ['id' => $aId])->getStatusCode());
    }

    public function test_link_rejects_a_preparation_and_accepts_null(): void
    {
        $item = $this->menuItem();
        $prep = $this->prep('Sauce');
        $dish = $this->dish('Burger');
        $this->em->flush();

        $rejected = $this->link($item, ['recipeId' => $prep->getId()], 422);
        $this->assertArrayHasKey('recipeId', $rejected['error']['fields']);
        $this->assertNull($item->getRecipe());

        $this->link($item, ['recipeId' => $dish->getId()]);
        $this->assertSame($dish, $item->getRecipe());

        $data = $this->link($item, ['recipeId' => null]);
        $this->assertNull($item->getRecipe());
        $this->assertSame($dish->getId(), $data['recipe']['id']);
        $this->assertSame([], $data['recipe']['menuItems']);
        $this->assertSame(0, $data['summary']['menuItemCount']);
    }

    public function test_an_out_of_range_body_id_is_422_not_a_500(): void
    {
        $item = $this->menuItem();
        $top = $this->prep('Top');
        $this->em->flush();

        // A hand-crafted body can carry an id past PostgreSQL's integer range. It must read as "no such record",
        // never reach the column and raise SQLSTATE 22003.
        $this->assertArrayHasKey('recipeId', $this->link($item, ['recipeId' => 3000000000], 422)['error']['fields']);
        $this->assertNull($item->getRecipe());
        $this->assertArrayHasKey('refId', $this->add($top, ['kind' => 'supply', 'refId' => 3000000000], 422)['error']['fields']);
        $this->assertArrayHasKey('refId', $this->add($top, ['kind' => 'preparation', 'refId' => '99999999999999999999999'], 422)['error']['fields']);
        $this->assertArrayHasKey('refId', $this->add($top, ['kind' => 'preparation', 'refId' => 2147483648], 422)['error']['fields']);
    }

    public function test_link_response_carries_the_item_it_just_linked(): void
    {
        $item = $this->menuItem('Burger');
        $dish = $this->dish('Burger recipe');
        $this->em->flush();
        // No clear: the recipe is still the instance that was loaded with an empty menuItems collection.

        $data = $this->link($item, ['recipeId' => $dish->getId()]);

        $this->assertSame([$item->getId()], $this->menuItemIds($data));
        $this->assertSame(1, $data['summary']['menuItemCount']);
        $this->assertSame(1, $data['recipe']['menuItemCount']);
    }

    public function test_relinking_moves_the_item_between_recipes(): void
    {
        $item = $this->menuItem('Burger');
        $other = $this->menuItem('Cheeseburger');
        $first = $this->dish('First');
        $second = $this->dish('Second');
        $this->em->flush();

        $this->link($item, ['recipeId' => $first->getId()]);
        $this->link($other, ['recipeId' => $first->getId()]);
        $data = $this->link($item, ['recipeId' => $second->getId()]);

        $this->assertSame([$item->getId()], $this->menuItemIds($data));
        $this->assertSame([$other->getId()], $first->getMenuItems()->map(fn(MenuItem $i) => $i->getId())->getValues());
    }

    public function test_link_validates_the_body_and_the_ids(): void
    {
        $item = $this->menuItem();
        $dish = $this->dish('Burger');
        $this->em->flush();

        foreach ([[], ['recipeId' => 'abc'], ['recipeId' => 0], ['recipeId' => 2147483000], ['recipeId' => [1]]] as $body) {
            $fields = $this->link($item, $body, 422)['error']['fields'];
            $this->assertArrayHasKey('recipeId', $fields, json_encode($body));
        }
        $this->assertSame(404, $this->call(SetMenuItemRecipe::class, 'PUT', '/admin/api/menu-items/0/recipe', ['recipeId' => $dish->getId()], ['id' => '0'])->getStatusCode());
    }

    public function test_unlinking_an_item_without_a_recipe_has_nothing_to_describe(): void
    {
        $item = $this->menuItem();
        $this->em->flush();

        $this->assertSame(['recipe' => null, 'summary' => null], $this->link($item, ['recipeId' => null]));
    }
}
