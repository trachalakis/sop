<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Domain\Entities\Extra;
use Domain\Entities\Language;
use Domain\Entities\MenuItem;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Repositories\MenusRepository;
use Domain\Services\DefaultLanguage;

/**
 * `GET /orders-app/api/menu`: the menu named "Default" as the waiter orders from it - active sections and items,
 * default-language names, effective printers, and for each item the groups its options are chosen from.
 *
 * {@see self::groupsFor()} is the one grouping rule, mirroring take-out's `optionGroupsOf`: the item's real option
 * groups (those with a choice), plus ONE optional group of every extra that sits in none of them. An item with no
 * groups therefore gets one optional group of all its extras. Choice ids are the extra's id (an int) in a real
 * group and `"x<extraId>"` in the loose group, whose own id is `"extras"`. Money is integer cents.
 */
final class MenuData
{
    public const MENU_NAME = 'Default';
    public const EXTRAS_GROUP_ID = 'extras';

    public function __construct(
        private MenusRepository $menus,
        private MenuSectionsRepository $sections,
        private DefaultLanguage $defaultLanguage,
    ) {
    }

    public function language(): ?Language
    {
        return $this->defaultLanguage->language();
    }

    /** @return array{sections: list<array<string, mixed>>} */
    public function payload(string $menuName = self::MENU_NAME): array
    {
        $menu = $this->menus->findOneBy(['name' => $menuName]);
        if ($menu === null) {
            return ['sections' => []];
        }

        $language = $this->language();
        $this->sections->primeForMenu($menu);

        $sections = [];
        foreach ($this->sections->findActiveWithPrinters($menu) as $section) {
            $items = [];
            foreach ($section->getActiveMenuItems()->toArray() as $item) {
                $items[] = $item;
            }
            usort($items, static fn(MenuItem $a, MenuItem $b): int => [$a->getPosition() ?? 0, $a->getId()] <=> [$b->getPosition() ?? 0, $b->getId()]);

            $name = $language !== null ? $section->getTranslationFor($language)?->getName() : null;
            $name ??= $section->getTranslation('el')?->getName() ?? ($section->getTranslations()->first()?->getName() ?? '');

            $sections[] = [
                'id' => $section->getId(),
                'name' => $name,
                'items' => array_map(fn(MenuItem $item): array => $this->item($item, $language), $items),
            ];
        }

        return ['sections' => $sections];
    }

    /** The item's name in the default language, falling back to Greek and then to any translation. */
    public static function itemName(MenuItem $item, ?Language $language): string
    {
        $name = $language !== null ? $item->getTranslationFor($language)?->getName() : null;

        return $name ?? $item->getTranslation('el')?->getName() ?? ($item->getTranslations()->first()?->getName() ?? '');
    }

    /** Flagged out of stock, or tracked with nothing left. */
    public static function isOutOfStock(MenuItem $item): bool
    {
        return !$item->getInStock()
            || ($item->getTrackAvailableQuantity() && ($item->getAvailableQuantity() ?? 0) <= 0);
    }

    /**
     * @return list<array{id: int|string, title: string, required: bool, max: int, choices: list<array{id: int|string, name: string, price: int}>}>
     */
    public static function groupsFor(MenuItem $item): array
    {
        $groups = [];
        $grouped = [];
        foreach ($item->getOptionGroups() as $group) {
            $choices = [];
            foreach ($group->getChoices() as $extra) {
                $grouped[$extra->getId()] = true;
                $choices[] = self::choice($extra->getId(), $extra);
            }
            if ($choices === []) {
                continue;
            }
            $groups[] = [
                'id' => $group->getId(),
                'title' => $group->getTitle(),
                'required' => $group->getIsRequired(),
                'max' => $group->getMaxChoices() > 0 ? $group->getMaxChoices() : count($choices),
                'choices' => $choices,
            ];
        }

        $loose = [];
        foreach ($item->getAllExtras() as $extra) {
            if (!isset($grouped[$extra->getId()])) {
                $loose[] = self::choice('x' . $extra->getId(), $extra);
            }
        }
        if ($loose !== []) {
            $groups[] = ['id' => self::EXTRAS_GROUP_ID, 'title' => 'Extras', 'required' => false, 'max' => count($loose), 'choices' => $loose];
        }

        return $groups;
    }

    private static function choice(int|string $id, Extra $extra): array
    {
        return ['id' => $id, 'name' => $extra->getName(), 'price' => (int) round($extra->getPrice() * 100)];
    }

    private function item(MenuItem $item, ?Language $language): array
    {
        $translation = $language !== null ? $item->getTranslationFor($language) : null;

        return [
            'id' => $item->getId(),
            'name' => self::itemName($item, $language),
            'description' => $translation?->getDescription() ?? '',
            'price' => (int) round($item->getPrice() * 100),
            'priceUnit' => $item->getPriceUnit(),
            'outOfStock' => self::isOutOfStock($item),
            'isDrink' => $item->getIsDrink(),
            'menuPosition' => $item->getMenuPosition(),
            'printerIds' => array_map(static fn($p): int => $p->getId(), $item->getEffectivePrinters()),
            'optionGroups' => self::groupsFor($item),
        ];
    }
}
