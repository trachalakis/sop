<?php

declare(strict_types=1);

namespace Domain\Services;

use Doctrine\Common\Collections\ArrayCollection;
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
        $copied = 0;
        $skipped = 0;
        foreach ($targets as $target) {
            foreach ($items as $item) {
                $section = $this->findOrCreateSection($target, $item->getMenuSection());
                $existing = $this->findItemByName($section, $this->nameOf($item));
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
        foreach ($targets as $target) {
            $this->findOrCreateSection($target, $section);
        }
        $items = array_values(array_filter($section->getMenuItems()->toArray(), fn(MenuItem $i) => !$i->getIsArchived()));
        return $this->copyItems($items, $targets, $overwrite);
    }

    public function copyMenu(Menu $source, Menu $target): void
    {
        foreach ($source->getMenuSections() as $section) {
            $clone = ($this->cloneSection)($section, $target, true);
            $target->getMenuSections()->add($clone);
        }
    }

    private function findOrCreateSection(Menu $target, MenuSection $like): MenuSection
    {
        $wanted = $this->normalise($this->sectionNameOf($like));
        foreach ($target->getMenuSections() as $candidate) {
            if ($this->normalise($this->sectionNameOf($candidate)) === $wanted) {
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

    private function findItemByName(MenuSection $section, string $name): ?MenuItem
    {
        $wanted = $this->normalise($name);
        foreach ($section->getMenuItems() as $item) {
            if (!$item->getIsArchived() && $this->normalise($this->nameOf($item)) === $wanted) {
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
        $existing->setTrackAvailableQuantity($source->getTrackAvailableQuantity());
        $existing->setPrinters(new ArrayCollection($source->getPrinters()->toArray()));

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

    private function nameOf(MenuItem $item): string
    {
        $default = $this->defaultLanguage->language();
        $t = $default !== null ? $item->getTranslationFor($default) : null;
        return $t ? $t->getName() : '';
    }

    private function sectionNameOf(MenuSection $section): string
    {
        $default = $this->defaultLanguage->language();
        $t = $default !== null ? $section->getTranslationFor($default) : null;
        return $t ? $t->getName() : '';
    }

    private function normalise(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }
}
