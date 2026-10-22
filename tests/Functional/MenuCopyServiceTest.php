<?php

declare(strict_types=1);

namespace Tests\Functional;

use Domain\Entities\Extra;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\OptionGroup;
use Domain\Services\MenuCopyService;
use Tests\Support\DatabaseTestCase;

final class MenuCopyServiceTest extends DatabaseTestCase
{
    private MenuCopyService $copy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->copy = $this->container->get(MenuCopyService::class);
    }

    private function sourceMenu(): array
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, 'src ' . bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');   // names "Grill el" / "Grill en"
        $burger = MenuEntitiesTest::makeItem($this->em, $section, 'Burger', 10.0, 1);
        $group = new OptionGroup();
        $group->setTitle('Side');
        $group->setPosition(1);
        $c = new Extra('Fries', 0.0, $burger, null);
        $group->addChoice($c);
        $burger->addOptionGroup($group);
        $burger->addExtra($c);
        $steak = MenuEntitiesTest::makeItem($this->em, $section, 'Steak', 20.0, 2);
        $archived = MenuEntitiesTest::makeItem($this->em, $section, 'Old', 1.0, 3);
        $archived->setIsArchived(true);
        $this->em->flush();
        return [$menu, $section, $burger, $steak];
    }

    public function test_copy_items_matches_section_by_name_and_respects_overwrite(): void
    {
        [$menu, $section, $burger, $steak] = $this->sourceMenu();
        $target = MenuEntitiesTest::makeMenu($this->em, 'tgt ' . bin2hex(random_bytes(3)));
        $targetSection = MenuEntitiesTest::makeSection($this->em, $target, 'Grill');
        $targetSection->getTranslation('el')->setName('  grill EL ');   // case/whitespace-insensitive match
        $existing = MenuEntitiesTest::makeItem($this->em, $targetSection, 'Burger', 99.0, 1);
        $this->em->flush();
        $existingId = $existing->getId();

        $r = $this->copy->copyItems([$burger, $steak], [$target], false);
        $this->em->flush();
        $this->assertSame(['copied' => 1, 'skipped' => 1], $r);
        $this->assertCount(2, $targetSection->getMenuItems());
        $this->assertSame(99.0, $this->em->find(MenuItem::class, $existingId)->getPrice(), 'skipped item untouched');

        $r = $this->copy->copyItems([$burger], [$target], true);
        $this->em->flush();
        $this->em->clear();
        $this->assertSame(['copied' => 1, 'skipped' => 0], $r);
        $overwritten = $this->em->find(MenuItem::class, $existingId);
        $this->assertSame(10.0, $overwritten->getPrice(), 'overwritten in place');
        $this->assertSame('Side', $overwritten->getOptionGroups()->first()->getTitle());
        $this->assertCount(2, $this->em->find(Menu::class, $target->getId())->getMenuSections()->first()->getMenuItems(), 'no duplicate created');
    }

    public function test_copy_section_creates_missing_section_and_skips_archived(): void
    {
        [$menu, $section] = $this->sourceMenu();
        $target = MenuEntitiesTest::makeMenu($this->em, 'tgt ' . bin2hex(random_bytes(3)));
        $this->em->flush();

        $r = $this->copy->copySection($section, [$target], false);
        $this->em->flush();
        $this->em->clear();

        $this->assertSame(['copied' => 2, 'skipped' => 0], $r);
        $target = $this->em->find(Menu::class, $target->getId());
        $this->assertCount(1, $target->getMenuSections());
        $created = $target->getMenuSections()->first();
        $this->assertSame('Grill el', $created->getTranslation('el')->getName());
        $this->assertCount(2, $created->getMenuItems(), 'archived item not copied');
    }

    public function test_copy_menu_clones_all_sections_with_non_archived_items(): void
    {
        [$menu] = $this->sourceMenu();
        $second = MenuEntitiesTest::makeSection($this->em, $menu, 'Drinks', 2);
        $second->setIsActive(false);
        MenuEntitiesTest::makeItem($this->em, $second, 'Cola', 2.0, 1);
        $target = MenuEntitiesTest::makeMenu($this->em, 'tgt ' . bin2hex(random_bytes(3)));
        $this->em->flush();

        $this->copy->copyMenu($menu, $target);
        $this->em->flush();
        $this->em->clear();

        $target = $this->em->find(Menu::class, $target->getId());
        $this->assertCount(2, $target->getMenuSections(), 'inactive sections are copied too');
        $counts = array_map(fn($s) => $s->getMenuItems()->count(), $target->getMenuSections()->toArray());
        sort($counts);
        $this->assertSame([1, 2], $counts);
    }
}
