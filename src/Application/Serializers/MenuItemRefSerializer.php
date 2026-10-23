<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\MenuItem;

/** A menu item as the recipes page refers to it: enough to pick it and to show where it is sold. */
final class MenuItemRefSerializer
{
    /** The Greek name, or the first translation when there is none, matching Recipe::getMenuItems() ordering. */
    public static function nameOf(MenuItem $item): string
    {
        $translation = $item->getTranslation('el') ?? ($item->getTranslations()->first() ?: null);
        return $translation?->getName() ?? '';
    }

    public static function toArray(MenuItem $item): array
    {
        return [
            'id' => $item->getId(),
            'name' => self::nameOf($item),
            'menuName' => $item->getMenuSection()->getMenu()->getName(),
            'price' => $item->getPrice(),
            'recipeId' => $item->getRecipe()?->getId(),
            'isDrink' => $item->getIsDrink(),
        ];
    }

    /**
     * @param MenuItem[] $items
     * @return array<int, array> ordered by menu name, then item name, then id
     */
    public static function collection(array $items): array
    {
        $refs = array_map(fn(MenuItem $item) => self::toArray($item), array_values($items));
        usort($refs, fn(array $a, array $b) => [$a['menuName'], $a['name'], $a['id']] <=> [$b['menuName'], $b['name'], $b['id']]);
        return $refs;
    }
}
