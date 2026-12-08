<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\OrdersApp\Api\OrderWriter;
use Application\Services\Orders\OrderMoney;
use DateTimeImmutable;
use Domain\Entities\Order;
use Domain\Entities\OrderPayment;
use Domain\Entities\User;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\DatabaseTestCase;

/** The one write door (`OrderWriter::write`) and its first user, `PUT /orders-app/api/orders/{id}/guests`. */
final class OrderWriterTest extends DatabaseTestCase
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

    private function writer(): OrderWriter
    {
        return $this->container->get(OrderWriter::class);
    }

    /** @return array{0: int, 1: array} */
    private function guests(int $orderId, ?array $body): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/orders-app/api/orders/' . $orderId . '/guests')
            ->withHeader('X-Requested-With', 'XMLHttpRequest');
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $this->em->clear();
        $response = $this->app->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function stored(int $orderId): Order
    {
        $this->em->clear();

        return $this->em->find(Order::class, $orderId);
    }

    private function pay(Order $order, int $cents, ?int $family = null): void
    {
        $p = new OrderPayment();
        $p->setOrder($order);
        $p->setAmountCents($cents);
        $p->setMethod('cash');
        $p->setFamily($family);
        $p->setCreatedAt($this->athens('2037-05-05 20:30'));
        $order->addPayment($p);
        $this->em->persist($p);
        $this->em->flush();
    }

    public function test_guests_are_set_and_the_order_payload_is_the_answer(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(), 1, []]]);

        [$status, $body] = $this->guests($order->getId(), ['adults' => 4, 'children' => 2]);

        $this->assertSame(200, $status);
        $this->assertSame($order->getId(), $body['id']);
        $this->assertSame(4, $body['adults']);
        $this->assertSame(2, $body['children']);
        $stored = $this->stored($order->getId());
        $this->assertSame(4, $stored->getAdults());
        $this->assertSame(2, $stored->getMinors());
    }

    public function test_guest_bounds(): void
    {
        $order = $this->openOrder($this->table());
        $id = $order->getId();

        $this->assertSame(200, $this->guests($id, ['adults' => 0, 'children' => 1])[0]);
        $this->assertSame(200, $this->guests($id, ['adults' => 99, 'children' => 99])[0]);
        foreach ([
            [['adults' => 0, 'children' => 0], 'adults'],
            [['adults' => 100, 'children' => 0], 'adults'],
            [['adults' => 1, 'children' => 100], 'children'],
            [['adults' => -1, 'children' => 3], 'adults'],
            [['adults' => 'many', 'children' => 3], 'adults'],
            [['children' => 3], 'adults'],
        ] as [$body, $field]) {
            [$status, $answer] = $this->guests($id, $body);
            $this->assertSame(422, $status, json_encode($body));
            $this->assertArrayHasKey($field, $answer['error']['fields']);
        }
        $stored = $this->stored($id);
        $this->assertSame([99, 99], [$stored->getAdults(), $stored->getMinors()], 'a refused write changes nothing');
        $this->assertSame(400, $this->guests($id, null)[0], 'no JSON body');
    }

    public function test_unknown_take_away_closed_and_cancelled_orders_are_refused(): void
    {
        $item = $this->item();
        $takeAway = $this->openOrder($this->table(), [[$item, 1, []]]);
        $takeAway->setTable(null);
        $closed = $this->openOrder($this->table());
        $closed->setStatus('PAID');
        $cancelled = $this->openOrder($this->table());
        $cancelled->cancel($this->athens('2037-05-05 20:30'));
        $this->em->flush();
        $body = ['adults' => 3, 'children' => 0];

        [$status, $answer] = $this->guests(2147480000, $body);
        $this->assertSame([404, 'not_found'], [$status, $answer['error']['code']]);
        $this->assertSame(404, $this->guests($takeAway->getId(), $body)[0], 'a take-away order is not a table order');
        [$status, $answer] = $this->guests($closed->getId(), $body);
        $this->assertSame([409, 'closed'], [$status, $answer['error']['code']]);
        [$status, $answer] = $this->guests($cancelled->getId(), $body);
        $this->assertSame([409, 'closed'], [$status, $answer['error']['code']]);
        $this->assertSame(2, $this->stored($closed->getId())->getAdults(), 'nothing written');
    }

    public function test_is_paid_is_recomputed_from_the_money_on_every_write(): void
    {
        $item = $this->item(null, 'Gyros', 10.0);
        // Two families of 10.00 each; both lines wrongly ticked and no payment: the tick has nothing behind it.
        $order = $this->openOrder($this->table(), [[$item, 1, ['family' => 1]], [$item, 1, ['family' => 2]]]);
        foreach ($order->getOrderEntries() as $e) {
            $e->setIsPaid(true);
        }
        $this->em->flush();

        $this->guests($order->getId(), ['adults' => 2, 'children' => 0]);

        foreach ($this->stored($order->getId())->getOrderEntries() as $e) {
            $this->assertFalse($e->getIsPaid(), 'ticked with no payment: unticked');
        }

        // Family 1 pays its own 10.00: only family 1's line ticks.
        $this->pay($this->stored($order->getId()), 1000, 1);
        $this->guests($order->getId(), ['adults' => 2, 'children' => 0]);
        $entries = $this->stored($order->getId())->getOrderEntries();
        $byFamily = [];
        foreach ($entries as $e) {
            $byFamily[$e->getFamily()] = $e->getIsPaid();
        }
        $this->assertSame([1 => true, 2 => false], $byFamily);

        // The table is paid up in full: every line ticks.
        $this->pay($this->stored($order->getId()), 1000, 2);
        $this->guests($order->getId(), ['adults' => 2, 'children' => 0]);
        foreach ($this->stored($order->getId())->getOrderEntries() as $e) {
            $this->assertTrue($e->getIsPaid());
        }
        $this->assertSame(0, OrderMoney::of($this->stored($order->getId()))['due']);
    }

    public function test_work_receives_the_locked_order_now_the_session_user_and_extra_keys_reach_the_answer(): void
    {
        $order = $this->openOrder($this->table());
        $other = $this->openOrder($this->table());
        $seen = [];

        $result = $this->writer()->write($order->getId(), function (Order $o, DateTimeImmutable $now, User $user, ?Order $second) use (&$seen): array {
            $seen = [$o->getId(), $now->format('e'), $user->getFullName(), $second?->getId()];

            return ['printLines' => [1, 2]];
        }, $other->getId());

        $this->assertSame([$order->getId(), $other->getId()], [$seen[0], $seen[3]]);
        $this->assertSame('Europe/Athens', $seen[1]);
        $this->assertSame('Wendy Waiter', $seen[2]);
        $this->assertSame(['orderId' => $order->getId(), 'printLines' => [1, 2]], $result);

        $response = $this->writer()->respond(new \Slim\Psr7\Response(), $result);
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($order->getId(), $body['id']);
        $this->assertSame([1, 2], $body['printLines'], 'extra keys ride along with the payload');
    }

    public function test_a_refusal_comes_back_as_a_value_and_the_order_is_left_untouched(): void
    {
        $order = $this->openOrder($this->table());
        $id = $order->getId();

        $result = $this->writer()->write($id, function (Order $o): array {
            return ['refusal' => [409, 'changed', 'Άλλαξε', ['quantity' => 'x']]];
        });

        $this->assertSame(['refusal' => [409, 'changed', 'Άλλαξε', ['quantity' => 'x']]], $result);
        $response = $this->writer()->respond(new \Slim\Psr7\Response(), $result);
        $this->assertSame(409, $response->getStatusCode());
        $error = json_decode((string) $response->getBody(), true)['error'];
        $this->assertSame(['code' => 'changed', 'message' => 'Άλλαξε', 'fields' => ['quantity' => 'x']], $error);
        // The EntityManager is still usable after a refusal (an exception out of the transaction would have closed it).
        $this->assertTrue($this->em->isOpen());
        $this->assertSame(2, $this->stored($id)->getAdults());
    }

    public function test_a_missing_second_order_is_a_404_and_a_closed_second_order_a_409(): void
    {
        $order = $this->openOrder($this->table());
        $closed = $this->openOrder($this->table());
        $closed->setStatus('PAID');
        $this->em->flush();
        $ran = false;
        $work = function () use (&$ran): array {
            $ran = true;

            return [];
        };

        $this->assertSame(404, $this->writer()->write($order->getId(), $work, 2147480000)['refusal'][0]);
        $this->assertSame([409, 'closed'], array_slice($this->writer()->write($order->getId(), $work, $closed->getId())['refusal'], 0, 2));
        $this->assertFalse($ran, 'work never runs behind a refused guard');
    }

    public function test_new_lines_added_by_work_get_their_is_paid_computed_after_the_first_flush(): void
    {
        $item = $this->item(null, 'Gyros', 10.0);
        $order = $this->openOrder($this->table(), [[$item, 1, []]]);
        $this->pay($order, 1000);   // the table is paid up
        $id = $order->getId();
        $itemId = $item->getId();
        $this->em->clear();

        $this->writer()->write($id, function (Order $o) use ($itemId): array {
            $item = $this->em->find(\Domain\Entities\MenuItem::class, $itemId);
            $first = $o->getOrderEntries()[0];
            $line = new \Domain\Entities\OrderEntry();
            $line->setOrder($o);
            $line->setMenuItem($item);
            $line->setMenuItemPrice(5.0);
            $line->setQuantity(1);
            $line->setWeight(null);
            $line->setDiscount(0.0);
            $line->setDiscountReason(null);
            $line->setNotes('');
            $line->setFamily(1);
            $line->setTiming(1);
            $line->setIsPaid(true);                      // wrongly ticked: 5.00 is now owed
            $line->setOrderEntryGroup($first->getOrderEntryGroup());
            $line->setOrderEntryExtras([]);
            $line->setOrderEntryCancellations([]);
            $this->em->persist($line);
            $o->getOrderEntries()->add($line);

            return [];
        });

        $entries = $this->stored($id)->getOrderEntries();
        $ticks = [];
        foreach ($entries as $e) {
            $ticks[(int) round($e->getPrice() * 100)] = $e->getIsPaid();
        }
        $this->assertSame([1000 => false, 500 => false], $ticks, 'a new round raises the due, so no line stays ticked');
    }
}
