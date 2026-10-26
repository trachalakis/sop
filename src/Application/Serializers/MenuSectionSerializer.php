<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;
use Domain\Entities\MenuSection;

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
        $printerIds = [];
        foreach ($section->getPrinters() as $printer) {
            $printerIds[] = $printer->getId();
        }
        return [
            'id' => $section->getId(),
            'menuId' => $section->getMenu()->getId(),
            'position' => $section->getPosition(),
            'isActive' => $section->getIsActive(),
            'translations' => $translations,
            'printerIds' => $printerIds,
            'optionGroups' => OptionGroupSerializer::collection($section->getOptionGroups()),
            'itemCount' => $section->getMenuItems()->count(),
        ];
    }
}
