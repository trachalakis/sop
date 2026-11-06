<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\TakeOutApp\CancelOrder;
use Domain\Entities\EcrJob;
use Domain\Entities\MenuItem;
use Domain\Entities\Order;
use Domain\Entities\TakeOutRequest;
use Domain\Enums\TakeOutRequestStatus;
use Domain\Repositories\EcrJobsRepository;
use Domain\Repositories\OrdersRepository;
use Application\Services\TakeOutOrderFactory;
use DateTimeImmutable;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * Task 2 of the Take-away redesign: `POST /take-out/api/orders/{id}/cancel`.
 *
 * A cancel is one transaction: the order leaves the open list (status CANCELLED + cancelled_at), the pending fiscal
 * job is voided (a `sent` one is left alone and flagged), the stock the order took is put back, and an accepted
 * online request stays ACCEPTED.
 */
final class CancelTakeOutOrderTest extends DatabaseTestCase
{
    private function item(bool $tracked = true, int $stock = 10): MenuItem
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Gyros', 6.5);
        $item->setTrackAvailableQuantity($tracked);
        $item->setAvailableQuantity($tracked ? $stock : null);
        $this->em->flush();

        return $item;
    }

    /** Created through the factory, so the stock is taken exactly as a real order takes it. */
    private function order(MenuItem $item, int $quantity = 3, bool $paid = false): Order
    {
        $waiter = StaffEntitiesTest::makeUser($this->em, 'Till', 'till-' . bin2hex(random_bytes(4)) . '@example.test');

        return $this->container->get(TakeOutOrderFactory::class)->create([[
            'menuItem' => $item,
            'menuItemPrice' => 6.5,
            'quantity' => $quantity,
            'timing' => 1,
            'notes' => '',
            'weight' => null,
            'extras' => [],
        ]], '', $waiter, $paid);
    }

    private function cancel(int $id): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/take-out/api/orders/' . $id . '/cancel');

        return $this->container->get(CancelOrder::class)($request, new Response(), ['id' => (string) $id]);
    }

    private function body(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    private function ecrJob(Order $order): EcrJob
    {
        $job = $this->container->get(EcrJobsRepository::class)->findByOrder($order);
        $this->assertNotNull($job);

        return $job;
    }

    public function test_cancelling_an_open_order_voids_the_pending_fiscal_job_and_restores_stock(): void
    {
        $item = $this->item(true, 10);
        $order = $this->order($item, 3);
        $id = $order->getId();
        $itemId = $item->getId();
        $this->assertSame(7, $item->getAvailableQuantity(), 'the factory took the stock');
        $this->assertSame('pending', $this->ecrJob($order)->getStatus());

        $response = $this->cancel($id);
        $body = $this->body($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($body['fiscalAlreadyIssued']);
        $this->assertSame(['serverNow', 'dayLabel', 'summary', 'orders', 'requests', 'fiscalAlreadyIssued'], array_keys($body));
        $this->assertNotContains($id, array_column($body['orders'], 'id'), 'the refreshed payload no longer lists it');

        $this->em->clear();
        $order = $this->em->find(Order::class, $id);
        $this->assertSame('CANCELLED', $order->getStatus());
        $this->assertNotNull($order->getCancelledAt());
        $this->assertNotContains($id, array_map(fn (Order $o) => $o->getId(), $this->container->get(OrdersRepository::class)->findActiveTakeOutOrders()));
        $this->assertSame('cancelled', $this->ecrJob($order)->getStatus());
        $this->assertNotContains($this->ecrJob($order)->getId(), array_map(fn (EcrJob $j) => $j->getId(), $this->container->get(EcrJobsRepository::class)->findPending()));
        $this->assertSame(10, $this->em->find(MenuItem::class, $itemId)->getAvailableQuantity());
    }

    public function test_an_untracked_item_is_left_alone(): void
    {
        $item = $this->item(false);
        $order = $this->order($item, 2);
        $itemId = $item->getId();

        $this->assertSame(200, $this->cancel($order->getId())->getStatusCode());

        $this->em->clear();
        $this->assertNull($this->em->find(MenuItem::class, $itemId)->getAvailableQuantity());
    }

    public function test_a_fiscal_job_already_sent_is_left_and_flagged_but_the_cancel_still_happens(): void
    {
        $order = $this->order($this->item());
        $id = $order->getId();
        $job = $this->ecrJob($order);
        $job->setStatus('sent');
        $this->em->flush();

        $response = $this->cancel($id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->body($response)['fiscalAlreadyIssued']);

        $this->em->clear();
        $this->assertSame('CANCELLED', $this->em->find(Order::class, $id)->getStatus());
        $this->assertSame('sent', $this->ecrJob($this->em->find(Order::class, $id))->getStatus());
    }

    public function test_a_failed_fiscal_job_is_voided_too(): void
    {
        $order = $this->order($this->item());
        $this->ecrJob($order)->setStatus('failed');
        $this->em->flush();

        $this->assertFalse($this->body($this->cancel($order->getId()))['fiscalAlreadyIssued']);

        $this->em->clear();
        $this->assertSame('cancelled', $this->ecrJob($this->em->find(Order::class, $order->getId()))->getStatus());
    }

    public function test_an_order_with_no_fiscal_job_still_cancels(): void
    {
        $order = $this->order($this->item());
        $job = $this->ecrJob($order);
        $this->em->remove($job);
        $this->em->flush();

        $response = $this->cancel($order->getId());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($this->body($response)['fiscalAlreadyIssued']);
    }

    public function test_an_accepted_online_request_stays_accepted(): void
    {
        $order = $this->order($this->item());
        $request = new TakeOutRequest();
        $request->setCreatedAt(new DateTimeImmutable());
        $request->setToken(bin2hex(random_bytes(16)));
        $request->setCustomerName('Μαρία Παπά');
        $request->setCustomerPhone('6900000002');
        $request->setNotes('');
        $request->setStatus(TakeOutRequestStatus::Accepted);
        $request->setEtaMinutes(null);
        $request->setRespondedAt(new DateTimeImmutable());
        $request->setOrder($order);
        $request->setEntries([]);
        $this->em->persist($request);
        $this->em->flush();
        $requestId = $request->getId();

        $this->assertSame(200, $this->cancel($order->getId())->getStatusCode());

        $this->em->clear();
        $this->assertSame(TakeOutRequestStatus::Accepted, $this->em->find(TakeOutRequest::class, $requestId)->getStatus());
    }

    public function test_an_unknown_id_is_a_404(): void
    {
        $response = $this->cancel(2147483000);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not_found', $this->body($response)['error']['code']);
    }

    public function test_an_order_with_a_table_is_a_404_and_is_not_touched(): void
    {
        $order = $this->order($this->item());
        $id = $order->getId();
        $table = new \Domain\Entities\Table();
        $table->setName('T-' . bin2hex(random_bytes(3)));
        $table->setIsActive(true);
        $this->em->persist($table);
        $order->setTable($table);
        $this->em->flush();

        $this->assertSame(404, $this->cancel($id)->getStatusCode());

        $this->em->clear();
        $this->assertSame('OPEN', $this->em->find(Order::class, $id)->getStatus());
    }

    public function test_cancelling_twice_is_a_409_and_restores_stock_only_once(): void
    {
        $item = $this->item(true, 10);
        $order = $this->order($item, 3);
        $id = $order->getId();
        $itemId = $item->getId();

        $this->assertSame(200, $this->cancel($id)->getStatusCode());
        $second = $this->cancel($id);

        $this->assertSame(409, $second->getStatusCode());
        $this->assertSame('conflict', $this->body($second)['error']['code']);
        $this->em->clear();
        $this->assertSame(10, $this->em->find(MenuItem::class, $itemId)->getAvailableQuantity());
    }

    public function test_a_paid_order_is_a_409_and_is_not_touched(): void
    {
        $item = $this->item(true, 10);
        $order = $this->order($item, 3, true);
        $id = $order->getId();
        $itemId = $item->getId();

        $response = $this->cancel($id);

        $this->assertSame(409, $response->getStatusCode());
        $this->em->clear();
        $this->assertSame('CLOSED', $this->em->find(Order::class, $id)->getStatus());
        $this->assertNull($this->em->find(Order::class, $id)->getCancelledAt());
        $this->assertSame(7, $this->em->find(MenuItem::class, $itemId)->getAvailableQuantity());
    }

    public function test_the_route_is_registered_under_the_json_api_prefix(): void
    {
        $container = $GLOBALS['test_container'];
        \Slim\Factory\AppFactory::setContainer($container);
        $app = \Slim\Factory\AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        $found = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $found[] = $method . ' ' . $route->getPattern();
            }
        }

        $this->assertContains('POST /take-out/api/orders/{id:[0-9]+}/cancel', $found);
    }
}
