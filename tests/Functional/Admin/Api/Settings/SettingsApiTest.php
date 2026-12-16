<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Settings;

use Application\Actions\Admin\Api\Settings\ListSettings;
use Application\Actions\Admin\Api\Settings\SaveSection;
use Application\Services\Settings\SettingsSchema;
use Application\Services\Settings\SettingsStore;
use Tests\Support\ApiTestCase;

/** `GET /admin/api/settings` and `PUT /admin/api/settings/{section}` over the `settings` table. */
final class SettingsApiTest extends ApiTestCase
{
    private const GOOD = ['length' => 150, 'first' => '13:00', 'last' => '00:30', 'slot' => 30, 'ahead' => 90, 'hold' => 20];

    protected function setUp(): void
    {
        parent::setUp();
        // Whatever the dev database holds; the test's transaction is rolled back.
        $this->em->getConnection()->executeStatement('DELETE FROM settings');
        // The VAT rates are a section of the same payload (their own tests: VatRatesApiTest); none here.
        $this->em->getConnection()->executeStatement('UPDATE menu_items SET vat_rate_id = NULL');
        $this->em->getConnection()->executeStatement('DELETE FROM vat_rates');
        $this->em->clear();
    }

    private function put(string $section, mixed $body): array
    {
        $response = $this->call(SaveSection::class, 'PUT', '/admin/api/settings/' . $section, $body, ['section' => $section]);

        return [$response->getStatusCode(), $this->json($response)];
    }

    public function test_nothing_stored_reads_as_the_defaults(): void
    {
        $response = $this->call(ListSettings::class, 'GET', '/admin/api/settings');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['sections' => ['reservations' => SettingsSchema::defaults('reservations'), 'vat' => []]], $this->json($response));
    }

    public function test_a_save_stores_the_section_and_answers_the_list_payload(): void
    {
        [$status, $json] = $this->put('reservations', ['length' => '150', 'junk' => 1] + self::GOOD);
        $this->assertSame(200, $status);
        $this->assertSame(['sections' => ['reservations' => self::GOOD, 'vat' => []]], $json);

        $this->em->clear();
        $this->assertSame(self::GOOD, $this->container->get(SettingsStore::class)->get('reservations'));
        $stored = $this->em->getConnection()->fetchOne("SELECT data FROM settings WHERE section = 'reservations'");
        $this->assertSame(self::GOOD, json_decode($stored, true));
        $this->assertSame($json, $this->json($this->call(ListSettings::class, 'GET', '/admin/api/settings')));
    }

    public function test_a_second_save_replaces_the_row(): void
    {
        $this->put('reservations', self::GOOD);
        [$status, $json] = $this->put('reservations', ['hold' => 0] + self::GOOD);
        $this->assertSame(200, $status);
        $this->assertSame(0, $json['sections']['reservations']['hold']);
        $this->assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM settings'));
    }

    public function test_a_bad_field_is_422_by_name_and_writes_nothing(): void
    {
        $this->put('reservations', self::GOOD);
        [$status, $json] = $this->put('reservations', ['ahead' => 900, 'first' => '25:00', 'hold' => 5] + self::GOOD);
        $this->assertSame(422, $status);
        $this->assertSame('validation', $json['error']['code']);
        $this->assertSame(['first' => 'invalid', 'ahead' => 'too_large'], $json['error']['fields']);

        $this->em->clear();
        $this->assertSame(self::GOOD, $this->container->get(SettingsStore::class)->get('reservations'));
    }

    public function test_a_missing_field_is_required(): void
    {
        $body = self::GOOD;
        unset($body['last']);
        [$status, $json] = $this->put('reservations', $body);
        $this->assertSame(422, $status);
        $this->assertSame(['last' => 'required'], $json['error']['fields']);
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM settings'));
    }

    public function test_an_unknown_section_is_404_and_a_body_that_is_not_an_object_is_400(): void
    {
        $this->assertSame(404, $this->put('nope', self::GOOD)[0]);
        $this->assertSame(400, $this->put('reservations', null)[0]);
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM settings'));
    }

    public function test_a_stored_value_that_no_longer_passes_reads_as_its_default(): void
    {
        $this->em->getConnection()->executeStatement(
            "INSERT INTO settings (section, data) VALUES ('reservations', :data)",
            ['data' => json_encode(['length' => 180, 'ahead' => 9999])]
        );
        $this->assertSame(
            ['length' => 180] + SettingsSchema::defaults('reservations'),
            $this->container->get(SettingsStore::class)->get('reservations')
        );
    }
}
