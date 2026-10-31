<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\Extra;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuItemTranslation;
use Domain\Entities\MenuSection;
use Domain\Entities\MenuSectionTranslation;
use Domain\Entities\OptionGroup;
use Domain\Enums\MenuType;
use Domain\Enums\PriceUnit;
use Domain\Repositories\LanguagesRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\DefaultLanguage;
use Tests\Support\DatabaseTestCase;

final class MenuEntitiesTest extends DatabaseTestCase
{
    public static function makeMenu(\Doctrine\ORM\EntityManager $em, string $suffix): Menu
    {
        $menu = new Menu();
        $menu->setName('Test menu ' . $suffix);
        $menu->setMenuType(MenuType::ALaCarte);
        $menu->setIsActive(true);
        $menu->setCreatedAt(new DateTimeImmutable());
        $em->persist($menu);
        return $menu;
    }

    public static function makeSection(\Doctrine\ORM\EntityManager $em, Menu $menu, string $name, int $position = 1): MenuSection
    {
        $section = new MenuSection();
        $section->setMenu($menu);
        $menu->getMenuSections()->add($section);
        $section->setIsActive(true);
        $section->setPosition($position);
        $section->setCustomFields(null);
        // Ordered explicitly. Unordered, PostgreSQL returns these in HEAP order, which on this install puts the
        // DEFAULT language (`el_GR`, id 2 at ctid (0,7)) ahead of `en_EN` (id 1 at ctid (0,9)) -- so the first
        // translation a fixture creates happens to be the default one, and any test distinguishing "the default
        // language's name" from "the first translation" passes by accident. One UPDATE to that row, or a VACUUM
        // FULL, flips it.
        $languages = $em->getRepository(\Domain\Entities\Language::class)->findBy(['isActive' => true], ['position' => 'asc', 'id' => 'asc']);
        $translations = new ArrayCollection();
        foreach ($languages as $language) {
            $t = new MenuSectionTranslation();
            $t->setLanguage($language);
            $t->setMenuSection($section);
            $t->setName($name . ' ' . $language->getIsoCode());
            $translations[] = $t;
        }
        $section->setTranslations($translations);
        $em->persist($section);
        return $section;
    }

    public static function makeItem(\Doctrine\ORM\EntityManager $em, MenuSection $section, string $name, float $price = 5.0, int $position = 1): MenuItem
    {
        $item = new MenuItem();
        $item->setMenuSection($section);
        $section->getMenuItems()->add($item);
        $item->setPosition($position);
        $item->setPrice($price);
        $item->setPriceUnit(PriceUnit::item);
        $item->setIsActive(true);
        $item->setIsArchived(false);
        $item->setIsDrink(false);
        $item->setTrackAvailableQuantity(false);
        $item->setAvailableQuantity(null);
        $item->setCustomFields(null);
        $languages = $em->getRepository(\Domain\Entities\Language::class)->findBy(['isActive' => true], ['position' => 'asc', 'id' => 'asc']);
        $translations = new ArrayCollection();
        foreach ($languages as $language) {
            $t = new MenuItemTranslation();
            $t->setLanguage($language);
            $t->setMenuItem($item);
            $t->setName($name . ' ' . $language->getIsoCode());
            $translations[] = $t;
        }
        $item->setTranslations($translations);
        $em->persist($item);
        return $item;
    }

    private function unique(): string
    {
        return bin2hex(random_bytes(3));
    }

    public function test_item_persists_option_groups_choices_description_and_in_stock(): void
    {
        $menu = self::makeMenu($this->em, $this->unique());
        $section = self::makeSection($this->em, $menu, 'Grill');
        $item = self::makeItem($this->em, $section, 'Burger');
        $item->getTranslation('el')->setDescription('Με πατάτες');
        $item->setInStock(false);

        $group = new OptionGroup();
        $group->setTitle('Side');
        $group->setIsRequired(true);
        $group->setMaxChoices(1);
        $group->setPosition(1);
        $group->setMenuItem($item);
        $fries = new Extra('Fries', 0.0, $item, null);
        $fries->setPosition(1);
        $salad = new Extra('Salad', 1.5, $item, null);
        $salad->setPosition(2);
        $group->addChoice($fries);
        $group->addChoice($salad);
        $item->addOptionGroup($group);
        $item->addExtra($fries);
        $item->addExtra($salad);
        $loose = new Extra('Loose extra', 0.5, $item, null);
        $item->addExtra($loose);

        $this->em->flush();
        $id = $item->getId();
        $this->em->clear();

        $reloaded = $this->em->find(MenuItem::class, $id);
        $this->assertFalse($reloaded->getInStock());
        $this->assertSame('Με πατάτες', $reloaded->getTranslation('el')->getDescription());
        $this->assertCount(1, $reloaded->getOptionGroups());
        $g = $reloaded->getOptionGroups()->first();
        $this->assertSame('Side', $g->getTitle());
        $this->assertTrue($g->getIsRequired());
        $this->assertSame(['Fries', 'Salad'], array_map(fn(Extra $e) => $e->getName(), $g->getChoices()->toArray()));
        $this->assertSame($reloaded, $g->getOwner());
        $this->assertCount(3, $reloaded->getExtras(), 'grouped choices stay visible as extras');
        $this->assertSame(['Loose extra'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getUngroupedExtras()));
    }

    public function test_section_persists_printers_and_default_groups_and_items_follow_printers(): void
    {
        $menu = self::makeMenu($this->em, $this->unique());
        $section = self::makeSection($this->em, $menu, 'Bar');
        $printers = $this->container->get(PrintersRepository::class)->findBy(['isActive' => true]);
        if ($printers === []) {
            $this->markTestSkipped('Need at least one active printer.');
        }
        $section->setPrinters(new ArrayCollection([$printers[0]]));

        $group = new OptionGroup();
        $group->setTitle('Ice');
        $group->setIsRequired(false);
        $group->setMaxChoices(1);
        $group->setPosition(1);
        $group->setMenuSection($section);
        $choice = new Extra('No ice', 0.0, null, null);
        $group->addChoice($choice);
        $section->addOptionGroup($group);

        $item = self::makeItem($this->em, $section, 'Cola');
        $this->em->flush();
        $sectionId = $section->getId();
        $itemId = $item->getId();
        $this->em->clear();

        $section = $this->em->find(MenuSection::class, $sectionId);
        $this->assertSame([$printers[0]->getId()], array_map(fn($p) => $p->getId(), $section->getPrinters()->toArray()));
        $this->assertSame('Ice', $section->getOptionGroups()->first()->getTitle());
        $this->assertNull($section->getOptionGroups()->first()->getChoices()->first()->getMenuSection());

        $item = $this->em->find(MenuItem::class, $itemId);
        $this->assertTrue($item->getInStock(), 'defaults to in stock');
        $this->assertSame([$printers[0]->getId()], array_map(fn($p) => $p->getId(), $item->getEffectivePrinters()), 'follows the section');
        $item->setPrinters(new ArrayCollection(array_slice($printers, 0, 1)));
        $this->assertCount(1, $item->getEffectivePrinters());
    }

    public function test_default_language_comes_from_the_default_row(): void
    {
        // The flagged row, read independently in SQL - not the literal 'el'. Moving the default is what the
        // Languages page is for, and DefaultLanguageTest owns the resolution order for the rows it makes itself.
        $locale = $this->em->getConnection()->fetchOne('SELECT locale FROM languages WHERE is_default');
        $this->assertNotFalse($locale, 'premise: this install has a default marked');

        $this->assertSame(substr((string) $locale, 0, 2), $this->container->get(DefaultLanguage::class)->code());
    }
}
