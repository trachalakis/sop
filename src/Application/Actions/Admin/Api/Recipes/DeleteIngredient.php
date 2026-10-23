<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Ingredient;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Answers 200 with the recalculated `{recipe, summary}` instead of the usual 204: the caller has to redraw
 * the cost card, and a 204 would force a second request just to read the new cost.
 */
final class DeleteIngredient
{
    public function __construct(private RecipeApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $ingredient = $this->support->em()->find(Ingredient::class, RouteId::of($args));
        if ($ingredient === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το υλικό δεν βρέθηκε');
        }
        $recipe = $ingredient->getRecipe();
        // Take the line out of the loaded collection too, so the recipe is costed without it.
        $recipe->getIngredients()->removeElement($ingredient);
        $this->support->em()->remove($ingredient);
        $this->support->flush();
        return JsonResponse::ok($response, $this->support->pair($recipe));
    }
}
