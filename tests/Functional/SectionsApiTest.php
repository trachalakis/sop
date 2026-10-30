<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Sections\ApplyDefaultGroups;
use Application\Actions\Admin\Api\Sections\CopySection;
use Application\Actions\Admin\Api\Sections\CreateSection;
use Application\Actions\Admin\Api\Sections\DeleteSection;
use Application\Actions\Admin\Api\Sections\SectionWriter;
use Application\Actions\Admin\Api\Sections\SortItems;
use Application\Actions\Admin\Api\Sections\UpdateSection;
use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\OptionGroup;
use Tests\Support\ApiTestCase;

final class SectionsApiTest extends ApiTestCase
{
    /**
     * Printers left this editor with ruling 14 of the Printers page (spec 2026-10-30 1.5): a category's routing is
     * per item, three-state, and owned by CategoryRouting, so the drawer shows it read-only and this API refuses
     * `printerIds` instead of accepting a field it cannot honour. CategoryRoutingTest owns that behaviour; what is
     * left here is that a section save carries translations and groups.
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

        $bad = $this->call(UpdateSection::class, 'PUT', '/admin/api/sections/' . $section['id'], ['translations' => [$default => ['name' => '']], 'printerIds' => [999999]], ['id' => (string) $section['id']]);
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($bad)['error']['fields']);
        $this->assertSame(SectionWriter::ROUTING_MOVED, $this->json($bad)['error']['fields']['printerIds'], 'routing moved to the Printers page');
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
