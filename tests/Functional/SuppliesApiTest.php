<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Supplies\ListSupplies;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Domain\Entities\Supplier;
use Domain\Entities\Supply;
use Domain\Entities\SupplyGroup;
use Domain\Entities\SupplyPriceHistory;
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
        $history = new SupplyPriceHistory();
        $history->setSupply($supply);
        $history->setPrice(2.0);
        $history->setValidFrom(new \DateTimeImmutable('2026-01-01 12:00:00'));
        $this->em->persist($history);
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
                'isActive' => true,
                'supplierId' => $a->getId(),
                'backupSupplierIds' => [$b->getId()],
                // JSON carries 2.0 as 2, so it decodes to an int.
                'previousPrice' => ['price' => 2, 'validFrom' => '2026-01-01'],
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

    public function test_previous_price_is_the_newest_history_row(): void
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

        $previous = $this->em->getRepository(Supply::class)->previousPrices();
        $this->assertEquals(['price' => 3.0, 'validFrom' => '2026-03-01'], $previous[$supply->getId()]);
        $this->assertArrayNotHasKey($bare->getId(), $previous);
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
        // A fresh EntityManager on its own connection, with every statement logged. It reads the dev
        // data (hundreds of supplies), so a per-supply query would show up as a large count.
        $db = $this->container->get('settings')['db'];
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
        $config->setMiddlewares([new LoggingMiddleware($logger)]);
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $db['host'],
            'user' => $db['username'],
            'password' => $db['password'],
            'dbname' => $db['databaseName'],
        ], $config);
        $em = new EntityManager($connection, $config);
        $support = new SupplyApiSupport(
            $em->getRepository(Supply::class),
            $em->getRepository(Supplier::class),
            $em->getRepository(SupplyGroup::class),
            $em
        );

        $payload = (new ListSupplies($support))->payload();

        $this->assertGreaterThan(50, count($payload['supplies']));
        $selects = array_filter($logger->sql, fn(string $sql) => str_starts_with(ltrim($sql), 'SELECT'));
        // groups, supplies + back-ups (fetch-join), suppliers, and the three grouped helpers.
        $this->assertSame(6, count($selects), implode("\n", $logger->sql));
    }
}
