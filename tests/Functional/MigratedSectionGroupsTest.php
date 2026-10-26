<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Items\CreateItem;
use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\OptionGroup;
use Tests\Support\ApiTestCase;

/** Regression guard for the data shape convert_section_extras_to_item_groups.php removes. */
final class MigratedSectionGroupsTest extends ApiTestCase
{
    private function sharedCount(MenuItem $item): int
    {
        return count(array_filter($item->getAllExtras(), fn(Extra $e) => $e->getName() === 'Shared'));
    }

    private function createItem(int $sectionId, string $name): MenuItem
    {
        $response = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $sectionId . '/items', [
            'translations' => [$this->languageId('el_GR') => ['name' => $name]], 'price' => 1,
        ], ['id' => (string) $sectionId]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        return $this->em->find(MenuItem::class, $this->json($response)['item']['id']);
    }

    public function test_section_wide_extra_is_double_counted_until_detached(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        MenuEntitiesTest::makeItem($this->em, $section, 'One', 1.0, 1);
        MenuEntitiesTest::makeItem($this->em, $section, 'Two', 1.0, 2);

        // Pre-migration shape: the template choice is also a section extra.
        $group = new OptionGroup();
        $group->setTitle('Έξτρα');
        $group->setPosition(1);
        $shared = new Extra('Shared', 1.0, null, $section);
        $section->getExtras()->add($shared);
        $group->addChoice($shared);
        $section->addOptionGroup($group);
        $this->em->flush();

        $before = $this->createItem($section->getId(), 'Before');
        $this->assertSame(2, $this->sharedCount($before), 'section extra plus the cloned item extra');

        // What the migration does to the section group's choices.
        $shared->setMenuSection(null);
        $section->getExtras()->removeElement($shared);
        $this->em->flush();

        $after = $this->createItem($section->getId(), 'After');
        $this->assertSame(1, $this->sharedCount($after));
    }
}
