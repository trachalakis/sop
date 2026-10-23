<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Ingredient;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteRecipe
{
    public function __construct(private RecipeApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $recipe = $this->support->recipeOr404(RouteId::of($args));
        if ($recipe === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η συνταγή δεν βρέθηκε');
        }
        // The foreign key from ingredients cascades, so a blind delete would silently erase the line in every
        // recipe that uses this one and change their cost.
        $users = array_values(array_unique(array_map(
            fn(Ingredient $i) => $i->getRecipe()->getName() ?? '#' . $i->getRecipe()->getId(),
            $this->support->recipes()->ingredientsUsing($recipe)
        )));
        if ($users !== []) {
            return JsonResponse::error($response, 409, 'conflict', 'Χρησιμοποιείται σε: ' . implode(', ', $users) . ' — αφαιρέστε το από εκεί πρώτα');
        }

        // Menu items keep selling: unlink every one (archived and inactive too; the column is SET NULL in the
        // database, but the loaded entities must agree).
        foreach ($recipe->getMenuItems() as $item) {
            $item->setRecipe(null);
        }
        $this->support->em()->remove($recipe);
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
