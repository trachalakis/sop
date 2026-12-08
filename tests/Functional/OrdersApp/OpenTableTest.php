<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\OrdersApp\Api\OpenTable;
use Application\Actions\UsersApp\Api\HoursSupport;
use DI\Container;
use DI\ContainerBuilder;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\Reservation;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;
use Tests\Support\QueryLog;

/** `POST /orders-app/api/orders`, through the real routes and middleware as a webmaster. */
final class OpenTableTest extends DatabaseTestCase
{
    use OrdersFixtures;

    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        AppFactory::setContainer($this->container);
        $this->app = AppFactory::create();
        (require __DIR__ . '/../../../app/routes.php')($this->app, $this->container);
        $this->waiter('Wendy Waiter');
    }

    /** @return array{0: int, 1: array} */
    private function send(string $method, string $path, ?array $body = null, bool $header = true): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($header) {
            $request = $request->withHeader('X-Requested-With', 'XMLHttpRequest');
        }
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $this->em->clear();
        $response = $this->app->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function open(array $body): array
    {
        return $this->send('POST', '/orders-app/api/orders', $body);
    }

    private function ordersOn(int $tableId): array
    {
        $this->em->clear();

        return $this->em->getRepository(Order::class)->findBy(['table' => $tableId]);
    }

    private function aroundNow(string $modifier): string
    {
        return HoursSupport::now()->modify($modifier)->format('Y-m-d H:i:s');
    }

    public function test_opening_a_free_table_answers_201_with_the_order_payload(): void
    {
        $table = $this->table();

        [$status, $body] = $this->open(['tableId' => $table->getId(), 'adults' => 2, 'children' => 1]);

        $this->assertSame(201, $status);
        $this->assertSame(
            ['serverNow', 'id', 'table', 'adults', 'children', 'seatedAt', 'state', 'status', 'waiter', 'reservation', 'total', 'paid', 'due', 'heldCount', 'itemCount', 'nextRound', 'billPrintedAt', 'families', 'split', 'rounds', 'payments'],
            array_keys($body),
        );
        $this->assertSame(['id' => $table->getId(), 'name' => $table->getName()], $body['table']);
        $this->assertSame(2, $body['adults']);
        $this->assertSame(1, $body['children']);
        $this->assertSame('seated', $body['state']);
        $this->assertSame('Wendy Waiter', $body['waiter']);
        $this->assertSame(0, $body['total']);
        $this->assertSame(1, $body['nextRound']);

        $orders = $this->ordersOn($table->getId());
        $this->assertCount(1, $orders);
        $order = $orders[0];
        $this->assertSame($body['id'], $order->getId());
        $this->assertSame('OPEN', $order->getStatus());
        $this->assertSame('Wendy Waiter', $order->getWaiter()->getFullName());
        $this->assertNull($order->getEmployee());
        $this->assertNull($order->getPaidAt());
        $this->assertNull($order->getCancelledAt());
        $this->assertNull($order->getReservation());
        $this->assertSame('', $order->getNotes());
        $this->assertNotSame('', $order->getUuid());
    }

    public function test_the_new_order_is_on_the_board_and_the_table_leaves_the_free_list(): void
    {
        $table = $this->table();
        [, $body] = $this->open(['tableId' => $table->getId(), 'adults' => 1, 'children' => 0]);

        [$status, $board] = $this->send('GET', '/orders-app/api/data');

        $this->assertSame(200, $status);
        $this->assertContains($body['id'], array_column($board['orders'], 'id'));
        $this->assertNotContains($table->getId(), array_column($board['freeTables'], 'id'));
    }

    public function test_an_occupied_table_is_a_409_taken_and_nothing_is_created(): void
    {
        $table = $this->table();
        $this->open(['tableId' => $table->getId(), 'adults' => 2, 'children' => 0]);

        [$status, $body] = $this->open(['tableId' => $table->getId(), 'adults' => 3, 'children' => 0]);

        $this->assertSame(409, $status);
        $this->assertSame('taken', $body['error']['code']);
        $this->assertCount(1, $this->ordersOn($table->getId()));
    }

    public function test_a_closed_or_cancelled_order_does_not_occupy_the_table(): void
    {
        $table = $this->table();
        $closed = $this->openOrder($table);
        $closed->setStatus('PAID');
        $cancelled = $this->openOrder($table);
        $cancelled->cancel($this->athens('2037-05-05 20:30'));
        $this->em->flush();

        [$status] = $this->open(['tableId' => $table->getId(), 'adults' => 1, 'children' => 0]);

        $this->assertSame(201, $status);
    }

    public function test_bad_input_is_a_422_with_fields_and_writes_nothing(): void
    {
        $table = $this->table();
        $parked = $this->table('P', false);
        $id = $table->getId();

        $cases = [
            'inactive table' => [['tableId' => $parked->getId(), 'adults' => 2, 'children' => 0], 'tableId'],
            'unknown table' => [['tableId' => 2147480000, 'adults' => 2, 'children' => 0], 'tableId'],
            'missing table' => [['adults' => 2, 'children' => 0], 'tableId'],
            'garbage table' => [['tableId' => 'abc', 'adults' => 2, 'children' => 0], 'tableId'],
            'nobody' => [['tableId' => $id, 'adults' => 0, 'children' => 0], 'adults'],
            '100 adults' => [['tableId' => $id, 'adults' => 100, 'children' => 0], 'adults'],
            '100 children' => [['tableId' => $id, 'adults' => 1, 'children' => 100], 'children'],
            'negative adults' => [['tableId' => $id, 'adults' => -1, 'children' => 2], 'adults'],
            'fractional adults' => [['tableId' => $id, 'adults' => 1.5, 'children' => 0], 'adults'],
            'missing adults' => [['tableId' => $id, 'children' => 2], 'adults'],
            'garbage reservation' => [['tableId' => $id, 'adults' => 1, 'children' => 0, 'reservationId' => 'x'], 'reservationId'],
        ];
        foreach ($cases as $label => [$body, $field]) {
            [$status, $answer] = $this->open($body);
            $this->assertSame(422, $status, $label);
            $this->assertSame('validation', $answer['error']['code'], $label);
            $this->assertArrayHasKey($field, $answer['error']['fields'], $label);
        }
        $this->assertSame([], $this->ordersOn($id));
        $this->assertSame([], $this->ordersOn($parked->getId()));
    }

    public function test_the_bounds_themselves_are_accepted(): void
    {
        $a = $this->table();
        $b = $this->table();
        $c = $this->table();

        $this->assertSame(201, $this->open(['tableId' => $a->getId(), 'adults' => 99, 'children' => 99])[0]);
        $this->assertSame(201, $this->open(['tableId' => $b->getId(), 'adults' => 0, 'children' => 1])[0]);
        $this->assertSame(201, $this->open(['tableId' => $c->getId(), 'adults' => '4', 'children' => '0'])[0], 'digit strings are whole numbers');
    }

    public function test_a_write_without_the_ajax_header_is_refused_and_a_non_json_body_is_a_400(): void
    {
        $table = $this->table();

        [$status, $body] = $this->send('POST', '/orders-app/api/orders', ['tableId' => $table->getId(), 'adults' => 1, 'children' => 0], false);
        $this->assertSame(403, $status, 'the Authentication middleware refuses an API write with no X-Requested-With');
        $this->assertSame('forbidden', $body['error']['code']);
        $this->assertSame([], $this->ordersOn($table->getId()));

        [$status] = $this->send('POST', '/orders-app/api/orders');
        $this->assertSame(400, $status);
    }

    public function test_the_advisory_table_lock_is_taken_inside_the_transaction_before_the_open_order_read(): void
    {
        $table = $this->table();
        $log = new QueryLog($this->em);
        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../../app/settings.php')($builder);
        (require __DIR__ . '/../../../app/dependencies.php')($builder);
        $container = $builder->build();
        $logging = $log->em();
        $container->set(EntityManager::class, $logging);
        (new \ReflectionProperty($logging->getConnection(), 'transactionNestingLevel'))->setValue($logging->getConnection(), 1);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/x')
            ->withParsedBody(['tableId' => $table->getId(), 'adults' => 2, 'children' => 0]);
        $response = $container->get(OpenTable::class)($request, new Response());

        $this->assertSame(201, $response->getStatusCode());
        $lock = $read = null;
        foreach ($log->sql as $i => $sql) {
            if ($lock === null && str_contains($sql, 'pg_advisory_xact_lock')) {
                $lock = $i;
            }
            if ($read === null && str_contains($sql, 'FROM orders o0_') && str_contains($sql, "o0_.status = 'OPEN'")) {
                $read = $i;
            }
        }
        $this->assertNotNull($lock, "takes pg_advisory_xact_lock:\n" . $log->dump());
        $this->assertSame('SELECT pg_advisory_xact_lock(?, ?)', $log->sql[$lock], 'the exclusive form');
        $this->assertSame(2, $log->levels[$lock], 'inside the transaction the action opened');
        $this->assertNotNull($read, "and reads the open order:\n" . $log->dump());
        $this->assertLessThan($read, $lock, 'the lock comes before the "is it taken?" read');
    }

    // ------------------------------------------------------------------------------- the reservation link

    public function test_opening_with_a_candidate_links_it_marks_it_arrived_and_shows_it_on_the_order(): void
    {
        $table = $this->table();
        $booking = $this->booking('Smith', $this->aroundNow('+10 minutes'), [$table->getName()]);

        [$status, $body] = $this->open(['tableId' => $table->getId(), 'adults' => 2, 'children' => 0, 'reservationId' => $booking->getId()]);

        $this->assertSame(201, $status);
        $this->assertSame($booking->getId(), $body['reservation']['id']);
        $this->assertSame('Smith', $body['reservation']['name']);
        $this->assertMatchesRegularExpression('/^\d\d:\d\d$/', $body['reservation']['time']);
        $this->em->clear();
        $stored = $this->em->find(Reservation::class, $booking->getId());
        $this->assertSame('arrived', $stored->getStatus());
        $this->assertSame([$table->getName()], $stored->getTables());
        $this->assertSame($body['id'], $this->em->getRepository(Order::class)->findOneBy(['reservation' => $stored])->getId());
    }

    public function test_a_table_less_booking_gets_this_tables_name(): void
    {
        $table = $this->table();
        $booking = $this->booking('Loose', $this->aroundNow('-20 minutes'), []);

        [$status] = $this->open(['tableId' => $table->getId(), 'adults' => 2, 'children' => 0, 'reservationId' => $booking->getId()]);

        $this->assertSame(201, $status);
        $this->em->clear();
        $this->assertSame([$table->getName()], $this->em->find(Reservation::class, $booking->getId())->getTables());
    }

    public function test_a_booking_naming_other_tables_is_a_422_and_nothing_is_written(): void
    {
        $table = $this->table();
        $booking = $this->booking('Elsewhere', $this->aroundNow('+5 minutes'), ['not-this-table']);

        [$status, $body] = $this->open(['tableId' => $table->getId(), 'adults' => 2, 'children' => 0, 'reservationId' => $booking->getId()]);

        $this->assertSame(422, $status);
        $this->assertArrayHasKey('reservationId', $body['error']['fields']);
        $this->assertSame([], $this->ordersOn($table->getId()));
        $this->em->clear();
        $stored = $this->em->find(Reservation::class, $booking->getId());
        $this->assertSame('pending', $stored->getStatus());
        $this->assertSame(['not-this-table'], $stored->getTables());
    }

    public function test_non_candidates_are_refused_whatever_the_reason(): void
    {
        $table = $this->table();
        $name = $table->getName();
        $far = $this->booking('Far', $this->aroundNow('+90 minutes'), [$name]);
        $cancelled = $this->booking('Cx', $this->aroundNow('+5 minutes'), [$name], 'cancelled');
        $noShow = $this->booking('Ns', $this->aroundNow('+5 minutes'), [$name], 'no_show');
        $held = $this->booking('Held', $this->aroundNow('+5 minutes'), [$name]);
        $holder = $this->openOrder($this->table());
        $holder->setReservation($held);
        $this->em->flush();

        foreach (['far' => $far, 'cancelled' => $cancelled, 'no-show' => $noShow, 'held by another order' => $held] as $label => $booking) {
            [$status] = $this->open(['tableId' => $table->getId(), 'adults' => 2, 'children' => 0, 'reservationId' => $booking->getId()]);
            $this->assertSame(422, $status, $label);
        }
        [$status] = $this->open(['tableId' => $table->getId(), 'adults' => 2, 'children' => 0, 'reservationId' => 2147480000]);
        $this->assertSame(422, $status, 'unknown booking');
        $this->assertSame([], $this->ordersOn($table->getId()));
    }

    public function test_opening_without_a_booking_leaves_other_bookings_alone(): void
    {
        $table = $this->table();
        $booking = $this->booking('Waiting', $this->aroundNow('+5 minutes'), [$table->getName()]);

        [$status, $body] = $this->open(['tableId' => $table->getId(), 'adults' => 2, 'children' => 0]);

        $this->assertSame(201, $status);
        $this->assertNull($body['reservation']);
        $this->em->clear();
        $this->assertSame('pending', $this->em->find(Reservation::class, $booking->getId())->getStatus());
    }

    public function test_a_reservation_id_of_null_is_the_same_as_none(): void
    {
        $table = $this->table();

        [$status, $body] = $this->open(['tableId' => $table->getId(), 'adults' => 2, 'children' => 0, 'reservationId' => null]);

        $this->assertSame(201, $status);
        $this->assertNull($body['reservation']);
    }
}
