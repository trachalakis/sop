<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Sections\ApplyDefaultGroups;
use Application\Actions\Admin\Api\Sections\CopySection;
use Application\Actions\Admin\Api\Sections\CreateSection;
use Application\Actions\Admin\Api\Sections\DeleteSection;
use Application\Actions\Admin\Api\Sections\SortItems;
use Application\Actions\Admin\Api\Sections\UpdateSection;
use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\OptionGroup;
use Domain\Entities\Printer;
use Application\Serializers\MenuSectionSerializer;
use Application\Actions\Admin\Api\Sections\SectionWriter;
use Domain\Repositories\LanguagesRepository;
use Tests\Support\ApiTestCase;

final class SectionsApiTest extends ApiTestCase
{
    /**
     * A section save carries translations and groups. What a category's items route to is read-only in this
     * payload and SectionRoutingTest owns the rule.
     */
    public function test_create_update_with_translations_and_groups(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        MenuEntitiesTest::makeSection($this->em, $menu, 'First', 1);
        $this->em->flush();
        // The mandatory name goes to whichever language is the default, and the clearable one to an active
        // language that is not: naming el_GR and en_EN here would red the first time the owner moved the default.
        $default = $this->defaultLanguageId();
        $other = $this->otherLanguageId();

        $create = $this->call(CreateSection::class, 'POST', '/admin/api/menus/' . $menu->getId() . '/sections', [
            'translations' => [$default => ['name' => 'Ψητά'], $other => ['name' => 'Grill']],
            'optionGroups' => [['title' => 'Sauce', 'isRequired' => false, 'maxChoices' => 1, 'choices' => [['name' => 'BBQ', 'price' => 0]]]],
        ], ['id' => (string) $menu->getId()]);
        $this->assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $section = $this->json($create)['section'];
        $this->assertSame(2, $section['position']);
        $this->assertSame('Ψητά', $section['translations'][$default]['name']);
        $this->assertSame('Grill', $section['translations'][$other]['name']);
        $this->assertSame([], $section['printerIds'], 'a new section has no items, so it routes nowhere');
        $this->assertSame([], $section['partialPrinterIds']);
        $this->assertSame('Sauce', $section['optionGroups'][0]['title']);

        $update = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $section['id'], [
            'translations' => [$other => ['name' => '']],
            'optionGroups' => [['title' => 'Side', 'isRequired' => true, 'maxChoices' => 1, 'choices' => [['name' => 'Fries', 'price' => 0], ['name' => 'Salad', 'price' => 1]]]],
        ], ['id' => (string) $section['id']]);
        $this->assertSame(200, $update->getStatusCode(), (string) $update->getBody());
        $updated = $this->json($update)['section'];
        $this->assertSame('', $updated['translations'][$other]['name'], 'empty name clears the translation');
        $this->assertSame('Ψητά', $updated['translations'][$default]['name'], 'omitted language untouched');
        $this->assertSame(['Side'], array_column($updated['optionGroups'], 'title'), 'groups replaced');

        $bad = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $section['id'], ['translations' => [$default => ['name' => '']]], ['id' => (string) $section['id']]);
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($bad)['error']['fields']);
    }

    /**
     * `printerIds` on a section is what its items route to, an output-only field: a client that echoes a GET payload
     * back into a PUT is ignored on that key rather than refused, and nothing it names is written.
     */
    public function test_an_echoed_printer_ids_key_is_ignored_and_writes_nothing(): void
    {
        $printer = new \Domain\Entities\Printer();
        $printer->setName('label-' . bin2hex(random_bytes(4)));
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(\Domain\Enums\PrinterType::SDP);
        $printer->setIsUtilityPrinter(false);
        $printer->setIsReceiptPrinter(false);
        $this->em->persist($printer);
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Echo', 1);
        $this->em->flush();
        $id = $section->getId();

        $response = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $id, [
            'isActive' => true,
            'printerIds' => [$printer->getId()],
        ], ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(
            0,
            (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM menu_sections_printers WHERE menu_section_id = ?', [$id]),
            'the section\'s own list was not written'
        );
    }

    /** A printer seeded for one test, named label-<8 hex>; $active false parks it. Rolled back with the transaction. */
    private function printer(bool $active = true, bool $utility = false): Printer
    {
        $printer = new Printer();
        $printer->setName('label-' . bin2hex(random_bytes(4)));
        $printer->setIsActive($active);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(\Domain\Enums\PrinterType::SDP);
        $printer->setIsUtilityPrinter($utility);
        $printer->setIsReceiptPrinter(false);
        $this->em->persist($printer);
        return $printer;
    }

    private function sectionRows(int $sectionId): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT printer_id FROM menu_sections_printers WHERE menu_section_id = ? ORDER BY printer_id', [$sectionId]);
        return array_map('intval', $ids);
    }

    private function itemRows(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM menu_items_printers');
    }

    private function put(int $sectionId, array $body): \Psr\Http\Message\ResponseInterface
    {
        return $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $sectionId, $body, ['id' => (string) $sectionId]);
    }

    /**
     * Two facts, two keys, and the fixture gives them DIFFERENT printers: the section's own list is $own, its items
     * name only $viaItems, so a serializer that swapped one source for the other fails on the literal ids.
     */
    public function test_the_payload_carries_the_sections_own_list_and_its_items_derived_list_separately(): void
    {
        $own = $this->printer();
        $viaItems = $this->printer();
        $archivedOnly = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Two facts', 1);
        $section->getPrinters()->add($own);
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'A', 1.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'B', 1.0, 2);
        $gone = MenuEntitiesTest::makeItem($this->em, $section, 'Gone', 1.0, 3);
        $a->getPrinters()->add($viaItems);
        $b->getPrinters()->add($viaItems);
        $gone->getPrinters()->add($archivedOnly);
        $gone->setIsArchived(true);
        $this->em->flush();
        $id = $section->getId();
        $this->em->clear();

        $languages = $this->container->get(LanguagesRepository::class)->findBy(['isActive' => true]);
        $payload = MenuSectionSerializer::toArray($this->em->find(MenuSection::class, $id), $languages);
        $this->assertSame([$own->getId()], $payload['ownPrinterIds'], 'the section\'s own list');
        $this->assertSame([$viaItems->getId()], $payload['printerIds'], 'what its non-archived items route to, which is not the own list');
        $this->assertSame([], $payload['partialPrinterIds'], 'both live items name it, so it is not partial');
        $this->assertSame(3, $payload['itemCount'], 'itemCount is every item, the derived lists are non-archived only');

        // And over the wire, by the literal key.
        $this->em->clear();
        $response = $this->put($id, ['isActive' => true]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $wire = $this->json($response)['section'];
        $this->assertSame([$own->getId()], $wire['ownPrinterIds']);
        $this->assertSame([$viaItems->getId()], $wire['printerIds']);
    }

    /**
     * The difference from everything the deleted matrix did: writing a category's own list does not write through
     * to its items. Counted in the table, before and after, not read back from the payload.
     */
    public function test_setting_the_sections_own_list_leaves_menu_items_printers_untouched(): void
    {
        $itemPrinter = $this->printer();
        $x = $this->printer();
        $y = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Untouched', 1);
        $named = MenuEntitiesTest::makeItem($this->em, $section, 'Named', 1.0, 1);
        $inheriting = MenuEntitiesTest::makeItem($this->em, $section, 'Inheriting', 1.0, 2);
        $named->getPrinters()->add($itemPrinter);
        $this->em->flush();
        $id = $section->getId();
        $before = $this->itemRows();
        $namedRowsBefore = $this->em->getConnection()->fetchFirstColumn('SELECT station_id FROM menu_items_printers WHERE menu_item_id = ?', [$named->getId()]);

        $response = $this->put($id, ['ownPrinterIds' => [$x->getId(), $y->getId()]]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(
            [min($x->getId(), $y->getId()), max($x->getId(), $y->getId())],
            $this->sectionRows($id),
            'the section\'s own list was written'
        );
        $this->assertSame($before, $this->itemRows(), 'menu_items_printers has the same number of rows');
        $this->assertSame($namedRowsBefore, $this->em->getConnection()->fetchFirstColumn('SELECT station_id FROM menu_items_printers WHERE menu_item_id = ?', [$named->getId()]));
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM menu_items_printers WHERE menu_item_id = ?', [$inheriting->getId()]), 'an inheriting item stays inheriting');

        // Replaced wholesale, an omitted key leaves it alone, and an empty list clears it.
        $this->assertSame(200, $this->put($id, ['ownPrinterIds' => [$y->getId()]])->getStatusCode());
        $this->assertSame([$y->getId()], $this->sectionRows($id));
        $this->assertSame(200, $this->put($id, ['isActive' => true])->getStatusCode());
        $this->assertSame([$y->getId()], $this->sectionRows($id), 'no ownPrinterIds key, no change');
        $cleared = $this->put($id, ['ownPrinterIds' => []]);
        $this->assertSame([], $this->json($cleared)['section']['ownPrinterIds']);
        $this->assertSame([], $this->sectionRows($id));
        $this->assertSame($before, $this->itemRows());
    }

    public function test_an_unknown_printer_id_is_422(): void
    {
        $known = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Unknown', 1);
        $this->em->flush();
        $id = $section->getId();

        // One good id and one that is no printer: the whole body is refused, and nothing is written.
        $bad = $this->put($id, ['ownPrinterIds' => [$known->getId(), 999999999]]);
        $this->assertSame(422, $bad->getStatusCode(), (string) $bad->getBody());
        $this->assertSame('Άγνωστος εκτυπωτής', $this->json($bad)['error']['fields']['ownPrinterIds']);
        $this->assertSame([], $this->sectionRows($id));

        // validate() reports the printer error together with the parser's, in one 422 and before anything is applied.
        $both = $this->put($id, ['translations' => [$this->defaultLanguageId() => ['name' => '']], 'ownPrinterIds' => [999999999]]);
        $this->assertSame(422, $both->getStatusCode());
        $this->assertEqualsCanonicalizing(['name', 'ownPrinterIds'], array_keys($this->json($both)['error']['fields']));

        $shape = $this->put($id, ['ownPrinterIds' => 'bar']);
        $this->assertSame(422, $shape->getStatusCode());
        $this->assertSame('Αναμενόταν λίστα εκτυπωτών', $this->json($shape)['error']['fields']['ownPrinterIds']);

        $create = $this->call(CreateSection::class, 'POST', '/admin/api/menus/' . $section->getMenu()->getId() . '/sections', [
            'translations' => [$this->defaultLanguageId() => ['name' => 'Νέα']],
            'ownPrinterIds' => [999999999],
        ], ['id' => (string) $section->getMenu()->getId()]);
        $this->assertSame(422, $create->getStatusCode());
        $this->assertSame('Άγνωστος εκτυπωτής', $this->json($create)['error']['fields']['ownPrinterIds']);

        // apply() checks for itself: it is reachable by a caller that never ran validate().
        $errors = $this->container->get(SectionWriter::class)->apply($section, ['ownPrinterIds' => [999999999]]);
        $this->assertSame(['ownPrinterIds' => 'Άγνωστος εκτυπωτής'], $errors);
        $this->assertCount(0, $section->getPrinters(), 'and it wrote nothing');
    }

    /** printersFor() accepts any stored id, so a printer the owner has parked (and a utility one) can still be named. */
    public function test_a_parked_printer_can_be_named_by_a_section(): void
    {
        $parked = $this->printer(false);
        $utility = $this->printer(true, true);
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Parked', 1);
        $this->em->flush();
        $id = $section->getId();

        $response = $this->put($id, ['ownPrinterIds' => [$parked->getId(), $utility->getId()]]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $ids = $this->json($response)['section']['ownPrinterIds'];
        sort($ids);
        $this->assertSame([min($parked->getId(), $utility->getId()), max($parked->getId(), $utility->getId())], $ids);
        $this->assertSame($ids, $this->sectionRows($id));
    }

    /**
     * The order the payload publishes the own list in, which no other test pins: by printer NAME, then id.
     *
     * Three orders have to differ for this to say anything, so the fixture makes them differ. `$zed` is persisted
     * first and so holds the LOWER id while sorting LAST by name, and the body sends it first -- so name order is
     * the reverse of both the id order and the order the client sent. An unsorted serializer would answer the
     * client's order and an id-sorted one the storage order; only the name sort answers [$ay, $zed].
     *
     * It matters because the category drawer renders these as chips in payload order: an order that moves between
     * saves would reshuffle the row under the owner's cursor for no reason they could see.
     */
    public function test_the_own_list_is_published_in_printer_name_order(): void
    {
        $zed = $this->printer();
        $zed->setName('label-z' . bin2hex(random_bytes(4)));
        $ay = $this->printer();
        $ay->setName('label-a' . bin2hex(random_bytes(4)));
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Order', 1);
        $this->em->flush();
        $this->assertLessThan($ay->getId(), $zed->getId(), 'the fixture needs name order to disagree with id order');

        $response = $this->put($section->getId(), ['ownPrinterIds' => [$zed->getId(), $ay->getId()]]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([$ay->getId(), $zed->getId()], $this->json($response)['section']['ownPrinterIds']);
    }

    /** The read-only line keeps its partial marker, and it is independent of the section's own list. */
    public function test_the_derived_line_still_reports_a_partial_section(): void
    {
        $own = $this->printer();
        $partial = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Partial', 1);
        $section->getPrinters()->add($own);
        $names = MenuEntitiesTest::makeItem($this->em, $section, 'Names', 1.0, 1);
        MenuEntitiesTest::makeItem($this->em, $section, 'Inherits', 1.0, 2);
        $names->getPrinters()->add($partial);
        $this->em->flush();
        $id = $section->getId();
        $this->em->clear();

        $response = $this->put($id, ['isActive' => true]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $wire = $this->json($response)['section'];
        $this->assertSame([$partial->getId()], $wire['printerIds']);
        $this->assertSame([$partial->getId()], $wire['partialPrinterIds'], 'one of two live items names it');
        $this->assertSame([$own->getId()], $wire['ownPrinterIds']);
    }

    public function test_delete_conflicts_while_items_exist(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Del');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'X');
        $this->em->flush();
        $id = $section->getId();

        $this->assertSame(409, $this->call(DeleteSection::class, 'DELETE', '/admin/api/sections/' . $id, null, ['id' => (string) $id])->getStatusCode());
        $this->em->remove($item);
        $this->em->flush();
        $this->assertSame(204, $this->call(DeleteSection::class, 'DELETE', '/admin/api/sections/' . $id, null, ['id' => (string) $id])->getStatusCode());
        $this->em->clear();
        $this->assertNull($this->em->find(MenuSection::class, $id));
        $this->assertSame(404, $this->call(DeleteSection::class, 'DELETE', '/admin/api/sections/' . $id, null, ['id' => (string) $id])->getStatusCode());
    }

    public function test_copy_section_to_two_menus_and_apply_default_groups(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'A', 1.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'B', 2.0, 2);
        $default = new OptionGroup();
        $default->setTitle('Side');
        $default->setPosition(1);
        $default->addChoice(new Extra('Fries', 0.0, null, null));
        $section->addOptionGroup($default);
        $own = new OptionGroup();
        $own->setTitle('Side');
        $own->setPosition(1);
        $c = new Extra('Rice', 0.0, $a, null);
        $own->addChoice($c);
        $a->addOptionGroup($own);
        $a->addExtra($c);
        $t1 = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $t2 = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $this->em->flush();

        $apply = $this->call(ApplyDefaultGroups::class, 'POST', '/admin/api/sections/' . $section->getId() . '/apply-default-groups', null, ['id' => (string) $section->getId()]);
        $this->assertSame(200, $apply->getStatusCode());
        $this->assertSame(['updated' => 1], $this->json($apply), 'only B was missing "Side"');
        $this->assertCount(1, $a->getOptionGroups());
        $this->assertCount(1, $b->getOptionGroups());

        $copy = $this->call(CopySection::class, 'POST', '/admin/api/sections/' . $section->getId() . '/copy', ['targetMenuIds' => [$t1->getId(), $t2->getId()], 'overwrite' => false], ['id' => (string) $section->getId()]);
        $this->assertSame(200, $copy->getStatusCode(), (string) $copy->getBody());
        $this->assertSame(['copied' => 4, 'skipped' => 0], $this->json($copy));
        $this->em->clear();
        $this->assertCount(1, $this->em->find(\Domain\Entities\Menu::class, $t1->getId())->getMenuSections());

        $self = $this->call(CopySection::class, 'POST', '/admin/api/sections/' . $section->getId() . '/copy', ['targetMenuIds' => [$menu->getId()]], ['id' => (string) $section->getId()]);
        $this->assertSame(422, $self->getStatusCode(), 'cannot copy to its own menu');
    }

    public function test_sort_items_within_section(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'S');
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'A', 1.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'B', 1.0, 2);
        $other = MenuEntitiesTest::makeSection($this->em, $menu, 'O', 2);
        $o = MenuEntitiesTest::makeItem($this->em, $other, 'O', 1.0, 1);
        $this->em->flush();

        $sort = $this->call(SortItems::class, 'PUT', '/admin/api/sections/' . $section->getId() . '/items/order', ['ids' => [$b->getId(), $o->getId(), $a->getId()]], ['id' => (string) $section->getId()]);
        $this->assertSame(204, $sort->getStatusCode());
        $this->em->clear();
        $items = $this->em->getRepository(MenuItem::class)->findBy(['menuSection' => $section->getId()], ['position' => 'asc']);
        $this->assertSame([$b->getId(), $a->getId()], array_map(fn($i) => $i->getId(), $items));
        $this->assertSame(1, $this->em->find(MenuItem::class, $o->getId())->getPosition(), 'foreign item ignored');
    }
}
