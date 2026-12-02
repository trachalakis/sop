<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Orders;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Application\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\TakeOutRequestsRepository;
use Domain\Services\DefaultLanguage;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

/**
 * `GET /admin/api/orders/{id}` - the Orders drawer. {@see self::payload()} hydrates one order into lines, totals and a
 * history derived only from stored columns (no "tickets printed" / "voided by" lines: nothing stores them).
 * Times are ISO 8601 with the Athens offset, except `closed`, which is a prebuilt sentence.
 */
final class ShowOrder
{
    private const FALLBACK_NAME = '—';

    public function __construct(
        private OrdersRepository $orders,
        private TakeOutRequestsRepository $requests,
        private DefaultLanguage $defaultLanguage
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $id = RouteId::from($args['id'] ?? null);
        $payload = $id === null ? null : $this->payload($id, null);
        if ($payload === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η παραγγελία δεν βρέθηκε');
        }

        return JsonResponse::ok($response, $payload);
    }

    /** @return array<string, mixed>|null null when the id is unknown */
    public function payload(int $id, ?DateTimeInterface $now = null): ?array
    {
        $order = $this->orders->find($id);
        if ($order === null) {
            return null;
        }

        $zone = new DateTimeZone(ReportPeriod::TIMEZONE);
        $nowAthens = $now === null
            ? new DateTimeImmutable('now', $zone)
            : DateTimeImmutable::createFromInterface($now)->setTimezone($zone);
        $created = $order->getCreatedAt()->setTimezone($zone);
        $paidAt = $order->getPaidAt()?->setTimezone($zone);
        $cancelledAt = $order->getCancelledAt()?->setTimezone($zone);

        $voided = $cancelledAt !== null;
        $paid = !$voided && $order->isPaid();
        $status = $voided ? 'voided' : ($paid ? 'paid' : 'unpaid');
        $takeAway = $order->getTable() === null;

        $lines = [];
        foreach ($order->getOrderEntries() as $entry) {
            if ($entry->getQuantity() === 0) {
                continue;
            }
            $lines[] = [
                'qty' => $entry->getQuantity(),
                'name' => $this->lineName($entry),
                'note' => $this->note($entry),
                'money' => round($entry->getPrice(), 2),
            ];
        }

        $waiter = $order->getWaiter()?->getFullName() ?? '—';
        $people = $order->getAdults() + $order->getMinors();

        $history = [[
            'at' => $created->format(DATE_ATOM),
            'text' => $takeAway ? 'Άνοιξε η παραγγελία' : 'Άνοιξε από ' . $waiter,
            'tone' => 'muted',
        ]];

        if ($voided) {
            $closed = 'Ακυρώθηκε ' . $cancelledAt->format('H:i');
            $history[] = ['at' => $cancelledAt->format(DATE_ATOM), 'text' => 'Ακυρώθηκε', 'tone' => 'warn'];
        } elseif ($paid) {
            if ($paidAt !== null) {
                $closed = $paidAt->format('H:i') . ' · ' . max(0, intdiv($paidAt->getTimestamp() - $created->getTimestamp(), 60)) . ' min';
                $history[] = ['at' => $paidAt->format(DATE_ATOM), 'text' => 'Πληρώθηκε', 'tone' => 'ok'];
            } else {
                $closed = 'Πληρώθηκε';
                $history[] = ['at' => null, 'text' => 'Πληρώθηκε', 'tone' => 'ok'];
            }
        } else {
            $open = max(0, intdiv($nowAthens->getTimestamp() - $created->getTimestamp(), 60));
            $closed = 'ακόμη ανοιχτή · ' . $open . '′';
            $history[] = [
                'at' => null,
                'text' => $takeAway ? 'σε αναμονή παραλαβής' : 'ακόμη στο τραπέζι',
                'tone' => 'warn',
            ];
        }

        return [
            'no' => '#' . $order->getId(),
            'where' => $this->where($order, $takeAway, $people),
            'status' => $status,
            'waiter' => $waiter,
            'opened' => $created->format(DATE_ATOM),
            'closed' => $closed,
            'sizeLabel' => $takeAway ? 'Είδη' : 'Άτομα',
            'sizeValue' => $takeAway
                ? array_sum(array_column($lines, 'qty')) . ' είδη'
                : $people . ' ' . ($people === 1 ? 'άτομο' : 'άτομα'),
            'lines' => $lines,
            'total' => round($order->getPrice(), 2),
            'history' => $history,
        ];
    }

    private function where(Order $order, bool $takeAway, int $people): string
    {
        if ($takeAway) {
            $where = 'Παραλαβή' . ($order->getTicketNumber() !== null ? ' #' . $order->getTicketNumber() : '');
            $request = $this->requests->findAcceptedByOrders([$order])[$order->getId()] ?? null;
            $name = $request?->getCustomerName() ?? '';
            if ($name !== '') {
                $where .= ' · ' . $name;
            }

            return $where;
        }

        return '«' . $order->getTable()->getName() . '»' . ($people > 0 ? ' · ' . $people . ($people === 1 ? ' άτομο' : ' άτομα') : '');
    }

    private function lineName(OrderEntry $entry): string
    {
        try {
            $item = $entry->getMenuItem();
            $language = $this->defaultLanguage->language();
            $translation = $language !== null ? $item->getTranslationFor($language) : null;
            if ($translation === null) {
                $translation = $item->getTranslations()->first() ?: null;
            }
            $name = $translation?->getName() ?? '';

            return $name !== '' ? $name : self::FALLBACK_NAME;
        } catch (Throwable) {
            return self::FALLBACK_NAME;
        }
    }

    private function note(OrderEntry $entry): string
    {
        $parts = [];
        if (trim($entry->getNotes()) !== '') {
            $parts[] = trim($entry->getNotes());
        }
        foreach ($entry->getOrderEntryExtras() as $extra) {
            $parts[] = $extra->getName();
        }

        return implode(', ', $parts);
    }
}
