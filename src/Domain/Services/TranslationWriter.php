<?php

declare(strict_types=1);

namespace Domain\Services;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Domain\Entities\Language;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuItemTranslation;
use Domain\Entities\MenuSection;
use Domain\Entities\MenuSectionTranslation;

/** Applies parsed translations (code => {name, description}) to an item or a section. */
final class TranslationWriter
{
    /** @param array<string, array{name:string, description:?string}> $translations @param Language[] $languages */
    public function applyToItem(MenuItem $item, array $translations, array $languages): void
    {
        $collection = self::asCollection($item->getTranslations());
        $item->setTranslations($collection);
        foreach ($translations as $code => $t) {
            $language = self::language($languages, (string) $code);
            if ($language === null) {
                continue;
            }
            $existing = $item->getTranslation($language->getIsoCode());
            if ($t['name'] === '' && ($t['description'] ?? null) === null) {
                if ($existing !== null) {
                    $collection->removeElement($existing);
                }
                continue;
            }
            if ($existing === null) {
                $existing = new MenuItemTranslation();
                $existing->setLanguage($language);
                $existing->setMenuItem($item);
                $collection->add($existing);
            }
            $existing->setName($t['name']);
            $existing->setDescription($t['description'] ?? null);
        }
    }

    /** @param array<string, array{name:string, description:?string}> $translations @param Language[] $languages */
    public function applyToSection(MenuSection $section, array $translations, array $languages): void
    {
        $collection = self::asCollection($section->getTranslations());
        $section->setTranslations($collection);
        foreach ($translations as $code => $t) {
            $language = self::language($languages, (string) $code);
            if ($language === null) {
                continue;
            }
            $existing = $section->getTranslation($language->getIsoCode());
            if ($t['name'] === '') {
                if ($existing !== null) {
                    $collection->removeElement($existing);
                }
                continue;
            }
            if ($existing === null) {
                $existing = new MenuSectionTranslation();
                $existing->setLanguage($language);
                $existing->setMenuSection($section);
                $collection->add($existing);
            }
            $existing->setName($t['name']);
        }
    }

    /** @param Language[] $languages */
    private static function language(array $languages, string $code): ?Language
    {
        foreach ($languages as $language) {
            if ($language->getIsoCode() === $code) {
                return $language;
            }
        }
        return null;
    }

    private static function asCollection(mixed $translations): Collection
    {
        if ($translations instanceof Collection) {
            return $translations;
        }
        return new ArrayCollection(is_iterable($translations) ? (is_array($translations) ? $translations : iterator_to_array($translations)) : []);
    }
}
