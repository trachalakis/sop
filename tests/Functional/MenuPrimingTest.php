<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Serializers\MenuSerializer;
use Doctrine\ORM\PersistentCollection;
use Domain\Entities\Extra;
use Domain\Entities\Menu;
use Domain\Entities\OptionGroup;
use Domain\Repositories\LanguagesRepository;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\PrintersRepository;
use Tests\Support\DatabaseTestCase;

final class MenuPrimingTest extends DatabaseTestCase
{
    public function test_prime_initialises_every_collection_and_keeps_output_identical(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $printers = $this->container->get(PrintersRepository::class)->findBy(['isActive' => true]);
        for ($s = 1; $s <= 2; $s++) {
            $section = MenuEntitiesTest::makeSection($this->em, $menu, 'S' . $s, $s);
            if ($printers !== []) {
                $section->setPrinters(new \Doctrine\Common\Collections\ArrayCollection([$printers[0]]));
            }
            $default = new OptionGroup();
            $default->setTitle('D' . $s);
            $default->addChoice(new Extra('dc', 0.0, null, null));
            $section->addOptionGroup($default);
            for ($i = 1; $i <= 3; $i++) {
                $item = MenuEntitiesTest::makeItem($this->em, $section, 'I' . $s . $i, 1.0, $i);
                $group = new OptionGroup();
                $group->setTitle('G');
                $choice = new Extra('c', 0.5, $item, null);
                $group->addChoice($choice);
                $item->addOptionGroup($group);
                $item->addExtra($choice);
                if ($i === 3) {
                    $item->setIsActive(false);
                }
            }
        }
        $this->em->flush();
        $id = $menu->getId();
        $languages = $this->container->get(LanguagesRepository::class)->findBy(['isActive' => true]);

        $this->em->clear();
        $unprimed = MenuSerializer::detail($this->em->find(Menu::class, $id), $languages);

        $this->em->clear();
        $menu = $this->em->find(Menu::class, $id);
        $this->container->get(MenuSectionsRepository::class)->primeForMenu($menu);
        foreach ($menu->getMenuSections() as $section) {
            $this->assertInitialised($section->getTranslations());
            $this->assertInitialised($section->getPrinters());
            $this->assertInitialised($section->getOptionGroups());
            $this->assertInitialised($section->getMenuItems());
            foreach ($section->getMenuItems() as $item) {
                $this->assertInitialised($item->getTranslations());
                $this->assertInitialised($item->getPrinters());
                $this->assertInitialised($item->getOptionGroups());
                foreach ($item->getOptionGroups() as $group) {
                    $this->assertInitialised($group->getChoices());
                }
            }
        }
        $this->assertSame($unprimed, MenuSerializer::detail($menu, $languages));
    }

    public function test_counts_by_menu_and_summary_with_counts(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'C');
        MenuEntitiesTest::makeItem($this->em, $section, 'a');
        MenuEntitiesTest::makeItem($this->em, $section, 'b')->setIsActive(false);
        MenuEntitiesTest::makeSection($this->em, $menu, 'Empty', 2);
        $this->em->flush();

        $counts = $this->container->get(MenusRepository::class)->countsByMenu();
        $this->assertSame(['sections' => 2, 'items' => 2], $counts[$menu->getId()], 'items is every item, active or not');

        $summary = MenuSerializer::summary($menu, $counts[$menu->getId()]);
        $this->assertSame(2, $summary['sectionCount']);
        $this->assertSame(2, $summary['itemCount']);
        $this->assertArrayNotHasKey('archivedCount', $summary);
        $this->assertSame(MenuSerializer::summary($menu), $summary, 'the fallback computation agrees');
    }

    private function assertInitialised(mixed $collection): void
    {
        $this->assertInstanceOf(PersistentCollection::class, $collection);
        $this->assertTrue($collection->isInitialized());
    }
}
