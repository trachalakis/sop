<?php

declare(strict_types=1);

namespace Tests\Functional;

use Domain\Entities\Extra;
use Domain\Entities\Language;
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
        // The copy matches on the DEFAULT language's name, so that is the one given a case/whitespace variant,
        // and the names that must not decide a match go to an active language that is not the default.
        $default = $this->defaultLanguageIso();
        $other = $this->otherLanguageIso();
        $targetSection->getTranslation($default)->setName('  grill ' . strtoupper($default) . ' ');
        $existing = MenuEntitiesTest::makeItem($this->em, $targetSection, 'Burger', 99.0, 1);
        $existing->setInStock(false);
        $existing->getTranslation($other)->setName('Old ' . strtoupper($other));
        $stale = new OptionGroup();
        $stale->setTitle('Stale');
        $stale->setPosition(1);
        $staleChoice = new Extra('Old extra', 1.0, $existing, null);
        $stale->addChoice($staleChoice);
        $existing->addOptionGroup($stale);
        $existing->addExtra($staleChoice);
        $burger->getTranslation($other)->setName('Burger ' . strtoupper($other));
        $burger->getTranslation($other)->setDescription('Beef');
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
        $this->assertCount(1, $overwritten->getOptionGroups());
        $this->assertSame('Side', $overwritten->getOptionGroups()->first()->getTitle());
        $this->assertCount(1, $overwritten->getExtras(), 'stale extra removed');
        $this->assertSame('Fries', $overwritten->getExtras()->first()->getName());
        $this->assertSame('Burger ' . strtoupper($other), $overwritten->getTranslation($other)->getName());
        $this->assertSame('Beef', $overwritten->getTranslation($other)->getDescription());
        $this->assertTrue($overwritten->getInStock());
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
        $this->assertSame('Grill ' . $this->defaultLanguageIso(), $created->getTranslation($this->defaultLanguageIso())->getName());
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

    public function test_copy_item_to_two_targets_creates_independent_clones(): void
    {
        [$menu, $section, $burger] = $this->sourceMenu();
        $t1 = MenuEntitiesTest::makeMenu($this->em, 'tgt1 ' . bin2hex(random_bytes(3)));
        $t2 = MenuEntitiesTest::makeMenu($this->em, 'tgt2 ' . bin2hex(random_bytes(3)));
        $this->em->flush();
        $sourceCount = $section->getMenuItems()->count();

        $r = $this->copy->copyItems([$burger], [$t1, $t2], false);
        $this->em->flush();
        $this->assertSame(['copied' => 2, 'skipped' => 0], $r);

        $ids = [];
        foreach ([$t1, $t2] as $t) {
            $this->assertCount(1, $t->getMenuSections());
            $s = $t->getMenuSections()->first();
            $this->assertNotSame($section, $s);
            $this->assertCount(1, $s->getMenuItems());
            $ids[] = $s->getMenuItems()->first()->getId();
        }
        $this->assertNotSame($ids[0], $ids[1]);
        $this->assertNotSame($burger->getId(), $ids[0]);
        $this->assertCount($sourceCount, $section->getMenuItems(), 'source section unchanged');
    }

    /** The copy map is keyed by language id, so two locales sharing a two-letter code survive an overwrite. */
    public function test_overwrite_copies_every_language_row_by_id(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $pt = LanguageEntitiesTest::makeLanguage($this->em, 'pt_PT', 'Portugues PT ' . $suffix, true, 8);
        $br = LanguageEntitiesTest::makeLanguage($this->em, 'pt_BR', 'Portugues BR ' . $suffix, true, 9);
        $this->em->flush();

        // Both languages are active, so the factory already gave the item a row for each: name them apart.
        [, , $burger] = $this->sourceMenu();
        $burger->getTranslationFor($pt)->setName('Hamburguer PT');
        $burger->getTranslationFor($br)->setName('Hamburguer BR');
        $target = MenuEntitiesTest::makeMenu($this->em, 'tgt ' . $suffix);
        $targetSection = MenuEntitiesTest::makeSection($this->em, $target, 'Grill');
        $existing = MenuEntitiesTest::makeItem($this->em, $targetSection, 'Burger', 99.0, 1);
        $this->em->flush();
        $existingId = $existing->getId();

        $this->assertSame(['copied' => 1, 'skipped' => 0], $this->copy->copyItems([$burger], [$target], true));
        $this->em->flush();
        $this->em->clear();

        $overwritten = $this->em->find(MenuItem::class, $existingId);
        $this->assertSame('Hamburguer PT', $overwritten->getTranslationFor($this->em->find(Language::class, $pt->getId()))->getName());
        $this->assertSame('Hamburguer BR', $overwritten->getTranslationFor($this->em->find(Language::class, $br->getId()))->getName());
    }

}
