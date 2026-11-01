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
        // The section's OWN list, which is the other fact and has its own key: `ownPrinterIds` is what the category's
        // drawer edits, and the default an item with no printers of its own inherits. It is not `printerIds` under
        // a new spelling - the two are read from different tables and routinely disagree - and `printerIds` keeps
        // meaning "what the items route to" because a shipped consumer reads it under that key. No extra query:
        // MenuSectionsRepository::primeForMenu() already fetch-joins s.printers.
        //
        // Which items each figure counts: `itemCount` is EVERY item, archived included (it is what DeleteSection
        // refuses on), while `printerIds` and `partialPrinterIds` are derived from the non-archived items only
        // (SectionRouting::liveItems()). An archived item that names a printer is in the first number and not the others.
        $own = $section->getPrinters()->toArray();
        usort($own, fn ($a, $b) => [$a->getName(), $a->getId()] <=> [$b->getName(), $b->getId()]);
        return [
            'id' => $section->getId(),
            'menuId' => $section->getMenu()->getId(),
            'position' => $section->getPosition(),
            'isActive' => $section->getIsActive(),
            'translations' => $translations,
            'printerIds' => $printerIds,
            'partialPrinterIds' => $partial,
            'ownPrinterIds' => array_map(fn ($printer) => $printer->getId(), $own),
            'optionGroups' => OptionGroupSerializer::collection($section->getOptionGroups()),
            'itemCount' => $section->getMenuItems()->count(),
        ];
    }
}
