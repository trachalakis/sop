<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Http\JsonResponse;
use Application\Serializers\MenuItemRefSerializer;
use Application\Serializers\RecipeSerializer;
use Domain\Entities\Recipe;
use Domain\Entities\Supply;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ListRecipes
{
    public function __construct(private RecipeApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    /**
     * Everything the recipes page needs; also the page action's `data` prop.
     *
     * The queries are fixed in number: recipes arrive with their ingredients and supplies fetch-joined
     * (nested preparations are recipes in the same result) and are costed in memory.
     */
    public function payload(): array
    {
        $recipes = $this->support->recipes();
        $menuItemCounts = $recipes->menuItemCounts();
        $usedInCounts = $recipes->usedInCounts();

        $summaries = array_map(
            fn(Recipe $r) => RecipeSerializer::summary(
                $r,
                $this->support->cost()->costOf($r),
                $menuItemCounts[$r->getId()] ?? 0,
                $usedInCounts[$r->getId()] ?? 0
            ),
            $recipes->findAllForList()
        );

        return [
            'recipes' => $summaries,
            'supplies' => array_map(fn(Supply $s) => self::supplyRef($s), $this->support->supplies()->findActiveWithGroup()),
            'menuItems' => MenuItemRefSerializer::collection($this->support->menuItems()->findActiveWithMenu()),
            'units' => $this->support->units(),
        ];
    }

    private static function supplyRef(Supply $supply): array
    {
        return [
            'id' => $supply->getId(),
            'name' => $supply->getName(),
            'groupName' => $supply->getSupplyGroup()->getName(),
            'price' => $supply->getPrice(),
            'priceUnit' => $supply->getPriceUnit(),
            'baseUnit' => $supply->getBaseUnit(),
            'baseQuantity' => $supply->getBaseQuantity(),
            'costPerBase' => $supply->costPerBase(),
        ];
    }
}
