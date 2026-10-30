<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;
use Domain\Entities\MenuSection;
use Domain\Services\CategoryRouting;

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
        // The REAL routes, from the item table, never $section->getPrinters(): the mirror holds 0 rows on this
        // install while menu_items_printers holds 859, so a client that prefilled an editable control from the
        // mirror and resent it would have wiped every route in the section. The drawer shows these read-only and
        // sends nothing back; routing is edited on the Printers page (spec 1.5).
        $printerIds = [];
        $partial = [];
        foreach (CategoryRouting::routesOf($section) as $printer) {
            $printerIds[] = $printer->getId();
            // `some`, not `all`: at least one non-archived item routes here and at least one does not. A reader that
            // could not tell the two apart would show a checked box for a partial route and, on the next save,
            // apply it to every item the owner never touched.
            if (CategoryRouting::stateOf($section, $printer) === CategoryRouting::STATE_SOME) {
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
