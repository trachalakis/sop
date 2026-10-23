<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Actions\Admin\Api\Recipes\Input\RecipeInput;
use Application\Http\JsonResponse;
use Domain\Entities\Recipe;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateRecipe
{
    public function __construct(private RecipeApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = RecipeInput::parse($body, true);
        if ($parsed['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $parsed['errors']);
        }
        $data = $parsed['data'];

        $recipe = new Recipe();
        $recipe->setName($data['name']);
        $recipe->setKind($data['kind']);
        $recipe->setYield($data['yield']);
        $recipe->setYieldUnit($data['yieldUnit']);
        $recipe->setComments($data['method'] ?? null);
        $this->support->em()->persist($recipe);
        // Flush before costing: the cost service keys on the id.
        $this->support->flush();
        return JsonResponse::ok($response, $this->support->pair($recipe), 201);
    }
}
