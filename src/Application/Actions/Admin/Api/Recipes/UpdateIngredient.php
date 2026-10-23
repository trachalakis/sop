<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Actions\Admin\Api\Recipes\Input\IngredientInput;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Ingredient;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateIngredient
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
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        // The quantity is the only thing a line lets you change: its unit follows what it points at.
        $quantity = IngredientInput::quantity($body['quantity'] ?? null);
        if ($quantity === null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['quantity' => IngredientInput::QUANTITY_MESSAGE]);
        }

        $ingredient->setQuantity($quantity);
        $this->support->flush();
        return JsonResponse::ok($response, $this->support->pair($ingredient->getRecipe()));
    }
}
