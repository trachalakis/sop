<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Serializers\MenuItemSerializer;
use Application\Serializers\MenuSectionSerializer;
use Application\Serializers\MenuSerializer;
use Domain\Entities\Extra;
use Domain\Entities\OptionGroup;
use Domain\Repositories\LanguagesRepository;
use Tests\Support\DatabaseTestCase;

final class MenuSerializersTest extends DatabaseTestCase
{
    public function test_item_section_and_menu_shapes(): void
    {
        $languages = $this->container->get(LanguagesRepository::class)->findBy(['isActive' => true]);
        $codes = array_map(fn($l) => $l->getIsoCode(), $languages);
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $second = MenuEntitiesTest::makeSection($this->em, $menu, 'Second', 2);
        $first = MenuEntitiesTest::makeSection($this->em, $menu, 'First', 1);
        $b = MenuEntitiesTest::makeItem($this->em, $first, 'B', 2.0, 2);
        $a = MenuEntitiesTest::makeItem($this->em, $first, 'A', 1.0, 1);
        $a->getTranslation('el')->setDescription('Περιγραφή');
        $a->setInStock(false);
        $group = new OptionGroup();
        $group->setTitle('G');
        $group->setPosition(1);
        $choice = new Extra('C', 0.0, $a, null);
        $choice->setPosition(1);
        $group->addChoice($choice);
        $a->addOptionGroup($group);
        $a->addExtra($choice);
        $a->addExtra(new Extra('Ungrouped', 1.0, $a, null));
        $this->em->flush();

        $item = MenuItemSerializer::toArray($a, $languages);
        $this->assertSame(['id', 'sectionId', 'position', 'price', 'priceUnit', 'isActive', 'inStock', 'isArchived', 'barcode', 'fiscalDepartment', 'isDrink', 'trackAvailableQuantity', 'availableQuantity', 'translations', 'printerIds', 'optionGroups'], array_keys($item));
        $this->assertSame($first->getId(), $item['sectionId']);
        $this->assertSame(1.0, $item['price']);
        $this->assertSame('item', $item['priceUnit']);
        $this->assertFalse($item['inStock']);
        $this->assertSame($codes, array_keys($item['translations']));
        $this->assertSame(['name' => 'A el', 'description' => 'Περιγραφή'], $item['translations']['el']);
        $this->assertSame(['name' => 'A en', 'description' => ''], $item['translations']['en']);
        $this->assertSame([], $item['printerIds']);
        $this->assertSame([['id' => $group->getId(), 'title' => 'G', 'isRequired' => false, 'maxChoices' => 1, 'position' => 1, 'choices' => [['id' => $choice->getId(), 'name' => 'C', 'price' => 0.0, 'position' => 1]]]], $item['optionGroups'], 'ungrouped extras are not serialized');

        $section = MenuSectionSerializer::toArray($first, $languages);
        $this->assertSame(['id', 'menuId', 'position', 'isActive', 'translations', 'printerIds', 'optionGroups', 'itemCount'], array_keys($section));
        $this->assertSame(['name' => 'First el'], $section['translations']['el']);
        $this->assertSame(2, $section['itemCount']);

        $summary = MenuSerializer::summary($menu);
        $this->assertSame(['id' => $menu->getId(), 'name' => $menu->getName(), 'note' => null, 'menuType' => 'a_la_carte', 'isActive' => true, 'sectionCount' => 2, 'itemCount' => 2, 'archivedCount' => 0], $summary);

        $detail = MenuSerializer::detail($menu, $languages);
        $this->assertSame([$first->getId(), $second->getId()], array_column($detail['sections'], 'id'), 'sections by position');
        $this->assertSame([$a->getId(), $b->getId()], array_column($detail['items'], 'id'), 'items by section then position');
    }
}
