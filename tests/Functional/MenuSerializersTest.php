<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Serializers\MenuItemSerializer;
use Application\Serializers\MenuSectionSerializer;
use Application\Serializers\MenuSerializer;
use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\OptionGroup;
use Domain\Repositories\LanguagesRepository;
use Tests\Support\DatabaseTestCase;

final class MenuSerializersTest extends DatabaseTestCase
{
    public function test_item_section_and_menu_shapes(): void
    {
        $languages = $this->container->get(LanguagesRepository::class)->findBy(['isActive' => true]);
        $ids = array_map(fn($l) => $l->getId(), $languages);
        $el = $this->languageId('el_GR');
        $en = $this->languageId('en_EN');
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
        $this->assertSame($ids, array_keys($item['translations']), 'keyed by language id, not by the two-letter code');
        $this->assertSame(['name' => 'A el', 'description' => 'Περιγραφή'], $item['translations'][$el]);
        $this->assertSame(['name' => 'A en', 'description' => ''], $item['translations'][$en]);
        $this->assertSame([], $item['printerIds']);
        $this->assertSame([['id' => $group->getId(), 'title' => 'G', 'isRequired' => false, 'maxChoices' => 1, 'position' => 1, 'choices' => [['id' => $choice->getId(), 'name' => 'C', 'price' => 0.0, 'position' => 1]]]], $item['optionGroups'], 'ungrouped extras are not serialized');

        $section = MenuSectionSerializer::toArray($first, $languages);
        $this->assertSame(['id', 'menuId', 'position', 'isActive', 'translations', 'printerIds', 'partialPrinterIds', 'ownPrinterIds', 'optionGroups', 'itemCount'], array_keys($section));
        // Both read from the items' own printers (menu_items_printers), not from the section's default list in
        // menu_sections_printers: that is a different fact, 0 rows on this install while the item table is 859.
        // SectionRoutingTest owns the rule.
        $this->assertSame([], $section['printerIds'], 'these two items route nowhere');
        $this->assertSame([], $section['partialPrinterIds']);
        $this->assertSame([], $section['ownPrinterIds'], 'a category starts with no list of its own');
        $this->assertSame($ids, array_keys($section['translations']));
        $this->assertSame(['name' => 'First el'], $section['translations'][$el]);
        $this->assertSame(2, $section['itemCount']);

        $summary = MenuSerializer::summary($menu);
        $this->assertSame(['id' => $menu->getId(), 'name' => $menu->getName(), 'note' => null, 'menuType' => 'a_la_carte', 'isActive' => true, 'sectionCount' => 2, 'itemCount' => 2, 'archivedCount' => 0], $summary);

        $detail = MenuSerializer::detail($menu, $languages);
        $this->assertSame([$first->getId(), $second->getId()], array_column($detail['sections'], 'id'), 'sections by position');
        $this->assertSame([$a->getId(), $b->getId()], array_column($detail['items'], 'id'), 'items by section then position');
    }

    /**
     * Task 1 added ON DELETE RESTRICT, so no new orphan can appear; rows written before it could point at a
     * language that is gone. The serializer asks each ACTIVE language for its translation and matches on the
     * language's id — which a Doctrine lazy object answers without loading the missing row — so an orphan is
     * skipped and the payload can never carry a key no language in the list matches. The zz_ZZ language below
     * has no translation of its own, which is what forces the scan to walk past the orphan row.
     */
    public function test_a_translation_row_pointing_at_a_deleted_language_is_skipped(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Orphans');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Ghost');
        $added = LanguageEntitiesTest::makeLanguage($this->em, 'zz_ZZ', 'Zz ' . bin2hex(random_bytes(3)), true, 7);
        $this->em->flush();

        // Reproduce a pre-foreign-key row: PostgreSQL rolls DDL back with the test's transaction.
        $connection = $this->em->getConnection();
        $connection->executeStatement('ALTER TABLE menu_item_translations DROP CONSTRAINT menu_item_translations_language_fk');
        $connection->executeStatement(
            'INSERT INTO menu_item_translations (menu_item_id, language_id, name) VALUES (?, ?, ?)',
            [$item->getId(), 2147483647, 'Ghost xx']
        );
        $id = $item->getId();
        $addedId = $added->getId();
        $this->em->clear();

        $languages = $this->container->get(LanguagesRepository::class)->findBy(['isActive' => true]);
        $payload = MenuItemSerializer::toArray($this->em->find(MenuItem::class, $id), $languages);
        $this->assertSame(array_map(fn($l) => $l->getId(), $languages), array_keys($payload['translations']));
        $this->assertSame('Ghost el', $payload['translations'][$this->languageId('el_GR')]['name']);
        $this->assertSame('', $payload['translations'][$addedId]['name'], 'a language with no row of its own reads empty');
    }

}
