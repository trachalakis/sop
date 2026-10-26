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
    private function gql(string $query): array
    {
        $result = GraphQL::executeQuery(new Schema(['query' => new AdminQueryType()]), $query, null, $this->container)->toArray();
        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        return $result['data'];
    }

    public function test_languages_are_the_active_ones_in_position_order_with_their_flags(): void
    {
        $suffix = bin2hex(random_bytes(3));
        // The table is the test's own: every migrated row goes inactive, so the answer is exactly the rows made here.
        $this->em->getConnection()->executeStatement('UPDATE languages SET is_active = false, is_default = false');
        $this->em->clear();
        $last = LanguageEntitiesTest::makeLanguage($this->em, 'zc_ZC', 'Cee ' . $suffix, true, 5);
        $off = LanguageEntitiesTest::makeLanguage($this->em, 'zb_ZB', 'Bee ' . $suffix, false, 1);
        $first = LanguageEntitiesTest::makeLanguage($this->em, 'za_ZA', 'Aye ' . $suffix, true, 2);
        $first->setIsDefault(true);
        $this->em->flush();
        $this->em->clear();

        $languages = $this->gql('{ languages { id name locale isoCode isActive isDefault position } }')['languages'];

        $this->assertSame(
            [
                ['id' => (string) $first->getId(), 'name' => 'Aye ' . $suffix, 'locale' => 'za_ZA', 'isoCode' => 'za', 'isActive' => true, 'isDefault' => true, 'position' => 2],
                ['id' => (string) $last->getId(), 'name' => 'Cee ' . $suffix, 'locale' => 'zc_ZC', 'isoCode' => 'zc', 'isActive' => true, 'isDefault' => false, 'position' => 5],
            ],
            $languages,
            'inactive rows are left out and the rest follow position, not insertion order or name'
        );
        $this->assertNotContains((string) $off->getId(), array_column($languages, 'id'));
    }

    public function test_equal_positions_are_ordered_by_id_so_the_picker_never_shuffles(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $this->em->getConnection()->executeStatement('UPDATE languages SET is_active = false, is_default = false');
        $this->em->clear();
        $a = LanguageEntitiesTest::makeLanguage($this->em, 'zd_ZD', 'Dee ' . $suffix, true, 0);
        $b = LanguageEntitiesTest::makeLanguage($this->em, 'ze_ZE', 'Eee ' . $suffix, true, 0);
        $this->em->flush();
        $this->em->clear();

        $ids = array_column($this->gql('{ languages { id } }')['languages'], 'id');

        $this->assertSame([(string) $a->getId(), (string) $b->getId()], $ids);
    }

    public function test_a_translation_names_its_language_row_by_id_and_locale_and_keeps_the_two_letter_code(): void
    {
        $suffix = bin2hex(random_bytes(3));
        // Two rows with one two-letter code: only the id can tell them apart.
        $pt = LanguageEntitiesTest::makeLanguage($this->em, 'zq_AA', 'Zq A ' . $suffix, true, 90);
        $br = LanguageEntitiesTest::makeLanguage($this->em, 'zq_BB', 'Zq B ' . $suffix, true, 91);
        $this->em->flush(); // makeSection/makeItem translate into the active languages they find in the database
        $menu = MenuEntitiesTest::makeMenu($this->em, $suffix);
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'GQL');
        MenuEntitiesTest::makeItem($this->em, $section, 'Souvlaki');
        $this->em->flush();
        $this->em->clear();

        $data = $this->gql('{ menuSections(menu: "' . $menu->getName() . '") {
            translations { language languageId locale name }
            activeMenuItems { translations { language languageId locale name } } } }')['menuSections'][0];

        foreach ([$data['translations'], $data['activeMenuItems'][0]['translations']] as $translations) {
            $mine = array_values(array_filter($translations, fn($t) => $t['language'] === 'zq'));
            usort($mine, fn($x, $y) => $x['locale'] <=> $y['locale']);
            $this->assertSame(
                [['zq', (string) $pt->getId(), 'zq_AA'], ['zq', (string) $br->getId(), 'zq_BB']],
                array_map(fn($t) => [$t['language'], $t['languageId'], $t['locale']], $mine)
            );
        }
        // The ordering screens match `language` against a hard-coded 'el' or 'en'; that contract is unchanged.
        $codes = array_column($data['activeMenuItems'][0]['translations'], 'language');
        $this->assertContains('el', $codes);
        $this->assertContains('en', $codes);
    }
}
