<?php

declare(strict_types=1);

namespace Application\Actions\TakeOutApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Serializers\TakeOutRequestSerializer;
use Application\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Entities\Order;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\TakeOutRequestsRepository;
use IntlDateFormatter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /take-out/api/data`: everything the Take-away screen draws -- the open take-out orders (the money still owed),
 * and the online requests waiting to be accepted. The page's props are this same payload, so first paint and every
 * later refresh cannot disagree.
 *
 * A take-out order is the shared `Order` with no table. `owedTotal` is the sum of `Order::getPrice()` over exactly the
 * rows listed and `owedCount` their count, so the summary can never disagree with the list under it. Every timestamp
 * is ISO 8601 with the Athens offset; "now" is built in Athens (nothing sets PHP's default zone).
 */
final class ListData
{
    private const DAY_LABEL_PATTERN = 'EEEE d MMMM';

    public function __construct(
        private OrdersRepository $orders,
        private TakeOutRequestsRepository $requests,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    public function payload(?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? new DateTimeImmutable('now', HoursSupport::zone()));

        $orders = $this->orders->findActiveTakeOutOrders();
        $accepted = $this->requests->findAcceptedByOrders($orders);

        $rows = [];
        $owedTotal = 0.0;
        foreach ($orders as $order) {
            $total = $order->getPrice();
            $owedTotal += $total;
            $request = $accepted[$order->getId()] ?? null;
            $rows[] = [
                'id' => $order->getId(),
                'number' => $order->getTicketNumber(),
                'itemsText' => self::itemsText($order),
                'total' => $total,
                'createdAt' => HoursSupport::iso($order->getCreatedAt()),
                'note' => self::note($order),
                'fromRequest' => $request !== null,
                'customerName' => $request?->getCustomerName(),
            ];
        }

        return [
            'serverNow' => $now->format('c'),
            'dayLabel' => self::dayLabel($now),
            'summary' => ['owedTotal' => round($owedTotal, 1), 'owedCount' => count($rows)],
            'orders' => $rows,
            'requests' => array_map(
                TakeOutRequestSerializer::row(...),
                $this->requests->findPending(),
            ),
        ];
    }

    /** "2× Burger (Cheese, Bacon), 1× Cola": quantity, name, and the chosen options of each line. */
    private static function itemsText(Order $order): string
    {
        $lines = [];
        foreach ($order->getOrderEntries() as $entry) {
            $name = $entry->getMenuItem()->getTranslation('el')?->getName() ?? '';
            $extras = [];
            foreach ($entry->getOrderEntryExtras() as $extra) {
                $extras[] = $extra->getName();
            }
            $lines[] = $entry->getQuantity() . '× ' . $name . ($extras === [] ? '' : ' (' . implode(', ', $extras) . ')');
        }

        return implode(', ', $lines);
    }

    /** The order's own note, else the notes typed on its entry groups (that is where a take-away's note is kept). */
    private static function note(Order $order): string
    {
        $notes = [];
        foreach ($order->getOrderEntryGroups() as $group) {
            $text = trim($group->getNotes());
            if ($text !== '') {
                $notes[] = $text;
            }
        }
        // Newest group first (the mapping orders them), so keep the order they were typed in.
        $notes = array_reverse($notes);
        $own = trim($order->getNotes());
        if ($own !== '') {
            array_unshift($notes, $own);
        }

        return implode("\n", $notes);
    }

    /** The business day (it runs 05:00 to 02:00) the instant falls in, as a Greek weekday and date. */
    private static function dayLabel(DateTimeImmutable $now): string
    {
        $day = ReportPeriod::tradingDayOf($now);
        $formatter = new IntlDateFormatter('el-GR', IntlDateFormatter::NONE, IntlDateFormatter::NONE, HoursSupport::zone(), IntlDateFormatter::GREGORIAN, self::DAY_LABEL_PATTERN);

        return (string) $formatter->format($day);
    }
}
