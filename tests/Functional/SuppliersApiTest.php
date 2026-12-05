<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\ReviewInvoice;
use Application\Actions\Admin\Api\Supplies\CreateSupplier;
use Application\Actions\Admin\Api\Supplies\DeleteSupplier;
use Application\Actions\Admin\Api\Supplies\UpdateSupplier;
use Application\Actions\Admin\Api\Supplies\Input\SupplierInput;
use Domain\Entities\Supplier;
use Domain\Entities\Supply;
use Domain\Repositories\SuppliersRepository;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;
use Slim\Views\Twig;
use Tests\Support\ApiTestCase;

final class SuppliersApiTest extends ApiTestCase
{
    private function create(array $body): array
    {
        $response = $this->call(CreateSupplier::class, 'POST', '/admin/api/suppliers', $body);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response)['supplier'];
    }

    private function update(int $id, array $body): \Psr\Http\Message\ResponseInterface
    {
        return $this->call(UpdateSupplier::class, 'PUT', '/admin/api/suppliers/' . $id, $body, ['id' => (string) $id]);
    }

    public function test_create_and_update_contact_fields(): void
    {
        $supplier = $this->create([
            'name' => '  ' . $this->unique('Προμηθευτής') . '  ',
            'contactPerson' => ' Μαρία ',
            'telephone' => '2821012345',
            'email' => 'orders@example.gr',
            'deliveryDays' => [5, 1, 1],
            'note' => 'Παραγγελία πριν τις 12',
        ]);
        $this->assertSame([1, 5], $supplier['deliveryDays']);
        $this->assertSame('Μαρία', $supplier['contactPerson']);
        $this->assertSame('orders@example.gr', $supplier['email']);
        $this->assertSame(0, $supplier['preferredCount']);
        $this->assertSame(0, $supplier['backupCount']);
        $this->assertSame(0, $supplier['invoiceCount']);

        $bad = $this->call(CreateSupplier::class, 'POST', '/admin/api/suppliers', ['name' => $this->unique('X'), 'email' => 'nope']);
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertArrayHasKey('email', $this->json($bad)['error']['fields']);

        $cleared = $this->update($supplier['id'], ['telephone' => '']);
        $this->assertSame(200, $cleared->getStatusCode());
        $updated = $this->json($cleared)['supplier'];
        $this->assertNull($updated['telephone']);
        // Keys absent from the body are untouched.
        $this->assertSame('Μαρία', $updated['contactPerson']);
        $this->assertSame([1, 5], $updated['deliveryDays']);

        $collect = $this->json($this->update($supplier['id'], ['deliveryDays' => [], 'note' => null, 'email' => null]))['supplier'];
        $this->assertSame([], $collect['deliveryDays']);
        $this->assertNull($collect['note']);
        $this->assertNull($collect['email']);

        $missing = $this->update(0, ['note' => 'x']);
        $this->assertSame(404, $missing->getStatusCode());
    }

    public function test_the_dev_data_email_without_a_tld_is_accepted(): void
    {
        $supplier = $this->create(['name' => $this->unique('Mail'), 'email' => 'giannis@trachalakis']);
        $this->assertSame('giannis@trachalakis', $supplier['email']);
    }

    public function test_present_keys_must_validate(): void
    {
        $cases = [
            'name' => [['name' => ''], ['name' => 5], ['name' => null], ['name' => str_repeat('x', 129)]],
            'contactPerson' => [['contactPerson' => 5], ['contactPerson' => str_repeat('x', 129)]],
            'telephone' => [['telephone' => 5], ['telephone' => str_repeat('1', 65)]],
            'email' => [['email' => 5], ['email' => 'a b@c'], ['email' => '@x'], ['email' => 'x@'], ['email' => 'a@b@c'], ['email' => str_repeat('x', 125) . '@y.z']],
            'note' => [['note' => 5], ['note' => str_repeat('x', 256)]],
            'deliveryDays' => [['deliveryDays' => 'x'], ['deliveryDays' => null], ['deliveryDays' => [0]], ['deliveryDays' => [8]], ['deliveryDays' => ['1']], ['deliveryDays' => [1.5]], ['deliveryDays' => [true]], ['deliveryDays' => ['a' => 1]]],
        ];
        $supplier = $this->create(['name' => $this->unique('Strict')]);
        foreach ($cases as $field => $bodies) {
            foreach ($bodies as $body) {
                $update = $this->update($supplier['id'], $body);
                $this->assertSame(422, $update->getStatusCode(), json_encode($body));
                $this->assertArrayHasKey($field, $this->json($update)['error']['fields'], json_encode($body));
                if ($field !== 'name') {
                    $create = $this->call(CreateSupplier::class, 'POST', '/admin/api/suppliers', $body + ['name' => $this->unique('S')]);
                    $this->assertSame(422, $create->getStatusCode(), json_encode($body));
                }
            }
        }
        $missingName = $this->call(CreateSupplier::class, 'POST', '/admin/api/suppliers', ['telephone' => '1']);
        $this->assertSame(422, $missingName->getStatusCode());
        $notJson = $this->call(CreateSupplier::class, 'POST', '/admin/api/suppliers');
        $this->assertSame(400, $notJson->getStatusCode());
    }

    public function test_parser_normalises_delivery_days_and_blanks(): void
    {
        $parsed = SupplierInput::parse(['name' => 'A', 'deliveryDays' => [7, 2, 7], 'contactPerson' => '  ', 'note' => ''], true);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame([2, 7], $parsed['data']['deliveryDays']);
        $this->assertNull($parsed['data']['contactPerson']);
        $this->assertNull($parsed['data']['note']);
        $this->assertEqualsCanonicalizing(['name' => 'A', 'deliveryDays' => [2, 7], 'contactPerson' => null, 'note' => null, 'isActive' => true], $parsed['data']);
        // An update carries only the keys present.
        $this->assertSame([], SupplierInput::parse([], false)['data']);
    }

    public function test_is_active_parses_defaults_and_round_trips(): void
    {
        // Absent on create → defaults true; absent on update → left out (unchanged).
        $this->assertTrue(SupplierInput::parse(['name' => 'A'], true)['data']['isActive']);
        $this->assertArrayNotHasKey('isActive', SupplierInput::parse(['name' => 'A'], false)['data']);

        // Explicit bool / string / int all coerce the way the codebase parses booleans.
        $this->assertFalse(SupplierInput::parse(['isActive' => false], false)['data']['isActive']);
        $this->assertFalse(SupplierInput::parse(['isActive' => '0'], false)['data']['isActive']);
        $this->assertTrue(SupplierInput::parse(['isActive' => 'true'], false)['data']['isActive']);
        $this->assertTrue(SupplierInput::parse(['isActive' => 1], false)['data']['isActive']);

        // Garbage is a field error, not a silent default.
        $this->assertArrayHasKey('isActive', SupplierInput::parse(['isActive' => 'maybe'], false)['errors']);
        $this->assertArrayHasKey('isActive', SupplierInput::parse(['isActive' => ''], false)['errors']);

        // Create defaults active; the serializer emits the flag.
        $active = $this->create(['name' => $this->unique('Active')]);
        $this->assertTrue($active['isActive']);

        // A create may ask for inactive.
        $inactive = $this->create(['name' => $this->unique('Inactive'), 'isActive' => false]);
        $this->assertFalse($inactive['isActive']);

        // Update flips the flag both ways.
        $this->assertTrue($this->json($this->update($inactive['id'], ['isActive' => true]))['supplier']['isActive']);
        $this->assertFalse($this->json($this->update($active['id'], ['isActive' => false]))['supplier']['isActive']);

        // An update that omits the flag leaves it unchanged.
        $this->assertFalse($this->json($this->update($active['id'], ['note' => 'x']))['supplier']['isActive']);
    }

    public function test_find_active_returns_only_active_name_sorted(): void
    {
        $repo = $this->container->get(SuppliersRepository::class);

        $alpha = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('AAA active'));
        $zeta = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('ZZZ active'));
        $dead = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('MMM inactive'));
        $dead->setIsActive(false);
        $this->em->flush();

        $ids = array_map(fn(Supplier $s) => $s->getId(), $repo->findActive());

        $this->assertContains($alpha->getId(), $ids);
        $this->assertContains($zeta->getId(), $ids);
        $this->assertNotContains($dead->getId(), $ids, 'inactive suppliers are not offered');

        foreach ($repo->findActive() as $s) {
            $this->assertTrue($s->getIsActive());
        }

        // name ASC: alpha comes before zeta (collation-independent across the live rows too).
        $this->assertLessThan(
            array_search($zeta->getId(), $ids, true),
            array_search($alpha->getId(), $ids, true)
        );
    }

    public function test_review_invoice_offers_only_active_suppliers(): void
    {
        $active = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Inv active'));
        $inactive = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Inv inactive'));
        $inactive->setIsActive(false);
        $this->em->flush();

        $_SESSION['invoice_scan'] = ['invoiceNumber' => 'INV-1'];

        $captured = null;
        $twig = $this->createMock(Twig::class);
        $twig->method('render')->willReturnCallback(
            function ($response, $template, $data) use (&$captured) {
                $captured = $data;
                return $response;
            }
        );

        $action = new ReviewInvoice($this->container->get(SuppliersRepository::class), $twig);
        $action(
            (new ServerRequestFactory())->createServerRequest('GET', '/admin/invoices/review'),
            new SlimResponse()
        );

        $this->assertNotNull($captured);
        $ids = array_map(fn(Supplier $s) => $s->getId(), $captured['suppliers']);
        $this->assertContains($active->getId(), $ids);
        $this->assertNotContains($inactive->getId(), $ids);
    }

    public function test_duplicate_name_409(): void
    {
        $a = $this->create(['name' => $this->unique('Dup A')]);
        $b = $this->create(['name' => $this->unique('Dup B')]);

        $create = $this->call(CreateSupplier::class, 'POST', '/admin/api/suppliers', ['name' => ' ' . $a['name'] . ' ']);
        $this->assertSame(409, $create->getStatusCode());
        $this->assertSame('conflict', $this->json($create)['error']['code']);
        $this->assertArrayHasKey('name', $this->json($create)['error']['fields']);

        $rename = $this->update($b['id'], ['name' => $a['name']]);
        $this->assertSame(409, $rename->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($rename)['error']['fields']);

        $same = $this->update($b['id'], ['name' => $b['name'], 'note' => 'ok']);
        $this->assertSame(200, $same->getStatusCode());
    }

    public function test_delete_nulls_preferred_and_cascades_backups(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('G'), 95);
        $supplier = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Doomed'));
        $other = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Other'));
        $s1 = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('S1'));
        $s2 = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('S2'));
        $s1->setSupplier($supplier);
        $s2->setSupplier($other);
        $s2->getBackupSuppliers()->add($supplier);
        $this->em->flush();
        [$id, $otherId, $s1Id, $s2Id] = [$supplier->getId(), $other->getId(), $s1->getId(), $s2->getId()];
        $this->em->clear();

        $response = $this->call(DeleteSupplier::class, 'DELETE', '/admin/api/suppliers/' . $id, null, ['id' => (string) $id]);
        $this->assertSame(204, $response->getStatusCode());

        $this->em->clear();
        $this->assertNull($this->em->find(Supplier::class, $id));
        $this->assertNotNull($this->em->find(Supplier::class, $otherId));
        $this->assertNull($this->em->find(Supply::class, $s1Id)->getSupplier());
        $reloaded2 = $this->em->find(Supply::class, $s2Id);
        $this->assertSame($otherId, $reloaded2->getSupplier()->getId());
        $this->assertCount(0, $reloaded2->getBackupSuppliers());

        $gone = $this->call(DeleteSupplier::class, 'DELETE', '/admin/api/suppliers/' . $id, null, ['id' => (string) $id]);
        $this->assertSame(404, $gone->getStatusCode());
    }

    public function test_delete_with_invoices_409(): void
    {
        $supplier = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Invoiced'));
        $this->em->flush();
        $id = $supplier->getId();
        // Plain SQL on the columns every environment has: the dev table predates add_mydata_url_to_invoices,
        // so persisting the Invoice entity (which maps mydata_url) would fail there.
        $this->em->getConnection()->executeStatement(
            'INSERT INTO invoices (supplier_id, date, invoice_number) VALUES (?, ?, ?)',
            [$id, '2026-01-15', $this->unique('INV')]
        );

        $response = $this->call(DeleteSupplier::class, 'DELETE', '/admin/api/suppliers/' . $id, null, ['id' => (string) $id]);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('conflict', $this->json($response)['error']['code']);
        $this->assertSame('Ο προμηθευτής έχει τιμολόγια — δεν διαγράφεται', $this->json($response)['error']['message']);
        $this->em->clear();
        $this->assertNotNull($this->em->find(Supplier::class, $id));
    }
}
