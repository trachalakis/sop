<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Http\JsonResponse;
use Application\Serializers\RecipeSerializer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class GetRecipe
{
    public function __construct(private RecipeApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $recipe = $this->support->recipeOr404((int) ($args['id'] ?? 0));
        if ($recipe === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η συνταγή δεν βρέθηκε');
        }
        $cost = $this->support->cost()->costOf($recipe);
        $usedIn = $this->support->recipes()->ingredientsUsing($recipe);
        return JsonResponse::ok($response, ['recipe' => RecipeSerializer::detail($recipe, $cost, $usedIn)]);
    }
}
