<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\GraphQl\Types\AdminQueryType;
use Application\GraphQl\Types\MutationType;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\TablesRepository;
use Domain\Repositories\UsersRepository;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Tests\Support\DatabaseTestCase;

final class OrderMutationsTest extends DatabaseTestCase
{
    private function execute(string $query, array $vars = []): array
    {
        $schema = new Schema([
            'query' => new AdminQueryType(),
            'mutation' => new MutationType(),
        ]);
        return GraphQL::executeQuery($schema, $query, null, $this->container, $vars)->toArray();
    }

    private function loginAsWaiter(): void
    {
        // The mutations read $_SESSION['user']; set it to an active terminal/webmaster user.
        $users = $this->container->get(UsersRepository::class)->findBy(['isActive' => true]);
        foreach ($users as $user) {
            foreach ($user->getRoles() as $role) {
                if (in_array($role->getName(), ['terminal', 'webmaster'], true)) {
                    $_SESSION['user'] = $user;
                    return;
                }
            }
        }
        $this->markTestSkipped('No active terminal/webmaster user available.');
    }

    public function test_create_order_persists_and_returns_order(): void
    {
        $this->loginAsWaiter();

        $table = $this->container->get(TablesRepository::class)->findAll()[0] ?? null;
        $menuItem = $this->container->get(MenuItemsRepository::class)->findOneBy(['isActive' => true]);
        if ($table === null || $menuItem === null) {
            $this->markTestSkipped('Need at least one table and one active menu item.');
        }

        $input = [
            'table' => ['id' => $table->getId()],
            'reservationId' => null,
            'adults' => 2,
            'minors' => 0,
            'notes' => 'phpunit test order',
            'orderEntries' => [[
                'menuItem' => ['id' => $menuItem->getId()],
                'quantity' => 1,
                'family' => 1,
                'timing' => 1,
                'notes' => '',
                'weight' => 0,
                'orderEntryExtras' => [],
            ]],
        ];

        $result = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id status adults } }',
            ['i' => $input]
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertSame('OPEN', $result['data']['createOrder']['status']);
        $this->assertSame(2, $result['data']['createOrder']['adults']);
    }

    public function test_create_order_without_authorized_user_errors(): void
    {
        $_SESSION = []; // no user

        $result = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id } }',
            ['i' => ['table' => ['id' => 1], 'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '', 'orderEntries' => []]]
        );

        $this->assertNull($result['data']['createOrder'] ?? null);
        $this->assertNotEmpty($result['errors'] ?? [], 'expected a GraphQL error');
        $this->assertStringContainsString('Unauthorized', $result['errors'][0]['message']);
    }

    public function test_update_order_changes_cover_counts(): void
    {
        $this->loginAsWaiter();

        // Reuse createOrder to make a fresh order to update (kept inside the test transaction).
        $table = $this->container->get(TablesRepository::class)->findAll()[0] ?? null;
        $menuItem = $this->container->get(MenuItemsRepository::class)->findOneBy(['isActive' => true]);
        if ($table === null || $menuItem === null) {
            $this->markTestSkipped('Need a table and an active menu item.');
        }

        $created = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id } }',
            ['i' => [
                'table' => ['id' => $table->getId()],
                'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '',
                'orderEntries' => [[
                    'menuItem' => ['id' => $menuItem->getId()],
                    'quantity' => 1, 'family' => 1, 'timing' => 1, 'notes' => '', 'weight' => 0,
                    'orderEntryExtras' => [],
                ]],
            ]]
        );
        $orderId = $created['data']['createOrder']['id'];

        $result = $this->execute(
            'mutation($i: Json!) { updateOrder(input: $i) { id adults minors } }',
            ['i' => [
                'order' => [
                    'id' => $orderId,
                    'table' => ['id' => $table->getId()],
                    'adults' => 4,
                    'minors' => 2,
                    'orderEntryGroups' => [],
                ],
                'newOrderEntryGroup' => ['notes' => '', 'orderEntries' => []],
            ]]
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertSame(4, $result['data']['updateOrder']['adults']);
        $this->assertSame(2, $result['data']['updateOrder']['minors']);
    }

    public function test_transfer_order_entry_moves_entry_to_target_order(): void
    {
        $this->loginAsWaiter();

        $tables = $this->container->get(TablesRepository::class)->findAll();
        $menuItem = $this->container->get(MenuItemsRepository::class)->findOneBy(['isActive' => true]);
        if (count($tables) < 2 || $menuItem === null) {
            $this->markTestSkipped('Need two tables and an active menu item.');
        }

        // Source order with one entry.
        $source = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id orderEntries { id } } }',
            ['i' => [
                'table' => ['id' => $tables[0]->getId()],
                'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '',
                'orderEntries' => [[
                    'menuItem' => ['id' => $menuItem->getId()],
                    'quantity' => 1, 'family' => 1, 'timing' => 1, 'notes' => '', 'weight' => 0,
                    'orderEntryExtras' => [],
                ]],
            ]]
        );
        $entryId = $source['data']['createOrder']['orderEntries'][0]['id'];

        // Target order (empty).
        $target = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id } }',
            ['i' => [
                'table' => ['id' => $tables[1]->getId()],
                'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '',
                'orderEntries' => [],
            ]]
        );
        $targetId = $target['data']['createOrder']['id'];

        $result = $this->execute(
            'mutation($i: Json!) { transferOrderEntry(input: $i) { id } }',
            ['i' => ['orderEntryId' => $entryId, 'targetOrderId' => $targetId]]
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertSame((string) $targetId, (string) $result['data']['transferOrderEntry']['id']);
    }

    public function test_process_payment_marks_entries_paid(): void
    {
        $this->loginAsWaiter();

        $table = $this->container->get(TablesRepository::class)->findAll()[0] ?? null;
        $menuItem = $this->container->get(MenuItemsRepository::class)->findOneBy(['isActive' => true]);
        if ($table === null || $menuItem === null) {
            $this->markTestSkipped('Need a table and an active menu item.');
        }

        $created = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id orderEntries { id isPaid } } }',
            ['i' => [
                'table' => ['id' => $table->getId()],
                'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '',
                'orderEntries' => [[
                    'menuItem' => ['id' => $menuItem->getId()],
                    'quantity' => 1, 'family' => 1, 'timing' => 1, 'notes' => '', 'weight' => 0,
                    'orderEntryExtras' => [],
                ]],
            ]]
        );
        $orderId = $created['data']['createOrder']['id'];
        $entryId = $created['data']['createOrder']['orderEntries'][0]['id'];

        $result = $this->execute(
            'mutation($i: Json!) { processPayment(input: $i) { id status } }',
            ['i' => ['orderId' => $orderId, 'orderEntries' => [['id' => $entryId]]]]
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        // Single entry, now paid → the order should be PAID.
        $this->assertSame('PAID', $result['data']['processPayment']['status']);
    }

    public function test_create_print_job_returns_true_and_persists(): void
    {
        $this->loginAsWaiter();

        $before = count($this->container->get(\Domain\Repositories\PrintJobsRepository::class)->findAll());

        $result = $this->execute(
            'mutation($p: String!, $x: String!) { createPrintJob(printer: $p, xml: $x) }',
            ['p' => 'Test Printer', 'x' => '<epos-print/>']
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertTrue($result['data']['createPrintJob']);

        $after = count($this->container->get(\Domain\Repositories\PrintJobsRepository::class)->findAll());
        $this->assertSame($before + 1, $after);
    }
}
