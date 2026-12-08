<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Domain\Entities\Order;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\DatabaseTestCase;

/** `POST /orders-app/api/orders/{id}/fire`. */
final class FireLinesTest extends DatabaseTestCase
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
    private function fire(int $orderId, ?array $body): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/orders-app/api/orders/' . $orderId . '/fire')
            ->withHeader('X-Requested-With', 'XMLHttpRequest');
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $this->em->clear();
        $response = $this->app->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    /** @return array{0: Order, 1: list<int>} held, held, fired, zero-quantity held lines */
    private function order(): array
    {
        $item = $this->item();
        $order = $this->openOrder($this->table(), [
            [$item, 1, ['held' => true]],
            [$item, 2, ['held' => true]],
            [$item, 1, ['held' => false]],
            [$item, 0, ['held' => true]],
        ]);
        $ids = array_map(fn($e) => $e->getId(), $order->getOrderEntries()->toArray());

        return [$order, $ids];
    }

    private function heldIds(int $orderId): array
    {
        $this->em->clear();
        $out = [];
        foreach ($this->em->find(Order::class, $orderId)->getOrderEntries() as $e) {
            if ($e->isHeld()) {
                $out[] = $e->getId();
            }
        }
        sort($out);

        return $out;
    }

    public function test_fire_one_line(): void
    {
        [$order, $ids] = $this->order();

        [$status, $body] = $this->fire($order->getId(), ['lineIds' => [$ids[0]]]);

        $this->assertSame(200, $status);
        $this->assertSame([$ids[0]], $body['printLineIds']);
        $this->assertSame([$ids[1], $ids[3]], $this->heldIds($order->getId()));
        $this->assertSame(2, $body['heldCount'], 'held units: the quantity-2 line');
    }

    public function test_fire_all_releases_every_live_held_line(): void
    {
        [$order, $ids] = $this->order();

        [$status, $body] = $this->fire($order->getId(), ['all' => true]);

        $this->assertSame(200, $status);
        $this->assertSame([$ids[0], $ids[1]], $body['printLineIds']);
        $this->assertSame([$ids[3]], $this->heldIds($order->getId()), 'a cancelled line is left as it was');
    }

    public function test_an_already_fired_id_is_still_answered(): void
    {
        [$order, $ids] = $this->order();
        $this->fire($order->getId(), ['lineIds' => [$ids[0]]]);

        [$status, $body] = $this->fire($order->getId(), ['lineIds' => [$ids[0], $ids[2]]]);

        $this->assertSame(200, $status);
        $this->assertSame([$ids[0], $ids[2]], $body['printLineIds']);
    }

    public function test_all_with_nothing_held_answers_an_empty_list(): void
    {
        $order = $this->openOrder($this->table(), [[$this->item(), 1, []]]);

        [$status, $body] = $this->fire($order->getId(), ['all' => true]);

        $this->assertSame(200, $status);
        $this->assertSame([], $body['printLineIds']);
    }

    public function test_a_foreign_line_is_422_and_nothing_changes(): void
    {
        [$order, $ids] = $this->order();
        $other = $this->openOrder($this->table(), [[$this->item(), 1, ['held' => true]]]);
        $foreign = $other->getOrderEntries()->first()->getId();

        [$status, $body] = $this->fire($order->getId(), ['lineIds' => [$ids[0], $foreign]]);

        $this->assertSame(422, $status);
        $this->assertSame('validation', $body['error']['code']);
        $this->assertSame([$ids[0], $ids[1], $ids[3]], $this->heldIds($order->getId()));
        $this->assertSame([$foreign], $this->heldIds($other->getId()));
    }

    public function test_malformed_bodies_are_422(): void
    {
        [$order] = $this->order();
        foreach ([[], ['lineIds' => []], ['lineIds' => 'x'], ['lineIds' => ['a']], ['all' => 'yes'], ['all' => false]] as $body) {
            [$status] = $this->fire($order->getId(), $body);
            $this->assertSame(422, $status, json_encode($body));
        }
    }

    public function test_closed_is_409_and_unknown_is_404(): void
    {
        [$order] = $this->order();
        $order->setStatus('CLOSED');
        $this->em->flush();

        [$status, $body] = $this->fire($order->getId(), ['all' => true]);
        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);

        [$status] = $this->fire(2000000000, ['all' => true]);
        $this->assertSame(404, $status);
    }
}
