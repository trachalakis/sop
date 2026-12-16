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
        // Keyed by language id: two locales can share a two-letter code (pt_PT, pt_BR) and must not share a column.
        $translations = [];
        foreach ($languages as $language) {
            $t = $item->getTranslationFor($language);
            $translations[$language->getId()] = ['name' => $t ? $t->getName() : '', 'description' => $t ? ($t->getDescription() ?? '') : ''];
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
            'barcode' => $item->getBarcode(),
            'fiscalDepartment' => $item->getFiscalDepartment(),
            'vatRateId' => $item->getVatRate()?->getId(),
            'isDrink' => $item->getIsDrink(),
            'trackAvailableQuantity' => $item->getTrackAvailableQuantity(),
            'availableQuantity' => $item->getAvailableQuantity(),
            'translations' => $translations,
            'printerIds' => $printerIds,
            'optionGroups' => OptionGroupSerializer::collection($item->getOptionGroups()),
        ];
    }
}
