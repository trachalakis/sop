<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Domain\Entities\Order;
use Domain\Entities\OrderPayment;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Boots the real routes and sends one JSON API call; also a payment seeder. Needs `$this->container` and `$this->em`. */
trait ApiCalls
{
    private App $app;

    protected function bootApp(): void
    {
        AppFactory::setContainer($this->container);
        $this->app = AppFactory::create();
        (require __DIR__ . '/../../../app/routes.php')($this->app, $this->container);
    }

    /** @return array{0: int, 1: array} */
    protected function call(string $method, string $path, ?array $body = null): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)->withHeader('X-Requested-With', 'XMLHttpRequest');
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $this->em->clear();
        $response = $this->app->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    protected function reload(int $orderId): Order
    {
        $this->em->clear();

        return $this->em->find(Order::class, $orderId);
    }

    protected function pay(Order $order, int $cents, ?int $family): void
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

    /** @return array<int, bool> line id => is_paid column */
    protected function ticks(int $orderId): array
    {
        $out = [];
        foreach ($this->reload($orderId)->getOrderEntries() as $e) {
            $out[$e->getId()] = $e->getIsPaid();
        }
        ksort($out);   // the collection has no ORDER BY; assertSame compares key order too

        return $out;
    }

    /** The payload line with this id, from any round. */
    protected function lineIn(array $payload, int $lineId): ?array
    {
        foreach ($payload['rounds'] as $round) {
            foreach ($round['lines'] as $line) {
                if ($line['id'] === $lineId) {
                    return $line;
                }
            }
        }

        return null;
    }

    protected function cancellationRows(int $lineId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM order_entry_cancellations WHERE order_entry_id = ?', [$lineId]);
    }
}
