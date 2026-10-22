<?php

declare(strict_types=1);

namespace Domain\Services;

use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\OptionGroup;

/** Replaces or clones option groups. Choices of item groups are also item extras (see spec). */
final class OptionGroupWriter
{
    /** @param list<array{title:string,isRequired:bool,maxChoices:int,choices:list<array{name:string,price:float}>}> $groups */
    public function replaceOnItem(MenuItem $item, array $groups): void
    {
        foreach ($item->getOptionGroups() as $old) {
            foreach ($old->getChoices() as $choice) {
                $item->getExtras()->removeElement($choice);
            }
        }
        $item->getOptionGroups()->clear();

        foreach ($groups as $index => $g) {
            $group = self::newGroup($g, $index + 1);
            $item->addOptionGroup($group);
            foreach ($g['choices'] as $ci => $c) {
                $extra = new Extra($c['name'], $c['price'], $item, null);
                $extra->setPosition($ci + 1);
                $group->addChoice($extra);
                $item->addExtra($extra);
            }
        }
    }

    /** @param list<array> $groups */
    public function replaceOnSection(MenuSection $section, array $groups): void
    {
        foreach ($section->getOptionGroups() as $old) {
            foreach ($old->getChoices() as $choice) {
                $section->getExtras()->removeElement($choice);
            }
        }
        $section->getOptionGroups()->clear();

        foreach ($groups as $index => $g) {
            $group = self::newGroup($g, $index + 1);
            $section->addOptionGroup($group);
            foreach ($g['choices'] as $ci => $c) {
                $extra = new Extra($c['name'], $c['price'], null, null);
                $extra->setPosition($ci + 1);
                $group->addChoice($extra);
            }
        }
    }

    /** @param iterable<OptionGroup> $sourceGroups */
    public function cloneGroupsTo(iterable $sourceGroups, MenuItem|MenuSection $target): void
    {
        $position = $target->getOptionGroups()->count();
        foreach ($sourceGroups as $source) {
            $group = new OptionGroup();
            $group->setTitle($source->getTitle());
            $group->setIsRequired($source->getIsRequired());
            $group->setMaxChoices($source->getMaxChoices());
            $group->setPosition(++$position);
            $target->addOptionGroup($group);
            foreach ($source->getChoices() as $choice) {
                // After convert_section_extras_to_item_groups.php no section-group choice carries menu_section_id,
                // so this branch only matters for data created before that migration.
                $keepsSectionOwner = $target instanceof MenuSection && $choice->getMenuSection() !== null;
                $extra = new Extra(
                    $choice->getName(),
                    $choice->getPrice(),
                    $target instanceof MenuItem ? $target : null,
                    $keepsSectionOwner ? $target : null
                );
                $extra->setPosition($choice->getPosition());
                $group->addChoice($extra);
                if ($target instanceof MenuItem || $keepsSectionOwner) {
                    $target->addExtra($extra);
                }
            }
        }
    }

    private static function newGroup(array $g, int $position): OptionGroup
    {
        $group = new OptionGroup();
        $group->setTitle($g['title']);
        $group->setIsRequired((bool) $g['isRequired']);
        $group->setMaxChoices((int) $g['maxChoices']);
        $group->setPosition($position);
        return $group;
    }
}
