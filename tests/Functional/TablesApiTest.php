<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Tables\CreateTable;
use Application\Actions\Admin\Api\Tables\DeleteTable;
use Application\Actions\Admin\Api\Tables\ListTables;
use Application\Actions\Admin\Api\Tables\SortTables;
use Application\Actions\Admin\Api\Tables\UpdateTable;
use Domain\Entities\Table;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

final class TablesApiTest extends DatabaseTestCase
{
    private TablesRepository $tables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tables = $this->container->get(TablesRepository::class);
    }

    private function call(string $actionClass, string $method, string $path, ?array $body = null, array $args = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        return $this->container->get($actionClass)($request, new Response(), $args);
    }

    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true) ?? [];
    }

    private function makeTable(string $name, bool $active = true): Table
    {
        $table = new Table();
        $table->setName($name);
        $table->setIsActive($active);
        $table->setPosition($this->tables->nextPosition());
        $this->tables->persist($table);
        return $table;
    }

    private function unique(string $prefix): string
    {
        return $prefix . ' ' . bin2hex(random_bytes(3));
    }

    public function test_list_returns_tables_in_position_order(): void
    {
        $a = $this->makeTable($this->unique('ZZ'));
        $b = $this->makeTable($this->unique('AA'));

        $data = $this->json($this->call(ListTables::class, 'GET', '/admin/api/tables'));
        $names = array_column($data['tables'], 'name');
        $this->assertGreaterThan(array_search($a->getName(), $names), array_search($b->getName(), $names));
        $row = $data['tables'][array_search($a->getName(), $names)];
        $this->assertSame(['id', 'name', 'isActive', 'position'], array_keys($row));
        $this->assertIsInt($row['id']);
        $this->assertTrue($row['isActive']);
    }

    public function test_create_trims_name_and_returns_201(): void
    {
        $name = $this->unique('Νέο');
        $response = $this->call(CreateTable::class, 'POST', '/admin/api/tables', ['name' => "  {$name}  ", 'isActive' => true]);

        $this->assertSame(201, $response->getStatusCode());
        $table = $this->json($response)['table'];
        $this->assertSame($name, $table['name']);
        $this->assertTrue($table['isActive']);
        $this->assertNotNull($this->tables->find($table['id']));
    }

    public function test_create_rejects_blank_and_overlong_names(): void
    {
        $blank = $this->call(CreateTable::class, 'POST', '/admin/api/tables', ['name' => '   ']);
        $this->assertSame(422, $blank->getStatusCode());
        $this->assertSame('validation', $this->json($blank)['error']['code']);
        $this->assertArrayHasKey('name', $this->json($blank)['error']['fields']);

        $long = $this->call(CreateTable::class, 'POST', '/admin/api/tables', ['name' => str_repeat('α', 65)]);
        $this->assertSame(422, $long->getStatusCode());

        $noBody = $this->call(CreateTable::class, 'POST', '/admin/api/tables', null);
        $this->assertSame(400, $noBody->getStatusCode());
        $this->assertSame('bad_request', $this->json($noBody)['error']['code']);
    }

    public function test_create_duplicate_name_is_409_with_field(): void
    {
        $existing = $this->makeTable($this->unique('Dup'));
        $response = $this->call(CreateTable::class, 'POST', '/admin/api/tables', ['name' => $existing->getName()]);

        $this->assertSame(409, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('conflict', $error['code']);
        $this->assertArrayHasKey('name', $error['fields']);
    }

    public function test_update_changes_name_and_active_flag(): void
    {
        $table = $this->makeTable($this->unique('Upd'));
        $newName = $this->unique('Upd2');

        $response = $this->call(UpdateTable::class, 'PUT', '/admin/api/tables/' . $table->getId(), ['name' => $newName, 'isActive' => false], ['id' => (string) $table->getId()]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($newName, $this->json($response)['table']['name']);
        $this->assertFalse($this->json($response)['table']['isActive']);

        $only = $this->call(UpdateTable::class, 'PUT', '/admin/api/tables/' . $table->getId(), ['isActive' => true], ['id' => (string) $table->getId()]);
        $this->assertSame($newName, $this->json($only)['table']['name']);
        $this->assertTrue($this->json($only)['table']['isActive']);
    }

    public function test_update_unknown_id_is_404_and_duplicate_is_409(): void
    {
        $missing = $this->call(UpdateTable::class, 'PUT', '/admin/api/tables/999999', ['name' => 'x'], ['id' => '999999']);
        $this->assertSame(404, $missing->getStatusCode());

        $a = $this->makeTable($this->unique('A'));
        $b = $this->makeTable($this->unique('B'));
        $dup = $this->call(UpdateTable::class, 'PUT', '/admin/api/tables/' . $b->getId(), ['name' => $a->getName()], ['id' => (string) $b->getId()]);
        $this->assertSame(409, $dup->getStatusCode());
    }

    public function test_delete_returns_204_and_removes_row(): void
    {
        $table = $this->makeTable($this->unique('Del'));
        $id = $table->getId();

        $response = $this->call(DeleteTable::class, 'DELETE', '/admin/api/tables/' . $id, null, ['id' => (string) $id]);

        $this->assertSame(204, $response->getStatusCode());
        $this->em->clear();
        $this->assertNull($this->tables->find($id));
    }

    public function test_delete_table_with_orders_is_409(): void
    {
        $orders = $this->container->get(OrdersRepository::class);
        $order = $orders->findOneBy([]);
        if ($order === null || $order->getTable() === null) {
            $this->markTestSkipped('Need an order with a table.');
        }
        $id = $order->getTable()->getId();

        $response = $this->call(DeleteTable::class, 'DELETE', '/admin/api/tables/' . $id, null, ['id' => (string) $id]);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('conflict', $this->json($response)['error']['code']);
        $this->assertNotNull($this->tables->find($id));
    }

    public function test_sort_rewrites_positions_and_appends_unlisted_tables(): void
    {
        $a = $this->makeTable($this->unique('S1'));
        $b = $this->makeTable($this->unique('S2'));
        $c = $this->makeTable($this->unique('S3'));

        // Reverse b and a, leave c out, add an unknown id.
        $response = $this->call(SortTables::class, 'PUT', '/admin/api/tables/order', ['ids' => [$b->getId(), 999999, $a->getId()]]);
        $this->assertSame(204, $response->getStatusCode());

        $ordered = array_values(array_filter(
            $this->tables->findAllOrdered(),
            fn(Table $t) => in_array($t->getId(), [$a->getId(), $b->getId(), $c->getId()], true)
        ));
        $this->assertSame([$b->getId(), $a->getId(), $c->getId()], array_map(fn(Table $t) => $t->getId(), $ordered));
        $this->assertSame(1, $this->tables->findAllOrdered()[0]->getPosition());
    }

    public function test_sort_rejects_non_array_body(): void
    {
        $response = $this->call(SortTables::class, 'PUT', '/admin/api/tables/order', ['ids' => 'nope']);
        $this->assertSame(400, $response->getStatusCode());
    }

    public function test_create_rejects_non_string_name(): void
    {
        $response = $this->call(CreateTable::class, 'POST', '/admin/api/tables', ['name' => ['x']]);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($response)['error']['fields']);
    }

    public function test_sort_rejects_non_integer_ids(): void
    {
        $nested = $this->call(SortTables::class, 'PUT', '/admin/api/tables/order', ['ids' => [[5]]]);
        $this->assertSame(400, $nested->getStatusCode());

        $text = $this->call(SortTables::class, 'PUT', '/admin/api/tables/order', ['ids' => ['abc']]);
        $this->assertSame(400, $text->getStatusCode());
    }
}
