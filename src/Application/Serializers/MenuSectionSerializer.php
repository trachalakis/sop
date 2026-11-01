<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;
use Domain\Entities\MenuSection;
use Domain\Services\SectionRouting;

final class MenuSectionSerializer
{
    /** @param Language[] $languages active languages, in display order */
    public static function toArray(MenuSection $section, array $languages): array
    {
        // Keyed by language id, as in MenuItemSerializer.
        $translations = [];
        foreach ($languages as $language) {
            $t = $section->getTranslationFor($language);
            $translations[$language->getId()] = ['name' => $t ? $t->getName() : ''];
        }
        // What the section's items route to **themselves**, from the item table, and not $section->getPrinters(),
        // which is the section's own default list and a different fact: on this install it holds 0 rows while
        // menu_items_printers holds 859, so a drawer that showed only the default would read as routing nothing
        // while every item prints. The drawer shows these read-only, so nothing a client sends back can rewrite them.
        $printerIds = [];
        $partial = [];
        foreach (SectionRouting::routesOf($section) as $printer) {
            $printerIds[] = $printer->getId();
            // `some`, not `all`: at least one non-archived item routes here and at least one does not. A reader that
            // could not tell the two apart would show a checked box for a partial route and, on the next save,
            // apply it to every item the owner never touched.
            if (SectionRouting::stateOf($section, $printer) === SectionRouting::STATE_SOME) {
                $partial[] = $printer->getId();
            }
        }
        return [
            'id' => $section->getId(),
            'menuId' => $section->getMenu()->getId(),
            'position' => $section->getPosition(),
            'isActive' => $section->getIsActive(),
            'translations' => $translations,
            'printerIds' => $printerIds,
            'partialPrinterIds' => $partial,
            'optionGroups' => OptionGroupSerializer::collection($section->getOptionGroups()),
            'itemCount' => $section->getMenuItems()->count(),
        ];
    }
}
