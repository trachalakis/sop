<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Recipes\ListRecipes;
use Application\Actions\Admin\Api\Recipes\RecipeApiSupport;
use Domain\Entities\Recipe;
use Domain\Repositories\MenuItemsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Recipes page: the list payload plus the open recipe's detail, embedded as Vue props.
 *
 * `?recipe=<id>` opens that recipe. `?item=<menuItemId>` opens the recipe that item is linked to — the legacy
 * statistics, print and Menus pages link in that way — and opens nothing when it has none, which is when the
 * page offers to create one: a GET must never write.
 */
final class Recipes
{
    public function __construct(
        private Twig $twig,
        private ListRecipes $list,
        private RecipeApiSupport $support,
        private MenuItemsRepository $menuItems
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $recipe = $this->selected($request->getQueryParams());

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'recipes',
            'pageTitle' => 'Συνταγές',
            'activeNavLink' => 'recipes',
            'props' => [
                'data' => $this->list->payload(),
                'selected' => $recipe === null ? null : $this->support->pair($recipe)['recipe'],
            ],
        ]);
    }

    /** `?recipe=` first, then the recipe of `?item=`; an id that resolves to nothing is dropped. */
    private function selected(array $query): ?Recipe
    {
        $recipeId = self::id($query['recipe'] ?? null);
        if ($recipeId !== null) {
            $recipe = $this->support->recipeOr404($recipeId);
            if ($recipe !== null) {
                return $recipe;
            }
        }

        $itemId = self::id($query['item'] ?? null);
        if ($itemId === null) {
            return null;
        }
        $item = $this->menuItems->find($itemId);

        return $item === null ? null : $item->getRecipe();
    }

    private static function id(mixed $value): ?int
    {
        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }
}
