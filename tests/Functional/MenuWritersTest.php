<?php

declare(strict_types=1);

namespace Tests\Functional;

use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\OptionGroup;
use Domain\Repositories\LanguagesRepository;
use Domain\Services\CloneMenuItem;
use Domain\Services\CloneMenuSection;
use Domain\Services\OptionGroupWriter;
use Domain\Services\TranslationWriter;
use Tests\Support\DatabaseTestCase;

final class MenuWritersTest extends DatabaseTestCase
{
    private function languages(): array
    {
        return $this->container->get(LanguagesRepository::class)->findBy(['isActive' => true]);
    }

    private function itemWithGroupAndLoose(): MenuItem
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'W');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Item');
        $group = new OptionGroup();
        $group->setTitle('Old');
        $group->setPosition(1);
        $c = new Extra('Old choice', 0.0, $item, null);
        $group->addChoice($c);
        $item->addOptionGroup($group);
        $item->addExtra($c);
        $item->addExtra(new Extra('Loose', 1.0, $item, null));
        $this->em->flush();
        return $item;
    }

    public function test_replace_on_item_keeps_ungrouped_extras_and_in_memory_collection(): void
    {
        $item = $this->itemWithGroupAndLoose();
        (new OptionGroupWriter())->replaceOnItem($item, [
            ['title' => 'Size', 'isRequired' => true, 'maxChoices' => 1, 'choices' => [['name' => 'S', 'price' => 0.0], ['name' => 'L', 'price' => 1.0]]],
        ]);
        $this->em->flush();

        $names = array_map(fn(Extra $e) => $e->getName(), $item->getExtras()->toArray());
        sort($names);
        $this->assertSame(['L', 'Loose', 'S'], $names, 'in-memory extras updated within the request');

        $id = $item->getId();
        $this->em->clear();
        $reloaded = $this->em->find(MenuItem::class, $id);
        $this->assertCount(1, $reloaded->getOptionGroups());
        $this->assertSame('Size', $reloaded->getOptionGroups()->first()->getTitle());
        $this->assertSame(['S', 'L'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getOptionGroups()->first()->getChoices()->toArray()));
        $this->assertSame(['Loose'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getUngroupedExtras()));
        $this->assertCount(3, $reloaded->getExtras());
        $this->assertSame($reloaded, $reloaded->getOptionGroups()->first()->getChoices()->first()->getMenuItem());
    }

    public function test_translation_writer_omits_untouched_and_deletes_emptied(): void
    {
        $item = $this->itemWithGroupAndLoose();
        $languages = $this->languages();
        (new TranslationWriter())->applyToItem($item, [$this->languageId('el_GR') => ['name' => 'Νέο', 'description' => 'Περ.']], $languages);
        $this->em->flush();
        $this->assertSame('Νέο', $item->getTranslation('el')->getName());
        $this->assertSame('Περ.', $item->getTranslation('el')->getDescription());
        $this->assertSame('Item en', $item->getTranslation('en')->getName(), 'omitted language untouched');

        (new TranslationWriter())->applyToItem($item, [$this->languageId('en_EN') => ['name' => '', 'description' => null]], $languages);
        $this->em->flush();
        $id = $item->getId();
        $this->em->clear();
        $reloaded = $this->em->find(MenuItem::class, $id);
        $this->assertNull($reloaded->getTranslation('en'), 'emptied language row deleted');
        $this->assertSame('Νέο', $reloaded->getTranslation('el')->getName());
    }

    public function test_clone_item_copies_groups_description_stock_without_duplicating_extras(): void
    {
        $item = $this->itemWithGroupAndLoose();
        $item->getTranslation('el')->setDescription('Δ');
        $item->setInStock(false);
        $this->em->flush();

        $clone = (new CloneMenuItem())($item);
        $clone->setMenuSection($item->getMenuSection());
        $this->em->persist($clone);
        $this->em->flush();
        $cloneId = $clone->getId();
        $this->em->clear();

        $reloaded = $this->em->find(MenuItem::class, $cloneId);
        $this->assertFalse($reloaded->getInStock());
        $this->assertSame('Δ', $reloaded->getTranslation('el')->getDescription());
        $this->assertCount(2, $reloaded->getExtras(), 'one grouped + one loose, nothing duplicated');
        $this->assertCount(1, $reloaded->getOptionGroups());
        $this->assertSame(['Old choice'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getOptionGroups()->first()->getChoices()->toArray()));
        $this->assertSame(['Loose'], array_map(fn(Extra $e) => $e->getName(), $reloaded->getUngroupedExtras()));
    }

    public function test_clone_section_copies_printers_and_defaults_and_can_skip_items(): void
    {
        $item = $this->itemWithGroupAndLoose();
        $section = $item->getMenuSection();
        $printers = $this->container->get(\Domain\Repositories\PrintersRepository::class)->findBy(['isActive' => true]);
        $section->setPrinters(new \Doctrine\Common\Collections\ArrayCollection(array_slice($printers, 0, 1)));
        $default = new OptionGroup();
        $default->setTitle('Default');
        $default->setPosition(1);
        $default->addChoice(new Extra('D', 0.0, null, null));
        $section->addOptionGroup($default);
        $this->em->flush();

        $target = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $clone = (new CloneMenuSection(new CloneMenuItem()))($section, $target, false);
        $this->em->persist($clone);
        $this->em->flush();

        $this->assertCount(0, $clone->getMenuItems());
        $this->assertCount(count(array_slice($printers, 0, 1)), $clone->getPrinters());
        $this->assertSame('Default', $clone->getOptionGroups()->first()->getTitle());
        $this->assertNull($clone->getOptionGroups()->first()->getChoices()->first()->getMenuSection(), 'template choices stay unowned');

        $withItems = (new CloneMenuSection(new CloneMenuItem()))($section, $target, true);
        $this->assertCount(1, $withItems->getMenuItems());
    }
}
