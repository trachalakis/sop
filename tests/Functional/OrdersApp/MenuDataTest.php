<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\OrdersApp\Api\MenuData;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\Extra;
use Domain\Entities\OptionGroup;
use Tests\Support\DatabaseTestCase;

/** The "Default" menu as the waiter orders from it. */
final class MenuDataTest extends DatabaseTestCase
{
    use OrdersFixtures;

    /** @return array<int, array> the payload's items keyed by id */
    private function items(): array
    {
        $this->em->clear();
        $items = [];
        foreach ($this->container->get(MenuData::class)->payload()['sections'] as $section) {
            foreach ($section['items'] as $item) {
                $items[$item['id']] = $item + ['sectionName' => $section['name'], 'sectionId' => $section['id']];
            }
        }

        return $items;
    }

    private function extra(string $name, float $price, $item, ?OptionGroup $group = null, int $position = 1): Extra
    {
        $extra = new Extra($name, $price, $item, null);
        $extra->setPosition($position);
        $extra->setOptionGroup($group);
        $this->em->persist($extra);
        $item->addExtra($extra);

        return $extra;
    }

    public function test_sections_are_active_ones_with_active_items_in_the_documented_shape(): void
    {
        $section = $this->section('Grill');
        $item = $this->item($section, 'Gyros', 6.5);
        $hidden = $this->item($section, 'Hidden', 3.0);
        $hidden->setIsActive(false);
        $parked = $this->section('Parked');
        $parked->setIsActive(false);
        $inParked = $this->item($parked, 'InParked', 2.0);
        $this->em->flush();

        $items = $this->items();

        $this->assertArrayHasKey($item->getId(), $items);
        $this->assertArrayNotHasKey($hidden->getId(), $items, 'inactive items are hidden');
        $this->assertArrayNotHasKey($inParked->getId(), $items, 'inactive sections are hidden');
        $row = $items[$item->getId()];
        $this->assertSame(
            ['id', 'name', 'description', 'price', 'priceUnit', 'outOfStock', 'isDrink', 'menuPosition', 'printerIds', 'optionGroups', 'sectionName', 'sectionId'],
            array_keys($row),
        );
        $this->assertSame(650, $row['price'], 'cents');
        $this->assertSame('item', $row['priceUnit']);
        $this->assertFalse($row['outOfStock']);
        $this->assertFalse($row['isDrink']);
        $this->assertSame($section->getId(), $row['sectionId']);
        $this->assertStringStartsWith('Grill', $row['sectionName']);
        $this->assertStringStartsWith('Gyros', $row['name']);
    }

    public function test_names_and_descriptions_are_the_default_languages(): void
    {
        $item = $this->item(null, 'Souvlaki', 4.0);
        $default = $this->defaultLanguage();
        foreach ($item->getTranslations() as $t) {
            $t->setDescription($t->getLanguage()->getId() === $default->getId() ? 'default desc' : 'other desc');
        }
        $this->em->flush();

        $row = $this->items()[$item->getId()];

        $this->assertStringStartsWith('Souvlaki', $row['name']);
        $this->assertStringEndsWith(' ' . $default->getIsoCode(), $row['name']);
        $this->assertSame('default desc', $row['description']);
    }

    public function test_out_of_stock_covers_the_flag_and_tracked_quantity(): void
    {
        $section = $this->section();
        $flagged = $this->item($section);
        $flagged->setInStock(false);
        $soldOut = $this->item($section);
        $soldOut->setTrackAvailableQuantity(true);
        $soldOut->setAvailableQuantity(0);
        $negative = $this->item($section);
        $negative->setTrackAvailableQuantity(true);
        $negative->setAvailableQuantity(-2);
        $plenty = $this->item($section);
        $plenty->setTrackAvailableQuantity(true);
        $plenty->setAvailableQuantity(3);
        $untrackedZero = $this->item($section);
        $untrackedZero->setAvailableQuantity(0);   // stock is not tracked: the number means nothing
        $this->em->flush();

        $items = $this->items();

        $this->assertTrue($items[$flagged->getId()]['outOfStock']);
        $this->assertTrue($items[$soldOut->getId()]['outOfStock']);
        $this->assertTrue($items[$negative->getId()]['outOfStock']);
        $this->assertFalse($items[$plenty->getId()]['outOfStock']);
        $this->assertFalse($items[$untrackedZero->getId()]['outOfStock']);
    }

    public function test_an_item_with_no_groups_gets_one_optional_group_from_its_extras(): void
    {
        $item = $this->item(null, 'Burger', 8.0);
        $cheese = $this->extra('Cheese', 0.5, $item, null, 1);
        $bacon = $this->extra('Bacon', 1.25, $item, null, 2);
        $this->em->flush();

        $groups = $this->items()[$item->getId()]['optionGroups'];

        $this->assertSame([[
            'id' => 'extras',
            'title' => 'Extras',
            'required' => false,
            'max' => 2,
            'choices' => [
                ['id' => 'x' . $cheese->getId(), 'name' => 'Cheese', 'price' => 50],
                ['id' => 'x' . $bacon->getId(), 'name' => 'Bacon', 'price' => 125],
            ],
        ]], $groups);
    }

    public function test_real_option_groups_keep_their_rules_and_loose_extras_follow(): void
    {
        $item = $this->item(null, 'Coffee', 2.0);
        $group = new OptionGroup();
        $group->setTitle('Sugar');
        $group->setIsRequired(true);
        $group->setMaxChoices(1);
        $group->setPosition(1);
        $group->setMenuItem($item);
        $item->addOptionGroup($group);
        $this->em->persist($group);
        $none = $this->extra('None', 0.0, $item, $group, 1);
        $two = $this->extra('Two', 0.0, $item, $group, 2);
        $empty = new OptionGroup();
        $empty->setTitle('Nothing here');
        $empty->setIsRequired(true);
        $empty->setMaxChoices(0);
        $empty->setPosition(2);
        $empty->setMenuItem($item);
        $item->addOptionGroup($empty);
        $this->em->persist($empty);
        $milk = $this->extra('Milk', 0.3, $item, null, 3);
        $this->em->flush();

        $groups = $this->items()[$item->getId()]['optionGroups'];

        $this->assertCount(2, $groups, 'a group with no choice is not offered');
        $this->assertSame($group->getId(), $groups[0]['id']);
        $this->assertSame('Sugar', $groups[0]['title']);
        $this->assertTrue($groups[0]['required']);
        $this->assertSame(1, $groups[0]['max']);
        $this->assertSame([$none->getId(), $two->getId()], array_column($groups[0]['choices'], 'id'));
        $this->assertSame('extras', $groups[1]['id']);
        $this->assertSame([['id' => 'x' . $milk->getId(), 'name' => 'Milk', 'price' => 30]], $groups[1]['choices']);
    }

    public function test_a_zero_max_means_every_choice(): void
    {
        $item = $this->item();
        $group = new OptionGroup();
        $group->setTitle('Toppings');
        $group->setIsRequired(false);
        $group->setMaxChoices(0);
        $group->setPosition(1);
        $group->setMenuItem($item);
        $item->addOptionGroup($group);
        $this->em->persist($group);
        $this->extra('A', 0.1, $item, $group, 1);
        $this->extra('B', 0.1, $item, $group, 2);
        $this->extra('C', 0.1, $item, $group, 3);
        $this->em->flush();

        $this->assertSame(3, $this->items()[$item->getId()]['optionGroups'][0]['max']);
    }

    public function test_printer_ids_are_the_effective_ones(): void
    {
        $section = $this->section();
        $sectionPrinter = $this->printer();
        $own = $this->printer();
        $section->setPrinters(new ArrayCollection([$sectionPrinter]));
        $inherits = $this->item($section);
        $overrides = $this->item($section);
        $overrides->setPrinters(new ArrayCollection([$own]));
        $this->em->flush();

        $items = $this->items();

        $this->assertSame([$sectionPrinter->getId()], $items[$inherits->getId()]['printerIds']);
        $this->assertSame([$own->getId()], $items[$overrides->getId()]['printerIds']);
    }
}
