<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Ingredient;
use Domain\Entities\Recipe;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DuplicateRecipe
{
    public function __construct(private RecipeApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $source = $this->support->recipeOr404(RouteId::of($args));
        if ($source === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η συνταγή δεν βρέθηκε');
        }

        $copy = new Recipe();
        $copy->setName(($source->getName() ?? '') . ' (αντίγραφο)');
        $copy->setKind($source->getKind());
        $copy->setYield($source->getYield());
        $copy->setYieldUnit($source->getYieldUnit());
        $copy->setDuration($source->getDuration());
        $copy->setComments($source->getComments());
        foreach ($source->getIngredients() as $row) {
            $line = new Ingredient();
            $line->setRecipe($copy);
            $line->setSupply($row->getSupply());
            $line->setPreparation($row->getPreparation());
            $line->setQuantity($row->getQuantity());
            $line->setUnit($row->getUnit());
            $copy->getIngredients()->add($line);
        }
        // No menu items are linked: a menu item has one recipe, and it stays on the original.
        $this->support->em()->persist($copy);
        $this->support->flush();
        return JsonResponse::ok($response, $this->support->pair($copy), 201);
    }
}
