<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Settings;

use Application\Actions\Admin\Api\Items\CreateItem;
use Application\Actions\Admin\Api\Items\UpdateItem;
use Application\Actions\Admin\Api\Menus\ListMenus;
use Application\Actions\Admin\Api\Settings\ListSettings;
use Application\Actions\Admin\Api\Settings\SaveSection;
use Application\Services\Settings\VatRates;
use Domain\Entities\MenuItem;
use Domain\Services\CloneMenuItem;
use Tests\Functional\MenuEntitiesTest;
use Tests\Support\ApiTestCase;

/**
 * The VAT rates (2026-12-16): `sections.vat` of `GET /admin/api/settings`, the whole-list
 * `PUT /admin/api/settings/vat`, and the rate a menu item names (`vatRateId` on the items API).
 */
final class VatRatesApiTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Whatever the dev database holds; the test's transaction is rolled back.
        $this->em->getConnection()->executeStatement('UPDATE menu_items SET vat_rate_id = NULL');
        $this->em->getConnection()->executeStatement('DELETE FROM vat_rates');
        $this->em->clear();
    }

    /** @return array{0: int, 1: array} */
    private function put(?array $body): array
    {
        $response = $this->call(SaveSection::class, 'PUT', '/admin/api/settings/vat', $body, ['section' => 'vat']);

        return [$response->getStatusCode(), $this->json($response)];
    }

    /** @return list<array{id: int, name: string, rate: float|int}> */
    private function listed(): array
    {
        return $this->json($this->call(ListSettings::class, 'GET', '/admin/api/settings'))['sections']['vat'];
    }

    /** @return list<array{id: int, name: string, rate: float|int}> the two rates most tests start from */
    private function seed(): array
    {
        [$status, $json] = $this->put([['name' => 'Φαγητό', 'rate' => 13], ['name' => 'Ποτά', 'rate' => 24]]);
        $this->assertSame(200, $status, json_encode($json));

        return $json['sections']['vat'];
    }

    private function item(): MenuItem
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');

        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Μπριζόλα', 12.5);
        $this->em->flush();

        return $item;
    }

    private function update(MenuItem $item, array $body): array
    {
        $response = $this->call(UpdateItem::class, 'PUT', '/admin/api/items/' . $item->getId(), $body, ['id' => (string) $item->getId()]);

        return [$response->getStatusCode(), $this->json($response)];
    }

    // ---------------------------------------------------------------- the list

    public function test_no_rates_reads_as_an_empty_list_beside_the_other_sections(): void
    {
        $sections = $this->json($this->call(ListSettings::class, 'GET', '/admin/api/settings'))['sections'];
        $this->assertSame([], $sections['vat']);
        $this->assertArrayHasKey('reservations', $sections);
    }

    public function test_a_save_stores_the_list_in_its_order_and_answers_the_settings_payload(): void
    {
        [$status, $json] = $this->put([
            ['name' => '  Φαγητό  ', 'rate' => 13],
            ['name' => 'Ποτά', 'rate' => '24'],
            ['name' => 'Νησιά', 'rate' => '9,5', 'junk' => true],
        ]);

        $this->assertSame(200, $status, json_encode($json));
        $this->assertArrayHasKey('reservations', $json['sections'], 'the answer is the whole settings payload');
        $vat = $json['sections']['vat'];
        $this->assertSame(['Φαγητό', 'Ποτά', 'Νησιά'], array_column($vat, 'name'));
        $this->assertEquals([13, 24, 9.5], array_column($vat, 'rate'));
        $this->assertSame(['id', 'name', 'rate'], array_keys($vat[0]));
        $this->assertSame($vat, $this->listed());
        $this->assertSame(
            [['Φαγητό', '13.00', 0], ['Ποτά', '24.00', 1], ['Νησιά', '9.50', 2]],
            array_map(
                fn(array $r) => [$r['name'], $r['rate'], (int) $r['position']],
                $this->em->getConnection()->fetchAllAssociative('SELECT name, rate, position FROM vat_rates ORDER BY position')
            )
        );
    }

    public function test_a_second_save_updates_by_id_adds_new_rows_removes_missing_ones_and_reorders(): void
    {
        [$food, $drinks] = $this->seed();

        [$status, $json] = $this->put([
            ['name' => 'Καφές', 'rate' => 13],
            ['id' => $drinks['id'], 'name' => 'Αλκοόλ', 'rate' => 24],
        ]);

        $this->assertSame(200, $status, json_encode($json));
        $vat = $json['sections']['vat'];
        $this->assertSame(['Καφές', 'Αλκοόλ'], array_column($vat, 'name'));
        $this->assertSame($drinks['id'], $vat[1]['id'], 'the stored row kept its id');
        $this->assertNotContains($food['id'], array_column($vat, 'id'), 'the row left out is gone');
        $this->assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM vat_rates'));
    }

    public function test_bad_rows_are_422_by_row_and_field_and_write_nothing(): void
    {
        $before = $this->seed();

        [$status, $json] = $this->put([
            ['id' => $before[0]['id'], 'name' => '', 'rate' => 13],
            ['name' => 'φαγητο', 'rate' => 101],
            ['name' => 'Φαγητο', 'rate' => -1],
            ['name' => str_repeat('α', 65), 'rate' => 'abc'],
            ['name' => 'Κλάσμα', 'rate' => 13.555],
            ['name' => 'Χωρίς'],
            ['id' => 999999999, 'name' => 'Άγνωστος', 'rate' => 5],
        ]);

        $this->assertSame(422, $status);
        $this->assertSame('validation', $json['error']['code']);
        $this->assertSame([
            '0.name' => 'required',
            '1.rate' => 'too_large',
            '2.name' => 'duplicate',
            '2.rate' => 'too_small',
            '3.name' => 'too_long',
            '3.rate' => 'invalid',
            '4.rate' => 'invalid',
            '5.rate' => 'required',
            '6.name' => 'invalid',
        ], $json['error']['fields']);
        $this->assertSame($before, $this->listed());
    }

    public function test_a_body_that_is_not_a_list_or_is_too_long_is_refused(): void
    {
        $this->seed();
        $before = $this->listed();

        // One rate sent as an object instead of a list of rates, and no body at all.
        foreach ([['name' => 'Φαγητό', 'rate' => 13], null] as $body) {
            [$status, $json] = $this->put($body);
            $this->assertSame(422, $status, json_encode($body));
            $this->assertSame(['list' => 'invalid'], $json['error']['fields']);
        }
        $many = array_map(fn(int $i) => ['name' => "R$i", 'rate' => 1], range(1, VatRates::MAX_ROWS + 1));
        [$status, $json] = $this->put($many);
        $this->assertSame(422, $status);
        $this->assertSame(['list' => 'too_many'], $json['error']['fields']);
        $this->assertSame($before, $this->listed());
    }

    public function test_an_empty_list_clears_the_rates_when_no_item_uses_them(): void
    {
        $this->seed();

        [$status, $json] = $this->put([]);

        $this->assertSame(200, $status);
        $this->assertSame([], $json['sections']['vat']);
    }

    // ---------------------------------------------------------------- menu items

    public function test_an_item_takes_one_of_the_rates_and_gives_it_back(): void
    {
        [$food, $drinks] = $this->seed();
        $item = $this->item();

        [$status, $json] = $this->update($item, []);
        $this->assertSame(200, $status);
        $this->assertNull($json['item']['vatRateId'], 'an item starts with no rate');

        [$status, $json] = $this->update($item, ['vatRateId' => $food['id']]);
        $this->assertSame(200, $status, json_encode($json));
        $this->assertSame($food['id'], $json['item']['vatRateId']);
        $this->assertSame($food['id'], (int) $this->em->getConnection()->fetchOne('SELECT vat_rate_id FROM menu_items WHERE id = ?', [$item->getId()]));

        // A body that does not carry the key leaves the rate alone; a string id is the same id.
        $this->assertSame($food['id'], $this->update($item, ['price' => 9])[1]['item']['vatRateId']);
        $this->assertSame($drinks['id'], $this->update($item, ['vatRateId' => (string) $drinks['id']])[1]['item']['vatRateId']);

        foreach ([null, ''] as $clear) {
            $this->update($item, ['vatRateId' => $food['id']]);
            [$status, $json] = $this->update($item, ['vatRateId' => $clear]);
            $this->assertSame(200, $status);
            $this->assertNull($json['item']['vatRateId']);
        }
    }

    public function test_an_unknown_or_garbled_rate_is_422_and_changes_nothing(): void
    {
        [$food] = $this->seed();
        $item = $this->item();
        $this->update($item, ['vatRateId' => $food['id']]);

        foreach ([999999999, 0, -3, 'abc', 1.5, [1], 3000000000] as $bad) {
            [$status, $json] = $this->update($item, ['vatRateId' => $bad, 'price' => 99]);
            $this->assertSame(422, $status, json_encode($bad));
            $this->assertSame('Άγνωστος συντελεστής ΦΠΑ', $json['error']['fields']['vatRateId'], json_encode($bad));
        }
        $this->em->clear();
        $fresh = $this->em->find(MenuItem::class, $item->getId());
        $this->assertSame($food['id'], $fresh->getVatRate()?->getId());
        $this->assertEqualsWithDelta(12.5, $fresh->getPrice(), 0.0001, 'nothing else was written either');
    }

    public function test_a_new_item_can_be_created_with_a_rate(): void
    {
        [, $drinks] = $this->seed();
        $section = $this->item()->getMenuSection();

        $create = $this->call(CreateItem::class, 'POST', '/admin/api/sections/' . $section->getId() . '/items', [
            'translations' => [$this->defaultLanguageId() => ['name' => 'Μπίρα']],
            'price' => 5, 'priceUnit' => 'item', 'vatRateId' => $drinks['id'],
        ], ['id' => (string) $section->getId()]);

        $this->assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $this->assertSame($drinks['id'], $this->json($create)['item']['vatRateId']);
    }

    public function test_a_rate_an_item_uses_cannot_be_removed_but_can_be_renamed_and_repriced(): void
    {
        [$food, $drinks] = $this->seed();
        $item = $this->item();
        $this->update($item, ['vatRateId' => $food['id']]);

        [$status, $json] = $this->put([['id' => $drinks['id'], 'name' => 'Ποτά', 'rate' => 24]]);
        $this->assertSame(409, $status);
        $this->assertSame('conflict', $json['error']['code']);
        $this->assertSame('Ο συντελεστής «Φαγητό» χρησιμοποιείται από 1 προϊόν — αλλάξτε τον συντελεστή τους πρώτα', $json['error']['message']);
        $this->assertCount(2, $this->listed(), 'nothing was removed');

        // Renaming or changing the percentage of a used rate is fine: the item follows it.
        [$status, $json] = $this->put([['id' => $food['id'], 'name' => 'Εστίαση', 'rate' => 17], ['id' => $drinks['id'], 'name' => 'Ποτά', 'rate' => 24]]);
        $this->assertSame(200, $status, json_encode($json));
        $this->em->clear();
        $rate = $this->em->find(MenuItem::class, $item->getId())->getVatRate();
        $this->assertSame(['Εστίαση', 17.0], [$rate->getName(), $rate->getRate()]);

        // Once no item names it, it goes.
        $this->update($this->em->find(MenuItem::class, $item->getId()), ['vatRateId' => null]);
        [$status] = $this->put([['id' => $drinks['id'], 'name' => 'Ποτά', 'rate' => 24]]);
        $this->assertSame(200, $status);
        $this->assertSame(['Ποτά'], array_column($this->listed(), 'name'));
    }

    public function test_the_menus_page_lists_the_rates_and_a_cloned_item_keeps_its_rate(): void
    {
        [$food, $drinks] = $this->seed();

        $list = $this->json($this->call(ListMenus::class, 'GET', '/admin/api/menus'));
        $this->assertSame([$food, $drinks], $list['vatRates']);

        $item = $this->item();
        $this->update($item, ['vatRateId' => $drinks['id']]);
        $this->em->clear();
        $clone = (new CloneMenuItem())($this->em->find(MenuItem::class, $item->getId()));
        $this->assertSame($drinks['id'], $clone->getVatRate()?->getId());
    }
}
