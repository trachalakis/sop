<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class GetRecipe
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
        // The same `{recipe, summary}` pair the writes answer with: the page swaps the summary into the list
        // row it just opened, so a cost that moved since the page loaded is corrected by opening the recipe.
        return JsonResponse::ok($response, $this->support->pair($recipe));
    }
}
