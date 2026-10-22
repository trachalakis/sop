<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;
use Domain\Entities\MenuItem;

final class MenuItemSerializer
{
    /** @param Language[] $languages active languages, in display order */
    public static function toArray(MenuItem $item, array $languages): array
    {
        $translations = [];
        foreach ($languages as $language) {
            $t = $item->getTranslation($language->getIsoCode());
            $translations[$language->getIsoCode()] = ['name' => $t ? $t->getName() : '', 'description' => $t ? ($t->getDescription() ?? '') : ''];
        }
        $printerIds = [];
        foreach ($item->getPrinters() as $printer) {
            $printerIds[] = $printer->getId();
        }
        return [
            'id' => $item->getId(),
            'sectionId' => $item->getMenuSection()->getId(),
            'position' => (int) $item->getPosition(),
            'price' => (float) $item->getPrice(),
            'priceUnit' => $item->getPriceUnit(),
            'isActive' => $item->getIsActive(),
            'inStock' => $item->getInStock(),
            'isArchived' => $item->getIsArchived(),
            'barcode' => $item->getBarcode(),
            'fiscalDepartment' => $item->getFiscalDepartment(),
            'isDrink' => $item->getIsDrink(),
            'trackAvailableQuantity' => $item->getTrackAvailableQuantity(),
            'availableQuantity' => $item->getAvailableQuantity(),
            'translations' => $translations,
            'printerIds' => $printerIds,
            'optionGroups' => OptionGroupSerializer::collection($item->getOptionGroups()),
        ];
    }
}
