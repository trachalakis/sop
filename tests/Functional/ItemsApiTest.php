<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Items\BulkStock;
use Application\Actions\Admin\Api\Items\CopyItems;
use Application\Actions\Admin\Api\Items\CreateItem;
use Application\Actions\Admin\Api\Items\DeleteItem;
use Application\Actions\Admin\Api\Items\UpdateItem;
use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\OptionGroup;
use Domain\Repositories\OrderEntriesRepository;
use Domain\Repositories\PrintersRepository;
use Tests\Support\ApiTestCase;

final class ItemsApiTest extends ApiTestCase
{
    private function sectionWithDefault(): array
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $default = new OptionGroup();
        $default->setTitle('Side');
        $default->setIsRequired(true);
        $default->setPosition(1);
        $default->addChoice(new Extra('Fries', 0.0, null, null));
        $section->addOptionGroup($default);
        $this->em->flush();
        return [$menu, $section];
    }

    public function test_create_inherits_section_defaults_unless_groups_given(): void
    {
        [, $section] = $this->sectionWithDefault();
        $create = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $section->getId() . '/items', [
            'translations' => [$this->defaultLanguageId() => ['name' => 'Μπριζόλα', 'description' => 'Χοιρινή']],
            'price' => 12.5, 'priceUnit' => 'item',
        ], ['id' => (string) $section->getId()]);
        $this->assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $item = $this->json($create)['item'];
        $this->assertSame(1, $item['position']);
        $this->assertTrue($item['isActive']);
        $this->assertTrue($item['inStock']);
        $this->assertSame('Χοιρινή', $item['translations'][$this->defaultLanguageId()]['description']);
        $this->assertSame(['Side'], array_column($item['optionGroups'], 'title'), 'section defaults copied');
        $this->assertTrue($item['optionGroups'][0]['isRequired']);
        $this->assertSame([], $item['printerIds']);

        $explicit = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $section->getId() . '/items', [
            'translations' => [$this->defaultLanguageId() => ['name' => 'Ψάρι']], 'price' => 52, 'priceUnit' => 'kg', 'optionGroups' => [],
        ], ['id' => (string) $section->getId()]);
        $this->assertSame(201, $explicit->getStatusCode());
        $this->assertSame([], $this->json($explicit)['item']['optionGroups']);
        $this->assertSame('kg', $this->json($explicit)['item']['priceUnit']);
        $this->assertSame(2, $this->json($explicit)['item']['position']);

        // A name in a language that is NOT the default does not satisfy the mandatory default name.
        $bad = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $section->getId() . '/items', ['translations' => [$this->otherLanguageId() => ['name' => 'x']], 'price' => -1], ['id' => (string) $section->getId()]);
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($bad)['error']['fields']);
        $this->assertArrayHasKey('price', $this->json($bad)['error']['fields']);
    }

    public function test_an_item_whose_extra_takes_money_off_can_be_saved(): void
    {
        // Live item 1195 («Κρητική σαλάτα») carries «μισή μερίδα» at -3.50 and could not be saved at all: every
        // save resends the whole list of choices, and a negative price was refused.
        [, $section] = $this->sectionWithDefault();
        $groups = [['title' => 'Έξτρα', 'isRequired' => false, 'maxChoices' => 1, 'choices' => [['name' => 'μισή μερίδα', 'price' => -3.5], ['name' => 'Take away', 'price' => -0.5]]]];
        $create = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $section->getId() . '/items', [
            'translations' => [$this->defaultLanguageId() => ['name' => 'Κρητική σαλάτα']], 'price' => 11.5, 'priceUnit' => 'item', 'optionGroups' => $groups,
        ], ['id' => (string) $section->getId()]);
        $this->assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $item = $this->json($create)['item'];
        $this->assertEquals([-3.5, -0.5], array_column($item['optionGroups'][0]['choices'], 'price'));

        // Change something else and send the choices back exactly as they were read.
        $update = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $item['id'], ['price' => 12, 'optionGroups' => $item['optionGroups']], ['id' => (string) $item['id']]);
        $this->assertSame(200, $update->getStatusCode(), (string) $update->getBody());
        $saved = $this->json($update)['item'];
        $this->assertEquals(12.0, $saved['price']);
        $this->assertEquals([-3.5, -0.5], array_column($saved['optionGroups'][0]['choices'], 'price'));
    }

    public function test_update_partial_groups_replacement_printers_and_move(): void
    {
        [$menu, $section] = $this->sectionWithDefault();
        $other = MenuEntitiesTest::makeSection($this->em, $menu, 'Bar', 2);
        $foreignMenu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $foreign = MenuEntitiesTest::makeSection($this->em, $foreignMenu, 'F');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Burger', 10.0, 1);
        $loose = new Extra('Loose', 1.0, $item, null);
        $item->addExtra($loose);
        $this->em->flush();
        $id = $item->getId();
        $printer = $this->container->get(PrintersRepository::class)->findOneBy(['isActive' => true]);

        $upd = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $id, [
            'inStock' => false, 'price' => '11.00',
            'translations' => [$this->languageId('en_EN') => ['name' => 'Burger EN', 'description' => 'Beef']],
            'optionGroups' => [['title' => 'Cooked', 'isRequired' => true, 'maxChoices' => 1, 'choices' => [['name' => 'Medium', 'price' => 0], ['name' => 'Well', 'price' => 0]]]],
            'printerIds' => $printer ? [$printer->getId()] : [],
        ], ['id' => (string) $id]);
        $this->assertSame(200, $upd->getStatusCode(), (string) $upd->getBody());
        $data = $this->json($upd)['item'];
        $this->assertFalse($data['inStock']);
        $this->assertEquals(11.0, $data['price']);
        $this->assertSame('Burger el', $data['translations'][$this->languageId('el_GR')]['name'], 'omitted language untouched');
        $this->assertSame('Beef', $data['translations'][$this->languageId('en_EN')]['description']);
        $this->assertSame(['Cooked'], array_column($data['optionGroups'], 'title'));
        $this->assertSame($printer ? [$printer->getId()] : [], $data['printerIds']);
        $this->em->clear();
        $reloaded = $this->em->find(MenuItem::class, $id);
        $this->assertSame(['Loose'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getUngroupedExtras()), 'ungrouped extra survives group replacement');
        $this->assertCount(3, $reloaded->getExtras());

        $move = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $id, ['sectionId' => $other->getId()], ['id' => (string) $id]);
        $this->assertSame(200, $move->getStatusCode());
        $this->assertSame($other->getId(), $this->json($move)['item']['sectionId']);
        $this->assertSame(1, $this->json($move)['item']['position']);

        $cross = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $id, ['sectionId' => $foreign->getId()], ['id' => (string) $id]);
        $this->assertSame(422, $cross->getStatusCode(), 'cannot move to another menu');
        $this->assertSame(404, $this->call(UpdateItem::class, 'PUT', '/admin/api/items/999999', ['price' => 1], ['id' => '999999'])->getStatusCode());
    }

    public function test_delete_and_delete_conflict_when_ordered(): void
    {
        [, $section] = $this->sectionWithDefault();
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Gone');
        $this->em->flush();
        $id = $item->getId();
        $this->assertSame(204, $this->call(DeleteItem::class, 'DELETE', '/admin/api/items/' . $id, null, ['id' => (string) $id])->getStatusCode());
        $this->em->clear();
        $this->assertNull($this->em->find(MenuItem::class, $id));

        $entry = $this->container->get(OrderEntriesRepository::class)->findOneBy([]);
        if ($entry === null) {
            $this->markTestSkipped('Need an order entry.');
        }
        $orderedId = $entry->getMenuItem()->getId();
        $conflict = $this->call(DeleteItem::class, 'DELETE', '/admin/api/items/' . $orderedId, null, ['id' => (string) $orderedId]);
        $this->assertSame(409, $conflict->getStatusCode());
        $this->assertStringContainsString('αρχειοθετήστε', $this->json($conflict)['error']['message']);
    }

    public function test_copy_and_bulk_stock(): void
    {
        [$menu, $section] = $this->sectionWithDefault();
        $a = MenuEntitiesTest::makeItem($this->em, $section, 'A', 1.0, 1);
        $b = MenuEntitiesTest::makeItem($this->em, $section, 'B', 2.0, 2);
        $target = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $this->em->flush();

        $copy = $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$a->getId(), $b->getId()], 'targetMenuIds' => [$target->getId()], 'overwrite' => true]);
        $this->assertSame(200, $copy->getStatusCode(), (string) $copy->getBody());
        $this->assertSame(['copied' => 2, 'skipped' => 0], $this->json($copy));

        $stock = $this->call(BulkStock::class, 'PUT', '/admin/api/items/stock', ['ids' => [$a->getId(), $b->getId()], 'inStock' => false]);
        $this->assertSame(204, $stock->getStatusCode());
        $this->em->clear();
        $this->assertFalse($this->em->find(MenuItem::class, $a->getId())->getInStock());
        $this->assertFalse($this->em->find(MenuItem::class, $b->getId())->getInStock());

        $this->assertSame(400, $this->call(BulkStock::class, 'PUT', '/admin/api/items/stock', ['ids' => 'x', 'inStock' => true])->getStatusCode());
        $this->assertSame(422, $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$a->getId()], 'targetMenuIds' => [$menu->getId()]])->getStatusCode(), 'same menu rejected');
    }

    public function test_validation_errors_come_back_together_before_any_mutation(): void
    {
        [, $section] = $this->sectionWithDefault();
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Keep', 10.0, 1);
        $this->em->flush();
        $id = $item->getId();
        $sectionId = $section->getId();

        $bad = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $id, ['price' => -1, 'printerIds' => [999999], 'sectionId' => 999999], ['id' => (string) $id]);
        $this->assertSame(422, $bad->getStatusCode(), (string) $bad->getBody());
        $fields = $this->json($bad)['error']['fields'];
        $this->assertArrayHasKey('price', $fields);
        $this->assertArrayHasKey('printerIds', $fields);
        $this->assertArrayHasKey('sectionId', $fields);
        $this->em->clear();
        $reloaded = $this->em->find(MenuItem::class, $id);
        $this->assertSame(10.0, $reloaded->getPrice());
        $this->assertSame($sectionId, $reloaded->getMenuSection()->getId());

        $before = count($this->em->find(\Domain\Entities\MenuSection::class, $sectionId)->getMenuItems());
        $this->em->clear();
        $create = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $sectionId . '/items', [
            'translations' => [$this->languageId('el_GR') => ['name' => 'X']], 'price' => 1, 'printerIds' => [999999],
        ], ['id' => (string) $sectionId]);
        $this->assertSame(422, $create->getStatusCode(), (string) $create->getBody());
        $this->assertArrayHasKey('printerIds', $this->json($create)['error']['fields']);
        $this->em->clear();
        $this->assertCount($before, $this->em->find(\Domain\Entities\MenuSection::class, $sectionId)->getMenuItems());
    }

    public function test_copy_rejections_and_skip_path(): void
    {
        [, $sectionA] = $this->sectionWithDefault();
        [, $sectionB] = $this->sectionWithDefault();
        $a = MenuEntitiesTest::makeItem($this->em, $sectionA, 'A');
        $b = MenuEntitiesTest::makeItem($this->em, $sectionB, 'B');
        $target = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $this->em->flush();
        $aId = $a->getId();
        $bId = $b->getId();
        $targetId = $target->getId();

        $mixed = $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$aId, $bId], 'targetMenuIds' => [$targetId]]);
        $this->assertSame(422, $mixed->getStatusCode());
        $this->assertArrayHasKey('ids', $this->json($mixed)['error']['fields']);

        $unknownItem = $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$aId, 999999], 'targetMenuIds' => [$targetId]]);
        $this->assertSame(404, $unknownItem->getStatusCode());

        $unknownTarget = $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$aId], 'targetMenuIds' => [999999]]);
        $this->assertSame(422, $unknownTarget->getStatusCode());
        $this->assertArrayHasKey('targetMenuIds', $this->json($unknownTarget)['error']['fields']);

        $first = $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$aId], 'targetMenuIds' => [$targetId], 'overwrite' => false]);
        $this->assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $this->assertSame(['copied' => 1, 'skipped' => 0], $this->json($first));
        $second = $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$aId], 'targetMenuIds' => [$targetId], 'overwrite' => false]);
        $this->assertSame(['copied' => 0, 'skipped' => 1], $this->json($second));
    }

    public function test_copy_skips_inactive_items(): void
    {
        [, $section] = $this->sectionWithDefault();
        $active = MenuEntitiesTest::makeItem($this->em, $section, 'Active', 1.0, 1);
        $inactive = MenuEntitiesTest::makeItem($this->em, $section, 'Inactive', 2.0, 2);
        $inactive->setIsActive(false);
        $target = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $this->em->flush();
        $targetId = $target->getId();

        $copy = $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$active->getId(), $inactive->getId()], 'targetMenuIds' => [$targetId]]);
        $this->assertSame(200, $copy->getStatusCode(), (string) $copy->getBody());
        $this->assertSame(['copied' => 1, 'skipped' => 1], $this->json($copy));
        $this->em->clear();
        $count = 0;
        foreach ($this->em->find(\Domain\Entities\Menu::class, $targetId)->getMenuSections() as $s) {
            $count += count($s->getMenuItems());
        }
        $this->assertSame(1, $count);

        $onlyInactive = $this->call(CopyItems::class, 'POST', '/admin/api/items/copy', ['ids' => [$inactive->getId()], 'targetMenuIds' => [$targetId]]);
        $this->assertSame(['copied' => 0, 'skipped' => 1], $this->json($onlyInactive));
    }

    /**
     * The reason this sub-project re-keyed the Menus payload: pt_PT and pt_BR are one two-letter code and two rows.
     * Keyed by code, the second column overwrote the first; keyed by the language's id, each keeps its own name.
     */
    public function test_two_locales_sharing_an_iso_code_keep_separate_names(): void
    {
        [, $section] = $this->sectionWithDefault();
        $suffix = bin2hex(random_bytes(3));
        $pt = LanguageEntitiesTest::makeLanguage($this->em, 'pt_PT', 'Portugues PT ' . $suffix, true, 8);
        $br = LanguageEntitiesTest::makeLanguage($this->em, 'pt_BR', 'Portugues BR ' . $suffix, true, 9);
        $this->em->flush();
        $this->assertSame($pt->getIsoCode(), $br->getIsoCode(), 'the premise: one two-letter code, two rows');

        $create = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $section->getId() . '/items', [
            'translations' => [
                $this->defaultLanguageId() => ['name' => 'Ψωμί'],
                $pt->getId() => ['name' => 'Pao PT'],
                $br->getId() => ['name' => 'Pao BR'],
            ],
            'price' => 1.5,
        ], ['id' => (string) $section->getId()]);
        $this->assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $item = $this->json($create)['item'];
        $this->assertSame('Pao PT', $item['translations'][$pt->getId()]['name']);
        $this->assertSame('Pao BR', $item['translations'][$br->getId()]['name']);

        $upd = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $item['id'], [
            'translations' => [$br->getId() => ['name' => 'Paozinho']],
        ], ['id' => (string) $item['id']]);
        $this->assertSame(200, $upd->getStatusCode(), (string) $upd->getBody());
        $data = $this->json($upd)['item'];
        $this->assertSame('Paozinho', $data['translations'][$br->getId()]['name']);
        $this->assertSame('Pao PT', $data['translations'][$pt->getId()]['name'], 'the sibling dialect is untouched');
        $this->assertSame('Ψωμί', $data['translations'][$this->defaultLanguageId()]['name']);
    }
}
