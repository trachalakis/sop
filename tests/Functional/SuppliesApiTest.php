<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Supplies\CreateSupply;
use Application\Actions\Admin\Api\Supplies\DeleteSupply;
use Application\Actions\Admin\Api\Supplies\ListSupplies;
use Application\Actions\Admin\Api\Supplies\UpdateSupply;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\PDO\Connection as PdoConnection;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Domain\Entities\ShoppingList;
use Domain\Entities\ShoppingListEntry;
use Domain\Entities\Supplier;
use Domain\Entities\Supply;
use Domain\Entities\SupplyGroup;
use Domain\Entities\SupplyPriceHistory;
use Domain\Enums\RecipeKind;
use Domain\Enums\SupplyUnit;
use Application\Actions\Admin\Api\Supplies\SupplyApiSupport;
use Psr\Log\AbstractLogger;
use Tests\Support\ApiTestCase;

final class SuppliesApiTest extends ApiTestCase
{
    /** @param array<int, array> $rows @return array|null the row with this id */
    private function byId(array $rows, int $id): ?array
    {
        foreach ($rows as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    public function test_list_returns_groups_supplies_suppliers_and_units(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'), 99);
        $a = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier A'));
        $b = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier B'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'), 2.5);
        $supply->setSupplier($a);
        $supply->setBackupSuppliers(new ArrayCollection([$b]));
        // Two rows: 2.0 was valid from January, 2.5 (the current price) from mid-February.
        foreach ([['2026-01-01', 2.0], ['2026-02-15', 2.5]] as [$date, $price]) {
            $history = new SupplyPriceHistory();
            $history->setSupply($supply);
            $history->setPrice($price);
            $history->setValidFrom(new \DateTimeImmutable($date . ' 12:00:00'));
            $this->em->persist($history);
        }
        $this->em->flush();

        $response = $this->call(ListSupplies::class, 'GET', '/admin/api/supplies');
        $this->assertSame(200, $response->getStatusCode());
        $payload = $this->json($response);

        $this->assertSame(['groups', 'supplies', 'suppliers', 'units'], array_keys($payload));

        $this->assertSame(
            ['id' => $group->getId(), 'name' => $group->getName(), 'position' => 99, 'count' => 1],
            $this->byId($payload['groups'], $group->getId())
        );

        $this->assertSame(
            [
                'id' => $supply->getId(),
                'name' => $supply->getName(),
                'note' => null,
                'groupId' => $group->getId(),
                'unit' => 'kg',
                'price' => 2.5,
                'vatRate' => null,
                'baseUnit' => null,
                'baseQuantity' => null,
                'isActive' => true,
                'supplierId' => $a->getId(),
                'backupSupplierIds' => [$b->getId()],
                // JSON carries 2.0 as 2, so it decodes to an int.
                'previousPrice' => ['price' => 2, 'validFrom' => '2026-02-15'],
            ],
            $this->byId($payload['supplies'], $supply->getId())
        );

        $rowA = $this->byId($payload['suppliers'], $a->getId());
        $rowB = $this->byId($payload['suppliers'], $b->getId());
        $this->assertSame(
            ['id' => $a->getId(), 'name' => $a->getName(), 'contactPerson' => null, 'telephone' => null, 'email' => null, 'deliveryDays' => [], 'note' => null, 'preferredCount' => 1, 'backupCount' => 0, 'invoiceCount' => 0],
            $rowA
        );
        $this->assertSame([0, 1, 0], [$rowB['preferredCount'], $rowB['backupCount'], $rowB['invoiceCount']]);

        $this->assertCount(7, $payload['units']);
        $this->assertSame(['id' => 'kg', 'label' => 'Κιλό'], $payload['units'][0]);

        // Suppliers come back sorted by name ("Supplier A …" before "Supplier B …").
        $names = array_column($payload['suppliers'], 'name');
        $this->assertLessThan(array_search($b->getName(), $names), array_search($a->getName(), $names));
    }

    public function test_previous_price_is_the_row_before_the_newest(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'), 4.0);
        $bare = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'), 1.0);
        foreach ([['2026-01-01', 2.0], ['2026-03-01', 3.0], ['2026-02-01', 2.5]] as [$date, $price]) {
            $history = new SupplyPriceHistory();
            $history->setSupply($supply);
            $history->setPrice($price);
            $history->setValidFrom(new \DateTimeImmutable($date . ' 12:00:00'));
            $this->em->persist($history);
        }
        $this->em->flush();

        // The newest row (3.0 from March) is the current price; the one before it (2.5) is the previous
        // price, shown with the date the current price took effect.
        $previous = $this->em->getRepository(Supply::class)->previousPrices();
        $this->assertEquals(['price' => 2.5, 'validFrom' => '2026-03-01'], $previous[$supply->getId()]);
        $this->assertArrayNotHasKey($bare->getId(), $previous);
    }

    public function test_a_supply_with_a_single_history_row_has_no_previous_price(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'), 0.0);
        $history = new SupplyPriceHistory();
        $history->setSupply($supply);
        $history->setPrice(0.0);
        $history->setValidFrom(new \DateTimeImmutable('2026-01-01 12:00:00'));
        $this->em->persist($history);
        $this->em->flush();

        $this->assertArrayNotHasKey($supply->getId(), $this->em->getRepository(Supply::class)->previousPrices());

        $payload = $this->json($this->call(ListSupplies::class, 'GET', '/admin/api/supplies'));
        $this->assertNull($this->byId($payload['supplies'], $supply->getId())['previousPrice']);
    }

    public function test_previous_price_date_is_the_athens_day(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'), 3.0);
        // 22:30 UTC on 1 March is 00:30 on 2 March in Athens.
        foreach ([['2026-01-01 12:00:00', 2.0], ['2026-03-01 22:30:00', 3.0]] as [$when, $price]) {
            $history = new SupplyPriceHistory();
            $history->setSupply($supply);
            $history->setPrice($price);
            $history->setValidFrom(new \DateTimeImmutable($when, new \DateTimeZone('UTC')));
            $this->em->persist($history);
        }
        $this->em->flush();

        $previous = $this->em->getRepository(Supply::class)->previousPrices();
        $this->assertSame('2026-03-02', $previous[$supply->getId()]['validFrom']);
    }

    public function test_reference_counts_are_zero_for_an_unreferenced_supply(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'));
        $this->em->flush();

        $this->assertSame(
            ['ingredients' => 0, 'menuItemIngredients' => 0, 'shoppingListEntries' => 0],
            $this->em->getRepository(Supply::class)->referenceCounts($supply->getId())
        );
    }

    public function test_list_runs_a_fixed_number_of_queries(): void
    {
        // Seed a handful of supplies (with suppliers, back-ups and history) so that a per-supply query
        // would show up as a count above the fixed one.
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $a = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier A'));
        $b = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier B'));
        for ($i = 0; $i < 5; $i++) {
            $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'), 1.0 + $i);
            $supply->setSupplier($a);
            $supply->setBackupSuppliers(new ArrayCollection([$b]));
            foreach ([['2026-01-01', 1.0], ['2026-02-01', 2.0]] as [$date, $price]) {
                $history = new SupplyPriceHistory();
                $history->setSupply($supply);
                $history->setPrice($price);
                $history->setValidFrom(new \DateTimeImmutable($date . ' 12:00:00'));
                $this->em->persist($history);
            }
        }
        $this->em->flush();

        // A fresh EntityManager on its own connection, with every statement logged.
        $logger = new class extends AbstractLogger {
            /** @var string[] */
            public array $sql = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    $this->sql[] = $context['sql'];
                }
            }
        };
        $config = ORMSetup::createAttributeMetadataConfig(paths: [__DIR__ . '/../../src/Domain/Entities'], isDevMode: true);
        $config->enableNativeLazyObjects(true);
        // The seeded rows live in the test's uncommitted transaction, so the logged connection has to reuse
        // the test's own PDO handle rather than open a second one.
        $pdo = $this->em->getConnection()->getNativeConnection();
        $driver = new class ($pdo) extends AbstractPostgreSQLDriver {
            public function __construct(private \PDO $pdo)
            {
            }

            public function connect(array $params): PdoConnection
            {
                return new PdoConnection($this->pdo);
            }
        };
        $connection = new Connection([], (new LoggingMiddleware($logger))->wrap($driver), $config);
        $em = new EntityManager($connection, $config);
        $support = new SupplyApiSupport(
            $em->getRepository(Supply::class),
            $em->getRepository(Supplier::class),
            $em->getRepository(SupplyGroup::class),
            $em
        );

        $payload = (new ListSupplies($support))->payload();

        $this->assertGreaterThanOrEqual(5, count($payload['supplies']));
        $selects = array_filter($logger->sql, fn(string $sql) => str_starts_with(ltrim($sql), 'SELECT'));
        // groups, supplies + back-ups (fetch-join), suppliers, and the three grouped helpers.
        $this->assertSame(6, count($selects), implode("\n", $logger->sql));
    }

    public function test_create_validates_then_persists(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $a = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier A'));
        $b = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier B'));
        $this->em->flush();

        $response = $this->call(CreateSupply::class, 'POST', '/admin/api/supplies', []);
        $this->assertSame(422, $response->getStatusCode());
        $fields = $this->json($response)['error']['fields'];
        $this->assertArrayHasKey('name', $fields);
        $this->assertArrayHasKey('groupId', $fields);

        $name = $this->unique('Created');
        $response = $this->call(CreateSupply::class, 'POST', '/admin/api/supplies', [
            'name' => $name,
            'groupId' => $group->getId(),
            'unit' => 'crate',
            'price' => 3.5,
            'vatRate' => 13,
            'supplierId' => $a->getId(),
            'backupSupplierIds' => [$a->getId(), $b->getId(), $b->getId()],
        ]);
        $this->assertSame(201, $response->getStatusCode());
        $supply = $this->json($response)['supply'];
        $this->assertSame($name, $supply['name']);
        $this->assertSame($group->getId(), $supply['groupId']);
        $this->assertSame('crate', $supply['unit']);
        $this->assertSame(3.5, $supply['price']);
        $this->assertEquals(13, $supply['vatRate']);
        $this->assertTrue($supply['isActive']);
        $this->assertSame($a->getId(), $supply['supplierId']);
        $this->assertSame([$b->getId()], $supply['backupSupplierIds']);
        $this->assertNull($supply['previousPrice']);

        $stored = $this->em->getRepository(Supply::class)->find($supply['id']);
        $this->assertSame([], $stored->getCustomFields());
    }

    public function test_update_records_history_and_moves_group(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $other = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'), 2);
        $a = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier A'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'), 2.5);
        $supply->setSupplier($a);
        // The seeded row: 2.5 has been valid since January.
        $seed = new SupplyPriceHistory();
        $seed->setSupply($supply);
        $seed->setPrice(2.5);
        $seed->setValidFrom(new \DateTimeImmutable('2026-01-01 12:00:00'));
        $this->em->persist($seed);
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;
        $historyCount = fn() => $this->em->getRepository(SupplyPriceHistory::class)->count(['supply' => $supply]);

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['price' => 4], ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode());
        $payload = $this->json($response)['supply'];
        $this->assertSame(4, $payload['price']);
        // The new price is recorded (valid from now); the seeded row is the previous price.
        $this->assertSame(2.5, $payload['previousPrice']['price']);
        $this->assertSame(2, $historyCount());
        $newest = $this->em->getRepository(SupplyPriceHistory::class)->findOneBy(['supply' => $supply], ['id' => 'DESC']);
        $this->assertSame(4.0, $newest->getPrice());
        $this->assertSame((new \DateTimeImmutable())->format('Y-m-d'), $newest->getValidFrom()->format('Y-m-d'));

        $this->call(UpdateSupply::class, 'PUT', $path, ['price' => 4], ['id' => (string) $id]);
        $this->assertSame(2, $historyCount());

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['groupId' => $other->getId(), 'supplierId' => null], ['id' => (string) $id]);
        $payload = $this->json($response)['supply'];
        $this->assertSame($other->getId(), $payload['groupId']);
        $this->assertNull($payload['supplierId']);
        $this->assertSame(4, $payload['price']);

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['unit' => 'gallon'], ['id' => (string) $id]);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('unit', $this->json($response)['error']['fields']);

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['supplierId' => 999999], ['id' => (string) $id]);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('supplierId', $this->json($response)['error']['fields']);
        $this->assertSame(2, $historyCount());
    }

    public function test_backup_supplier_ids_are_ordered_by_supplier_name(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        // Created in the opposite order to their names, so the ids sort the other way round.
        $zeta = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Zeta'));
        $alpha = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Alpha'));
        $mid = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Mid'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'));
        $supply->setBackupSuppliers(new ArrayCollection([$zeta, $mid, $alpha]));
        $this->em->flush();
        $this->assertLessThan($alpha->getId(), $zeta->getId());

        $payload = $this->json($this->call(ListSupplies::class, 'GET', '/admin/api/supplies'));
        $this->assertSame(
            [$alpha->getId(), $mid->getId(), $zeta->getId()],
            $this->byId($payload['supplies'], $supply->getId())['backupSupplierIds']
        );
    }

    public function test_update_keeps_preferred_out_of_the_backups(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $a = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier A'));
        $b = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier B'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'));
        $supply->setBackupSuppliers(new ArrayCollection([$a, $b]));
        $this->em->flush();
        $id = $supply->getId();

        $response = $this->call(UpdateSupply::class, 'PUT', '/admin/api/supplies/' . $id, ['supplierId' => $a->getId()], ['id' => (string) $id]);
        $payload = $this->json($response)['supply'];
        $this->assertSame($a->getId(), $payload['supplierId']);
        $this->assertSame([$b->getId()], $payload['backupSupplierIds']);
    }

    public function test_duplicate_name_conflicts(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $first = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'));
        $second = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'));
        $this->em->flush();

        $response = $this->call(UpdateSupply::class, 'PUT', '/admin/api/supplies/' . $second->getId(), ['name' => $first->getName()], ['id' => (string) $second->getId()]);
        $this->assertSame(409, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('conflict', $error['code']);
        $this->assertArrayHasKey('name', $error['fields']);

        $response = $this->call(CreateSupply::class, 'POST', '/admin/api/supplies', ['name' => $first->getName(), 'groupId' => $group->getId()]);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($response)['error']['fields']);
    }

    public function test_delete_refuses_referenced_supplies(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $used = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Used'));
        $free = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Free'));
        $backup = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Backup'));
        $free->setBackupSuppliers(new ArrayCollection([$backup]));
        $history = new SupplyPriceHistory();
        $history->setSupply($free);
        $history->setPrice(0.5);
        $history->setValidFrom(new \DateTimeImmutable('2026-01-01 12:00:00'));
        $this->em->persist($history);
        $list = new ShoppingList();
        $list->setDate(new \DateTimeImmutable('2999-01-01'));
        $list->setCreatedAt(new \DateTimeImmutable());
        $list->setUpdatedAt(new \DateTimeImmutable());
        $this->em->persist($list);
        $entry = new ShoppingListEntry();
        $entry->setShoppingList($list);
        $entry->setSupply($used);
        $entry->setQuantity(2.0);
        $this->em->persist($entry);
        $this->em->flush();
        $usedId = $used->getId();
        $freeId = $free->getId();
        $entryId = $entry->getId();

        $response = $this->call(DeleteSupply::class, 'DELETE', '/admin/api/supplies/' . $usedId, null, ['id' => (string) $usedId]);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('Η προμήθεια χρησιμοποιείται σε συνταγές ή λίστες αγορών — δεν διαγράφεται', $this->json($response)['error']['message']);
        $this->em->clear();
        $this->assertNotNull($this->em->getRepository(Supply::class)->find($usedId));
        $this->assertNotNull($this->em->getRepository(ShoppingListEntry::class)->find($entryId));

        $response = $this->call(DeleteSupply::class, 'DELETE', '/admin/api/supplies/' . $freeId, null, ['id' => (string) $freeId]);
        $this->assertSame(204, $response->getStatusCode());
        $this->em->clear();
        $this->assertNull($this->em->getRepository(Supply::class)->find($freeId));
        $this->assertSame(0, $this->em->getRepository(SupplyPriceHistory::class)->count(['supply' => $freeId]));

        $response = $this->call(DeleteSupply::class, 'DELETE', '/admin/api/supplies/' . $freeId, null, ['id' => (string) $freeId]);
        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * The route only lets digits through, but a digit string past int4 is still bound against an integer
     * column, where PostgreSQL raises 22003 — a 500 on what is a stale link, two lines above the 404
     * these actions already owe.
     */
    /**
     * `supplies.base_quantity` is NUMERIC(12,3), so a value under 0.001 rounds to 0 on the way in and
     * every recipe line on that supply then reports a missing pack size beside a field the owner can see
     * they filled in. The floor is the column's own precision.
     */
    public function test_base_quantity_is_refused_below_the_columns_precision(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Eggs'), 9.0);
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;

        foreach ([1.0E-300, 0.0009, '0.0004'] as $tiny) {
            $response = $this->call(UpdateSupply::class, 'PUT', $path, ['baseUnit' => 'g', 'baseQuantity' => $tiny], ['id' => (string) $id]);
            $this->assertSame(422, $response->getStatusCode(), var_export($tiny, true));
            $this->assertArrayHasKey('baseQuantity', $this->json($response)['error']['fields']);
        }

        $ok = $this->call(UpdateSupply::class, 'PUT', $path, ['baseUnit' => 'g', 'baseQuantity' => 0.001], ['id' => (string) $id]);
        $this->assertSame(200, $ok->getStatusCode(), (string) $ok->getBody());
        $this->em->clear();
        $this->assertSame(0.001, $this->em->getRepository(Supply::class)->find($id)->getBaseQuantity());
    }

    public function test_an_out_of_range_id_is_404_on_update_and_delete(): void
    {
        foreach (['2147483648', '3000000000', '99999999999999999999999'] as $tooBig) {
            $update = $this->call(UpdateSupply::class, 'PUT', '/admin/api/supplies/' . $tooBig, ['price' => 4], ['id' => $tooBig]);
            $this->assertSame(404, $update->getStatusCode(), "PUT $tooBig");

            $delete = $this->call(DeleteSupply::class, 'DELETE', '/admin/api/supplies/' . $tooBig, null, ['id' => $tooBig]);
            $this->assertSame(404, $delete->getStatusCode(), "DELETE $tooBig");
        }
    }

    public function test_update_rejects_present_but_invalid_values_instead_of_defaulting(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'), 2.5);
        $supply->setPriceUnit(SupplyUnit::crate);
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;

        foreach ([['unit', null], ['price', null], ['isActive', 'abc'], ['isActive', null], ['isActive', []]] as [$field, $value]) {
            $response = $this->call(UpdateSupply::class, 'PUT', $path, [$field => $value], ['id' => (string) $id]);
            $this->assertSame(422, $response->getStatusCode(), $field);
            $this->assertArrayHasKey($field, $this->json($response)['error']['fields']);
        }

        $this->em->clear();
        $stored = $this->em->getRepository(Supply::class)->find($id);
        $this->assertSame('crate', $stored->getPriceUnit());
        $this->assertSame(2.5, $stored->getPrice());
        $this->assertTrue($stored->getIsActive());
    }

    public function test_base_unit_and_quantity_round_trip(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Eggs'), 9.0);
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['baseQuantity' => 30], ['id' => (string) $id]);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('baseUnit', $this->json($response)['error']['fields']);

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['baseUnit' => 'pc', 'baseQuantity' => 30], ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $payload = $this->json($response)['supply'];
        $this->assertSame('pc', $payload['baseUnit']);
        $this->assertSame(30, $payload['baseQuantity']);

        foreach ([['baseQuantity', 0], ['baseQuantity', -1], ['baseQuantity', 'abc'], ['baseUnit', 'kg'], ['baseUnit', 5]] as [$field, $value]) {
            $response = $this->call(UpdateSupply::class, 'PUT', $path, [$field => $value], ['id' => (string) $id]);
            $this->assertSame(422, $response->getStatusCode(), $field . '=' . json_encode($value));
            $this->assertArrayHasKey($field, $this->json($response)['error']['fields']);
        }

        // A blank quantity is "not known yet": the unit stays, the quantity clears.
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['baseQuantity' => null], ['id' => (string) $id]);
        $payload = $this->json($response)['supply'];
        $this->assertSame('pc', $payload['baseUnit']);
        $this->assertNull($payload['baseQuantity']);

        $this->em->clear();
        $stored = $this->em->getRepository(Supply::class)->find($id);
        $this->assertSame('pc', $stored->getBaseUnit());
        $this->assertNull($stored->getBaseQuantity());

        $response = $this->call(CreateSupply::class, 'POST', '/admin/api/supplies', [
            'name' => $this->unique('Created'),
            'groupId' => $group->getId(),
            'unit' => 'crate',
            'baseUnit' => 'pc',
            'baseQuantity' => 30,
        ]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $created = $this->json($response)['supply'];
        $this->assertSame(['pc', 30], [$created['baseUnit'], $created['baseQuantity']]);
    }

    public function test_changing_the_base_unit_while_used_in_a_recipe_is_409(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Flour'), 1.2);
        $supply->setBaseUnit('g');
        $supply->setBaseQuantity(1000.0);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dough'), RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $supply, null, 200.0, 'g');
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['baseUnit' => 'ml'], ['id' => (string) $id]);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('Η προμήθεια χρησιμοποιείται σε συνταγές — αλλάξτε πρώτα εκεί', $this->json($response)['error']['message']);
        $this->em->clear();
        $this->assertSame('g', $this->em->getRepository(Supply::class)->find($id)->getBaseUnit());

        // Re-sending the same unit is not a change, and the quantity may be rescaled freely.
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['baseUnit' => 'g', 'baseQuantity' => 500], ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(500, $this->json($response)['supply']['baseQuantity']);
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['baseQuantity' => 750], ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['g', 750], [$this->json($response)['supply']['baseUnit'], $this->json($response)['supply']['baseQuantity']]);

        // A supply no recipe uses can change unit freely.
        $free = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Free'));
        $free->setBaseUnit('g');
        $free->setBaseQuantity(1000.0);
        $this->em->flush();
        $freeId = $free->getId();
        $response = $this->call(UpdateSupply::class, 'PUT', '/admin/api/supplies/' . $freeId, ['baseUnit' => 'ml'], ['id' => (string) $freeId]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ml', $this->json($response)['supply']['baseUnit']);
    }

    public function test_the_pack_size_can_be_restored_after_the_purchase_unit_cleared_it_under_a_recipe_line(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Flour'), 1.2);
        $supply->setBaseUnit('g');
        $supply->setBaseQuantity(1000.0);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dough'), RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $supply, null, 200.0, 'g');
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;

        // The drawer sends the cleared base fields along with the new purchase unit: not a 409.
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['unit' => 'pack', 'baseUnit' => null, 'baseQuantity' => null], ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([null, null], [$this->json($response)['supply']['baseUnit'], $this->json($response)['supply']['baseQuantity']]);

        // The recipe line is still in grams, so only grams may come back.
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['baseUnit' => 'pc', 'baseQuantity' => 6], ['id' => (string) $id]);
        $this->assertSame(409, $response->getStatusCode());
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['baseUnit' => 'g', 'baseQuantity' => 500], ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(['g', 500], [$this->json($response)['supply']['baseUnit'], $this->json($response)['supply']['baseQuantity']]);
    }

    public function test_changing_the_purchase_unit_clears_the_base_fields(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Flour'), 1.2);
        $supply->setBaseUnit('g');
        $supply->setBaseQuantity(1000.0);
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;

        // Re-sending the unit it already has changes nothing.
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['unit' => 'kg'], ['id' => (string) $id]);
        $this->assertSame(['g', 1000], [$this->json($response)['supply']['baseUnit'], $this->json($response)['supply']['baseQuantity']]);

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['unit' => 'crate'], ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode());
        $payload = $this->json($response)['supply'];
        $this->assertSame('crate', $payload['unit']);
        $this->assertNull($payload['baseUnit']);
        $this->assertNull($payload['baseQuantity']);
        $this->em->clear();
        $stored = $this->em->getRepository(Supply::class)->find($id);
        $this->assertNull($stored->getBaseUnit());
        $this->assertNull($stored->getBaseQuantity());

        // Changing the purchase unit and giving the new pack size in one request keeps the pack size.
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['unit' => 'carton', 'baseUnit' => 'pc', 'baseQuantity' => 12], ['id' => (string) $id]);
        $payload = $this->json($response)['supply'];
        $this->assertSame(['carton', 'pc', 12], [$payload['unit'], $payload['baseUnit'], $payload['baseQuantity']]);
    }

    public function test_a_new_supply_starts_with_its_purchase_unit_default_pack_size(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $this->em->flush();
        $create = function (array $extra) use ($group): array {
            $response = $this->call(CreateSupply::class, 'POST', '/admin/api/supplies', ['name' => $this->unique('New'), 'groupId' => $group->getId()] + $extra);
            $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
            $supply = $this->json($response)['supply'];
            return [$supply['baseUnit'], $supply['baseQuantity']];
        };

        $this->assertSame(['g', 1000], $create(['unit' => 'kg']));
        $this->assertSame(['g', 1000], $create([]));
        $this->assertSame(['ml', 1000], $create(['unit' => 'liters']));
        $this->assertSame(['pc', 1], $create(['unit' => 'item']));
        foreach (['carton', 'crate', 'bottle', 'pack'] as $unit) {
            $this->assertSame([null, null], $create(['unit' => $unit]), $unit);
        }
        // An explicit value always wins over the default.
        $this->assertSame(['g', 500], $create(['unit' => 'kg', 'baseQuantity' => 500]));
        $this->assertSame(['pc', 30], $create(['unit' => 'crate', 'baseUnit' => 'pc', 'baseQuantity' => 30]));
    }

    public function test_changing_the_purchase_unit_sets_the_new_units_default_pack_size(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Flour'), 1.2);
        $supply->setPriceUnit(SupplyUnit::crate);
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;
        $pack = fn(array $body) => (function () use ($path, $id, $body) {
            $response = $this->call(UpdateSupply::class, 'PUT', $path, $body, ['id' => (string) $id]);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $payload = $this->json($response)['supply'];
            return [$payload['unit'], $payload['baseUnit'], $payload['baseQuantity']];
        })();

        $this->assertSame(['kg', 'g', 1000], $pack(['unit' => 'kg']));
        $this->assertSame(['crate', null, null], $pack(['unit' => 'crate']));
        $this->assertSame(['liters', 'ml', 1000], $pack(['unit' => 'liters']));
        $this->assertSame(['item', 'pc', 1], $pack(['unit' => 'item']));
        $this->assertSame(['pack', null, null], $pack(['unit' => 'pack']));
        // An explicit quantity in the same request beats the default; the default unit still applies.
        $this->assertSame(['kg', 'g', 250], $pack(['unit' => 'kg', 'baseQuantity' => 250]));
        // Without a unit change nothing is defaulted.
        $this->assertSame(['kg', 'g', 750], $pack(['baseQuantity' => 750]));
    }

    public function test_a_purchase_unit_change_that_would_rebase_a_supply_used_in_a_recipe_is_409(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Flour'), 1.2);
        $supply->setBaseUnit('g');
        $supply->setBaseQuantity(1000.0);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, $this->unique('Dough'), RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $supply, null, 200.0, 'g');
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;

        foreach (['liters', 'item'] as $unit) {
            $response = $this->call(UpdateSupply::class, 'PUT', $path, ['unit' => $unit], ['id' => (string) $id]);
            $this->assertSame(409, $response->getStatusCode(), $unit);
            $this->assertSame('Η προμήθεια χρησιμοποιείται σε συνταγές — αλλάξτε πρώτα εκεί', $this->json($response)['error']['message']);
        }
        $this->em->clear();
        $stored = $this->em->getRepository(Supply::class)->find($id);
        $this->assertSame(['kg', 'g', 1000.0], [$stored->getPriceUnit(), $stored->getBaseUnit(), $stored->getBaseQuantity()]);

        // To a pack-style unit it clears (the line reports a missing pack size); back to kg restores grams.
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['unit' => 'crate'], ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($this->json($response)['supply']['baseUnit']);
        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['unit' => 'kg'], ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(['g', 1000], [$this->json($response)['supply']['baseUnit'], $this->json($response)['supply']['baseQuantity']]);
    }

    public function test_price_from_unknown_zero_records_the_new_price(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'), 0.0);
        $this->em->flush();
        $id = $supply->getId();

        $response = $this->call(UpdateSupply::class, 'PUT', '/admin/api/supplies/' . $id, ['price' => 5], ['id' => (string) $id]);
        $payload = $this->json($response)['supply'];
        $this->assertSame(5, $payload['price']);
        // One row only, so there is no previous price to show...
        $this->assertNull($payload['previousPrice']);
        // ...but the row exists, holding the new price valid from now, so getPriceAt() never keeps answering 0.
        $rows = $this->em->getRepository(SupplyPriceHistory::class)->findBy(['supply' => $supply]);
        $this->assertCount(1, $rows);
        $this->assertSame(5.0, $rows[0]->getPrice());
    }

    public function test_update_replaces_and_clears_backups(): void
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Group'));
        $a = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier A'));
        $b = SupplyEntitiesTest::makeSupplier($this->em, $this->unique('Supplier B'));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $this->unique('Supply'));
        $supply->setBackupSuppliers(new ArrayCollection([$a, $b]));
        $this->em->flush();
        $id = $supply->getId();
        $path = '/admin/api/supplies/' . $id;

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['backupSupplierIds' => [$b->getId()]], ['id' => (string) $id]);
        $this->assertSame([$b->getId()], $this->json($response)['supply']['backupSupplierIds']);

        $response = $this->call(UpdateSupply::class, 'PUT', $path, ['backupSupplierIds' => []], ['id' => (string) $id]);
        $this->assertSame([], $this->json($response)['supply']['backupSupplierIds']);

        $this->em->clear();
        $this->assertCount(0, $this->em->getRepository(Supply::class)->find($id)->getBackupSuppliers());
    }
}
