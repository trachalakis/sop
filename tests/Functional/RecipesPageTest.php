<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\PrintRecipe;
use Application\Actions\Admin\Recipes;
use Domain\Entities\Menu;
use Domain\Enums\RecipeKind;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/** Requires a Vite build: cd frontend && npm run build */
final class RecipesPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    /** @return array{0: string, 1: array} the rendered HTML and the decoded props */
    private function render(array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/recipes')->withQueryParams($query);
        $response = $this->container->get(Recipes::class)($request, new Response());
        $html = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        preg_match('/data-props="([^"]*)"/', $html, $m);
        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    private function menu(): Menu
    {
        return MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
    }

    public function test_renders_the_vue_shell_with_the_api_payload(): void
    {
        [$html, $props] = $this->render();

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('<title>Συνταγές | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#assets/sections/recipes-[^"]+\.js#', $html);
        $this->assertSame(['data', 'selected'], array_keys($props));
        $this->assertSame(['recipes', 'supplies', 'menuItems', 'units'], array_keys($props['data']));
        $this->assertNull($props['selected']);
    }

    public function test_recipe_query_selects_that_recipe(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $flour = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Flour'), 9.0);
        $flour->setBaseUnit('g');
        $flour->setBaseQuantity(1000.0);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $flour, null, 200.0, 'g');
        $this->em->flush();

        [, $props] = $this->render(['recipe' => (string) $recipe->getId()]);

        $this->assertNotNull($props['selected']);
        $this->assertSame($recipe->getId(), $props['selected']['id']);
        $this->assertCount(1, $props['selected']['ingredients']);
        // The detail, not the summary: the editor needs the lines, the panels and the method.
        foreach (['method', 'ingredients', 'menuItems', 'usedIn', 'problems', 'perUnitCost'] as $key) {
            $this->assertArrayHasKey($key, $props['selected']);
        }
        // 200 g of a €9,00/kg supply, costed by the server.
        $this->assertSame(1.8, round((float) $props['selected']['perUnitCost'], 2));
    }

    public function test_an_unknown_recipe_or_item_id_is_dropped(): void
    {
        [, $byRecipe] = $this->render(['recipe' => '999999']);
        $this->assertNull($byRecipe['selected']);

        [, $byItem] = $this->render(['item' => '999999']);
        $this->assertNull($byItem['selected']);

        [, $byGarbage] = $this->render(['recipe' => 'abc', 'item' => '']);
        $this->assertNull($byGarbage['selected']);
    }

    /**
     * A digit string past int4 would be bound against an integer column and make PostgreSQL raise 22003,
     * which Doctrine turns into a DriverException: a 500 on a stale bookmark. It is dropped like any other
     * id that cannot resolve.
     */
    public function test_an_out_of_range_id_is_dropped_rather_than_erroring(): void
    {
        foreach (['2147483648', '3000000000', '99999999999999999999999'] as $tooBig) {
            [, $byRecipe] = $this->render(['recipe' => $tooBig]);
            $this->assertNull($byRecipe['selected'], "?recipe=$tooBig");

            [, $byItem] = $this->render(['item' => $tooBig]);
            $this->assertNull($byItem['selected'], "?item=$tooBig");
        }

        // The largest id the column can hold is still looked up, and simply finds nothing.
        [, $atTheEdge] = $this->render(['recipe' => '2147483647']);
        $this->assertNull($atTheEdge['selected']);
    }

    public function test_item_query_selects_the_recipe_that_item_is_linked_to(): void
    {
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Burger'), RecipeKind::dish, 1.0, 'portion');
        $section = MenuEntitiesTest::makeSection($this->em, $this->menu(), 'Grill');
        $linked = MenuEntitiesTest::makeItem($this->em, $section, 'Burger', 8.0);
        $linked->setRecipe($recipe);
        $this->em->flush();

        [, $props] = $this->render(['item' => (string) $linked->getId()]);

        $this->assertNotNull($props['selected']);
        $this->assertSame($recipe->getId(), $props['selected']['id']);
    }

    public function test_item_query_leaves_nothing_selected_when_the_item_has_no_recipe(): void
    {
        $section = MenuEntitiesTest::makeSection($this->em, $this->menu(), 'Grill');
        $lonely = MenuEntitiesTest::makeItem($this->em, $section, 'Σαλάτα', 6.0);
        $this->em->flush();

        [, $props] = $this->render(['item' => (string) $lonely->getId()]);

        $this->assertNull($props['selected']);
        $ids = array_column($props['data']['menuItems'], 'id');
        $this->assertContains($lonely->getId(), $ids, 'the item the page offers to create a recipe for is in the payload');
    }

    public function test_recipe_wins_over_item(): void
    {
        $dish = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        $other = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Other'), RecipeKind::dish, 1.0, 'portion');
        $section = MenuEntitiesTest::makeSection($this->em, $this->menu(), 'Grill');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Burger', 8.0);
        $item->setRecipe($other);
        $this->em->flush();

        [, $props] = $this->render(['recipe' => (string) $dish->getId(), 'item' => (string) $item->getId()]);

        $this->assertSame($dish->getId(), $props['selected']['id']);
    }

    /** @return \Psr\Http\Message\ResponseInterface the print page for `?id=` */
    private function print(string $id): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/recipes/print')->withQueryParams(['id' => $id]);
        return $this->container->get(PrintRecipe::class)($request, new Response());
    }

    /**
     * The kept legacy print page is linked from the editor and links back to it, so a stale bookmark
     * reaches it. An id past int4 would be bound against an integer column and raise 22003 — a 500 two
     * lines above the 404 the action already owes.
     */
    public function test_print_answers_404_for_an_unusable_id_rather_than_erroring(): void
    {
        foreach (['3000000000', '2147483648', '99999999999999999999999', 'abc', '', '-5', '999999'] as $bad) {
            $this->assertSame(404, $this->print($bad)->getStatusCode(), "?id=$bad");
        }
    }

    public function test_print_renders_a_recipe_it_finds(): void
    {
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dish'), RecipeKind::dish, 1.0, 'portion');
        $this->em->flush();

        $response = $this->print((string) $recipe->getId());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('/admin/recipes?recipe=' . $recipe->getId(), (string) $response->getBody());
    }

    private function unique(string $prefix): string
    {
        return $prefix . ' ' . bin2hex(random_bytes(3));
    }
}
