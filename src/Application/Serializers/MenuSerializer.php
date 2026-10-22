<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;

final class MenuSerializer
{
    public static function summary(Menu $menu): array
    {
        $items = 0;
        foreach ($menu->getMenuSections() as $section) {
            $items += $section->getMenuItems()->count();
        }
        return [
            'id' => $menu->getId(),
            'name' => $menu->getName(),
            'note' => $menu->getNote(),
            'menuType' => $menu->getMenuType(),
            'isActive' => $menu->getIsActive(),
            'sectionCount' => $menu->getMenuSections()->count(),
            'itemCount' => $items,
        ];
    }

    /** @param Language[] $languages */
    public static function detail(Menu $menu, array $languages): array
    {
        $sections = self::sortedSections($menu);
        $items = [];
        foreach ($sections as $section) {
            foreach (self::sortedItems($section) as $item) {
                $items[] = MenuItemSerializer::toArray($item, $languages);
            }
        }
        return [
            'id' => $menu->getId(),
            'name' => $menu->getName(),
            'note' => $menu->getNote(),
            'menuType' => $menu->getMenuType(),
            'isActive' => $menu->getIsActive(),
            'sections' => array_map(fn(MenuSection $s) => MenuSectionSerializer::toArray($s, $languages), $sections),
            'items' => $items,
        ];
    }

    /** @return MenuSection[] */
    public static function sortedSections(Menu $menu): array
    {
        $sections = $menu->getMenuSections()->toArray();
        usort($sections, fn(MenuSection $a, MenuSection $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);
        return array_values($sections);
    }

    /** @return MenuItem[] */
    public static function sortedItems(MenuSection $section): array
    {
        $items = $section->getMenuItems()->toArray();
        usort($items, fn(MenuItem $a, MenuItem $b) => [(int) $a->getPosition(), $a->getId()] <=> [(int) $b->getPosition(), $b->getId()]);
        return array_values($items);
    }
}
