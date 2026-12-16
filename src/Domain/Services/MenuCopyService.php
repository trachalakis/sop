<?php

declare(strict_types=1);

namespace Domain\Services;

use Domain\Entities\Language;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Enums\PriceUnit;
use Domain\Repositories\LanguagesRepository;

/** Copy items, a section or a whole menu to other menus, matching sections and items by default-language name. */
final class MenuCopyService
{
    /** @var Language[]|null */
    private ?array $languages = null;

    public function __construct(
        private CloneMenuItem $cloneItem,
        private CloneMenuSection $cloneSection,
        private OptionGroupWriter $groups,
        private TranslationWriter $translations,
        private DefaultLanguage $defaultLanguage,
        private LanguagesRepository $languagesRepository
    ) {
    }

    /** @param MenuItem[] $items @param Menu[] $targets @return array{copied:int, skipped:int} */
    public function copyItems(array $items, array $targets, bool $overwrite): array
    {
        $this->languages = null;
        // Resolved once for the whole run: DefaultLanguage is unmemoised, and the name lookups below sit
        // inside two nested matching loops — a query per call would be thousands for one copy.
        $default = $this->defaultLanguage->language();
        $copied = 0;
        $skipped = 0;
        foreach ($targets as $target) {
            foreach ($items as $item) {
                $section = $this->findOrCreateSection($target, $item->getMenuSection(), $default);
                $existing = $this->findItemByName($section, $this->nameOf($item, $default), $default);
                if ($existing !== null && !$overwrite) {
                    $skipped++;
                    continue;
                }
                if ($existing !== null) {
                    $this->overwrite($existing, $item);
                } else {
                    $clone = ($this->cloneItem)($item);
                    $clone->setMenuSection($section);
                    $clone->setPosition($this->nextPosition($section));
                    $section->getMenuItems()->add($clone);
                }
                $copied++;
            }
        }
        return ['copied' => $copied, 'skipped' => $skipped];
    }

    /** @param Menu[] $targets @return array{copied:int, skipped:int} */
    public function copySection(MenuSection $section, array $targets, bool $overwrite): array
    {
        $default = $this->defaultLanguage->language();
        foreach ($targets as $target) {
            $this->findOrCreateSection($target, $section, $default);
        }
        $items = array_values(array_filter($section->getMenuItems()->toArray(), fn(MenuItem $i) => $i->getIsActive()));
        return $this->copyItems($items, $targets, $overwrite);
    }

    public function copyMenu(Menu $source, Menu $target): void
    {
        foreach ($source->getMenuSections() as $section) {
            $clone = ($this->cloneSection)($section, $target, true);
            $target->getMenuSections()->add($clone);
        }
    }

    private function findOrCreateSection(Menu $target, MenuSection $like, ?Language $default): MenuSection
    {
        $wanted = $this->normalise($this->sectionNameOf($like, $default));
        foreach ($target->getMenuSections() as $candidate) {
            if ($this->normalise($this->sectionNameOf($candidate, $default)) === $wanted) {
                return $candidate;
            }
        }
        $created = ($this->cloneSection)($like, $target, false);
        $max = 0;
        foreach ($target->getMenuSections() as $s) {
            $max = max($max, (int) $s->getPosition());
        }
        $created->setPosition($max + 1);
        $target->getMenuSections()->add($created);
        return $created;
    }

    private function findItemByName(MenuSection $section, string $name, ?Language $default): ?MenuItem
    {
        $wanted = $this->normalise($name);
        foreach ($section->getMenuItems() as $item) {
            if ($item->getIsActive() && $this->normalise($this->nameOf($item, $default)) === $wanted) {
                return $item;
            }
        }
        return null;
    }

    private function overwrite(MenuItem $existing, MenuItem $source): void
    {
        $existing->setPrice($source->getPrice());
        $existing->setPriceUnit(PriceUnit::from($source->getPriceUnit()));
        $existing->setIsActive($source->getIsActive());
        $existing->setInStock($source->getInStock());
        $existing->setIsDrink($source->getIsDrink());
        $existing->setVatRate($source->getVatRate());
        $existing->setTrackAvailableQuantity($source->getTrackAvailableQuantity());

        // Routing is deliberately NOT copied onto an item that already exists. It is not menu content - it says
        // which physical station cooks the thing - and it is edited in menu administration, on the item and
        // its section, not here. Replacing it here, which is what this used to do, dropped every route the target had
        // and the source lacked: copying a section into a menu that already had it silently removed that menu's
        // `Pass` and `Receipts` routes, reachable from CopySection, CopyItems and CreateMenu, and left the target
        // section's own list describing routing that no longer existed. A brand-new item still inherits the source's
        // routes, through CloneMenuItem; what the owner already routed by hand is left alone.

        // Keyed by language id: pt_PT and pt_BR are two languages, and a copy must carry both.
        $translations = [];
        foreach ($this->languages() as $language) {
            $t = $source->getTranslationFor($language);
            $translations[$language->getId()] = $t !== null
                ? ['name' => $t->getName(), 'description' => $t->getDescription()]
                : ['name' => '', 'description' => null];
        }
        $this->translations->applyToItem($existing, $translations, $this->languages());

        $this->groups->replaceOnItem($existing, []);
        $this->groups->cloneGroupsTo($source->getOptionGroups(), $existing);
    }

    /** @return Language[] */
    private function languages(): array
    {
        return $this->languages ??= $this->languagesRepository->findBy(['isActive' => true]);
    }

    private function nextPosition(MenuSection $section): int
    {
        $max = 0;
        foreach ($section->getMenuItems() as $item) {
            $max = max($max, (int) $item->getPosition());
        }
        return $max + 1;
    }

    private function nameOf(MenuItem $item, ?Language $default): string
    {
        $t = $default !== null ? $item->getTranslationFor($default) : null;
        return $t ? $t->getName() : '';
    }

    private function sectionNameOf(MenuSection $section, ?Language $default): string
    {
        $t = $default !== null ? $section->getTranslationFor($default) : null;
        return $t ? $t->getName() : '';
    }

    private function normalise(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }
}
