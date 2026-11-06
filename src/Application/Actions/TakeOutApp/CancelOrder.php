<?php

declare(strict_types=1);

namespace Application\Actions\TakeOutApp;

use Application\Actions\TakeOutApp\Api\ListData;
use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Repositories\EcrJobsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /take-out/api/orders/{id}/cancel`: cancel a whole OPEN take-away order, in one transaction.
 *
 *  - the order goes `CANCELLED` and is stamped (`Order::cancel()`); it leaves the open list, and both report services
 *    exclude it, so its money is never counted as a sale;
 *  - its fiscal job is voided (`pending`/`failed` -> `cancelled`, so the ECR poller never prints it). A job already
 *    `sent` is left as it is and the answer says `fiscalAlreadyIssued: true` -- the receipt exists, the cancel still
 *    goes through, and the owner is told to deal with it on the fiscal side;
 *  - stock is put back for every tracked item, mirroring what `TakeOutOrderFactory` took;
 *  - an accepted online request is left ACCEPTED (it is the history of what the customer asked for).
 *
 * 404 unless the id is an order with no table; 409 unless it is OPEN (already cancelled, or paid). The order row is
 * locked `FOR UPDATE` before the guard, so two concurrent cancels cannot both restore the stock. A refusal is a
 * returned value, never an exception out of the transaction (that would close the EntityManager).
 */
final class CancelOrder
{
    public function __construct(
        private EntityManager $em,
        private EcrJobsRepository $ecrJobs,
        private ListData $listData,
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $now = HoursSupport::now();

        $outcome = $this->em->wrapInTransaction(function () use ($id, $now): array {
            $order = $this->em->find(Order::class, $id, LockMode::PESSIMISTIC_WRITE);
            if ($order === null || $order->getTable() !== null) {
                return ['refusal' => [404, 'not_found', 'Η παραγγελία δεν βρέθηκε']];
            }
            if ($order->getStatus() === 'CANCELLED') {
                return ['refusal' => [409, 'conflict', 'Η παραγγελία έχει ήδη ακυρωθεί']];
            }
            if ($order->getStatus() !== 'OPEN') {
                return ['refusal' => [409, 'conflict', 'Η παραγγελία έχει ήδη εξοφληθεί']];
            }

            $order->cancel($now);

            $fiscalAlreadyIssued = false;
            $job = $this->ecrJobs->findByOrder($order);
            if ($job !== null) {
                if ($job->getStatus() === 'sent') {
                    $fiscalAlreadyIssued = true;
                } else {
                    $job->setStatus('cancelled');
                }
            }

            foreach ($order->getOrderEntries() as $entry) {
                $menuItem = $entry->getMenuItem();
                if ($menuItem !== null && $menuItem->getTrackAvailableQuantity()) {
                    $menuItem->setAvailableQuantity(($menuItem->getAvailableQuantity() ?? 0) + $entry->getQuantity());
                }
            }

            $this->em->flush();

            return ['fiscalAlreadyIssued' => $fiscalAlreadyIssued];
        });

        if (isset($outcome['refusal'])) {
            [$status, $code, $message] = $outcome['refusal'];

            return JsonResponse::error($response, $status, $code, $message);
        }

        return JsonResponse::ok($response, array_merge($this->listData->payload($now), [
            'fiscalAlreadyIssued' => $outcome['fiscalAlreadyIssued'],
        ]));
    }
}
