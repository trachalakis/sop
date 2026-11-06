<?php

declare(strict_types=1);

namespace Application\Actions\TakeOutApp;

use DateTimeImmutable;
use Domain\Entities\OrderEntryCancellation;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\OrderEntriesRepository;
use Domain\Repositories\OrderEntryCancellationsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateOrder
{
    public function __construct(
        private OrdersRepository $ordersRepository,
        private OrderEntriesRepository $orderEntriesRepository,
        private OrderEntryCancellationsRepository $orderEntryCancellationsRepository
    ) {}

    public function __invoke(Request $request, Response $response)
    {
        // POST only: the Vue Take-away app owns the editor; this is just its write. The body carries the lines that
        // changed: quantity, discount and its reason, and the cancellations to add (those without an id).
        $requestData = json_decode(file_get_contents('php://input'), true);

        $order = $this->ordersRepository->find($requestData['order']['id']);

        foreach ($requestData['order']['orderEntryGroups'] as $orderEntryGroup) {
            foreach ($orderEntryGroup['orderEntries'] as $entry) {
                $orderEntry = $this->orderEntriesRepository->find($entry['id']);
                $orderEntry->setQuantity(intval($entry['quantity']));
                $orderEntry->setDiscount(floatval($entry['discount']));
                $orderEntry->setDiscountReason($entry['discountReason']);

                $this->orderEntriesRepository->persist($orderEntry);

                foreach ($entry['orderEntryCancellations'] as $entryCancellation) {
                    if (!isset($entryCancellation['id'])) {
                        $cancellation = new OrderEntryCancellation();
                        $cancellation->setCreatedAt(new DateTimeImmutable);
                        $cancellation->setCancellationReason($entryCancellation['cancellationReason']);
                        $cancellation->setOrderEntry($orderEntry);

                        $this->orderEntryCancellationsRepository->persist($cancellation);

                        //if an order entry is cancelled reset its discount
                        $orderEntry->setDiscount(0);
                        $orderEntry->setDiscountReason('');
                    }
                }
            }
        }

        $this->ordersRepository->persist($order);

        $response->getBody()->write('ok');
        return $response;
    }
}
