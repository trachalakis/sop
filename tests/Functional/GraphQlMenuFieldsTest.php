<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\GraphQl\Types\AdminQueryType;
use Domain\Entities\Extra;
use Domain\Entities\OptionGroup;
use Domain\Repositories\PrintersRepository;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Tests\Support\DatabaseTestCase;

final class GraphQlMenuFieldsTest extends DatabaseTestCase
{
    public function test_menu_item_exposes_groups_in_stock_description_and_effective_printers(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'GQL');
        $printers = $this->container->get(PrintersRepository::class)->findBy(['isActive' => true]);
        if ($printers === []) {
            $this->markTestSkipped('Need an active printer.');
        }
        $section->setPrinters(new \Doctrine\Common\Collections\ArrayCollection([$printers[0]]));
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Souvlaki');
        $item->getTranslation('en')->setDescription('Pork, pita');
        $item->setInStock(false);
        $group = new OptionGroup();
        $group->setTitle('Sauce');
        $group->setMaxChoices(2);
        $group->setPosition(1);
        $choice = new Extra('Tzatziki', 0.5, $item, null);
        $group->addChoice($choice);
        $item->addOptionGroup($group);
        $item->addExtra($choice);
        $this->em->flush();
        // Reload from the database like a real request; the section's in-memory menuItems is not updated by makeItem.
        $this->em->clear();

        $query = '{ menuSections(menu: "' . $menu->getName() . '") { id printers { id } optionGroups { title }
            activeMenuItems { id inStock translations { language description } effectivePrinters { id }
              optionGroups { title isRequired maxChoices position choices { name price } } } } }';
        $result = GraphQL::executeQuery(new Schema(['query' => new AdminQueryType()]), $query, null, $this->container)->toArray();

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $sectionData = $result['data']['menuSections'][0];
        $this->assertSame([(string) $printers[0]->getId()], array_column($sectionData['printers'], 'id'));
        $itemData = $sectionData['activeMenuItems'][0];
        $this->assertFalse($itemData['inStock']);
        $this->assertSame([(string) $printers[0]->getId()], array_column($itemData['effectivePrinters'], 'id'));
        $en = array_values(array_filter($itemData['translations'], fn($t) => $t['language'] === 'en'))[0];
        $this->assertSame('Pork, pita', $en['description']);
        $this->assertSame([['title' => 'Sauce', 'isRequired' => false, 'maxChoices' => 2, 'position' => 1, 'choices' => [['name' => 'Tzatziki', 'price' => 0.5]]]], $itemData['optionGroups']);
    }
}
