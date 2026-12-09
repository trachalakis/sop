<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Services\Orders\OrderMoney;
use DateTimeImmutable;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Repositories\OrdersRepository;

/**
 * `GET /orders-app/api/orders/{id}` and the answer of every write: one table's order as the waiter screens draw it.
 * Money is integer cents; every figure of the table comes from {@see OrderMoney} (itself built on
 * `OrderEntry::getPrice()`), never from a second formula. Timestamps are ISO 8601 with the Athens offset.
 *
 * Lines that belong to no round (legacy rows) are shown in a leading pseudo-round with id 0 and number 0 that
 * `nextRound` does not count, so the lines on screen always add up to `total`.
 */
final class OrderData
{
    public function __construct(
        private OrdersRepository $orders,
        private MenuData $menu,
    ) {
    }

    /** @return array<string, mixed>|null null when there is no such table order (404) */
    public function payload(int $orderId, ?DateTimeImmutable $now = null): ?array
    {
        $now = HoursSupport::athens($now ?? HoursSupport::now());
        $order = $this->orders->find($orderId);
        if ($order === null || $order->getTable() === null) {
            return null;
        }

        $money = OrderMoney::of($order);
        $summary = self::summaryOf($order, $money);
        $language = $this->menu->language();

        $families = [];
        foreach ($money['families'] as $n => $family) {
            $families[$n] = ['n' => $n] + ['label' => self::familyLabel($n)] + $family;
        }
        if (!isset($families[1])) {
            $families[1] = ['n' => 1, 'label' => self::familyLabel(1), 'total' => 0, 'paid' => 0, 'due' => 0, 'itemCount' => 0];
        }
        ksort($families);

        $itemCount = 0;
        $byGroup = [];
        $ungrouped = [];
        foreach ($order->getOrderEntries() as $entry) {
            $itemCount += $entry->getQuantity();
            $group = $entry->getOrderEntryGroup();
            if ($group === null) {
                $ungrouped[] = $entry;
            } else {
                $byGroup[$group->getId()][] = $entry;
            }
        }

        $groups = [];
        foreach ($order->getOrderEntryGroups() as $group) {
            $groups[] = $group;
        }
        usort($groups, static fn($a, $b): int => [$a->getCreatedAt()->getTimestamp(), $a->getId()] <=> [$b->getCreatedAt()->getTimestamp(), $b->getId()]);

        $rounds = [];
        if ($ungrouped !== []) {
            $rounds[] = [
                'id' => 0,
                'number' => 0,
                'sentAt' => HoursSupport::iso($order->getCreatedAt()),
                'by' => null,
                'note' => '',
                'lines' => $this->lines($ungrouped, $language),
            ];
        }
        foreach ($groups as $i => $group) {
            $rounds[] = [
                'id' => $group->getId(),
                'number' => $i + 1,
                'sentAt' => HoursSupport::iso($group->getCreatedAt()),
                'by' => $group->getUser()?->getFullName(),
                'note' => $group->getNotes(),
                'lines' => $this->lines($byGroup[$group->getId()] ?? [], $language),
            ];
        }

        $payments = [];
        foreach ($order->getPayments() as $payment) {
            if ($payment->isVoided()) {
                continue;
            }
            $payments[] = [
                'id' => $payment->getId(),
                'amount' => $payment->getAmountCents(),
                'method' => $payment->getMethod(),
                'family' => $payment->getFamily(),
                'shareIndex' => $payment->getShareIndex(),
                'shareCount' => $payment->getShareCount(),
                'by' => $payment->getUser()?->getFullName(),
                'at' => HoursSupport::iso($payment->getCreatedAt()),
            ];
        }

        $table = $order->getTable();
        $reservation = $order->getReservation();

        return [
            'serverNow' => $now->format('c'),
            'id' => $order->getId(),
            'table' => ['id' => $table->getId(), 'name' => $table->getName()],
            'adults' => $order->getAdults(),
            'children' => $order->getMinors(),
            'seatedAt' => HoursSupport::iso($order->getCreatedAt()),
            'state' => $summary['state'],
            'status' => $order->getCancelledAt() !== null || $order->getStatus() === 'CANCELLED' ? 'cancelled' : ($order->getStatus() === 'OPEN' ? 'open' : 'closed'),
            'waiter' => $order->getWaiter()?->getFullName(),
            'reservation' => $reservation === null ? null : [
                'id' => $reservation->getId(),
                'name' => $reservation->getName(),
                'time' => ReservationLink::time($reservation->getDateTime()),
            ],
            'total' => $money['total'],
            'paid' => $money['paid'],
            'due' => $money['due'],
            'heldCount' => $summary['held'],
            'itemCount' => $itemCount,
            'nextRound' => count($groups) + 1,
            'billPrintedAt' => $order->getBillPrintedAt() === null ? null : HoursSupport::iso($order->getBillPrintedAt()),
            'families' => array_values($families),
            'split' => $money['split'],
            'rounds' => $rounds,
            'payments' => $payments,
        ];
    }

    /**
     * The state and overlays a tile and the table screen share, so the two cannot disagree.
     *
     * @param array{total:int, paid:int, due:int} $money from {@see OrderMoney::of()}
     * @return array{state:string, held:int, partPaid:bool, paidUp:bool}
     */
    public static function summaryOf(Order $order, array $money): array
    {
        $live = false;
        $held = 0;
        foreach ($order->getOrderEntries() as $entry) {
            if ($entry->getQuantity() > 0) {
                $live = true;
                if ($entry->isHeld()) {
                    $held += $entry->getQuantity();
                }
            }
        }

        $state = 'seated';
        if ($order->getBillPrintedAt() !== null && $money['due'] > 0) {
            $state = 'attention';
        } elseif ($live) {
            $state = 'ordered';
        }

        return [
            'state' => $state,
            'held' => $held,
            'partPaid' => $money['paid'] > 0 && $money['due'] > 0,
            'paidUp' => $money['due'] <= 0 && $money['total'] > 0,
        ];
    }

    /** 1 to 26 are A to Z; anything beyond is the number itself. */
    public static function familyLabel(int $n): string
    {
        return $n >= 1 && $n <= 26 ? chr(64 + $n) : (string) $n;
    }

    /**
     * One unit's price in cents before any discount: the snapshot price scaled by weight, plus every option. The same
     * arithmetic as `OrderEntry::getPrice()` without the quantity, so a struck-through line (quantity 0) still shows
     * what one unit cost.
     */
    public static function unitCents(OrderEntry $entry): int
    {
        $price = $entry->getMenuItemPrice();
        $weight = $entry->getWeight();
        if ($weight !== null && $weight != 0) {
            $price = $weight < 1000
                ? $price - ($price * ((1000 - $weight) / 1000))
                : $price + $price * (($weight - 1000) / 1000);
        }
        foreach ($entry->getOrderEntryExtras() as $extra) {
            $price += $extra->getPrice();
        }

        return (int) round($price * 100);
    }

    /**
     * @param list<OrderEntry> $entries
     * @return list<array<string, mixed>>
     */
    private function lines(array $entries, $language): array
    {
        usort($entries, static fn(OrderEntry $a, OrderEntry $b): int => $a->getId() <=> $b->getId());

        $lines = [];
        foreach ($entries as $entry) {
            $lines[] = self::line($entry, $language);
        }

        return $lines;
    }

    /** One line as the screens draw it (the waiter's rounds and the staff-order answer share it). */
    public static function line(OrderEntry $entry, $language): array
    {
        $item = $entry->getMenuItem();
        $options = [];
        foreach ($entry->getOrderEntryExtras() as $extra) {
            $options[] = $extra->getName();
        }
        $discount = (int) round($entry->getDiscount() * 100);

        return [
            'id' => $entry->getId(),
            'itemId' => $item->getId(),
            'name' => MenuData::itemName($item, $language),
            'quantity' => $entry->getQuantity(),
            'total' => (int) round($entry->getPrice() * 100),
            'unit' => self::unitCents($entry),
            'held' => $entry->isHeld(),
            'family' => $entry->getFamily(),
            'note' => $entry->getNotes(),
            'options' => $options,
            'weight' => $entry->getWeight(),
            'discount' => $discount,
            'onTheHouse' => $entry->getDiscountReason() === 'ON_THE_HOUSE',
            'isDrink' => $item->getIsDrink(),
            'menuPosition' => $item->getMenuPosition(),
            'printerIds' => array_map(static fn($p): int => $p->getId(), $item->getEffectivePrinters()),
            'cancelled' => self::cancellations($entry),
        ];
    }

    /**
     * One row per cancelled UNIT is stored; the screen shows them grouped by reason, person and minute.
     *
     * @return list<array{count:int, reason:string, by:?string, at:string}>
     */
    private static function cancellations(OrderEntry $entry): array
    {
        $groups = [];
        foreach ($entry->getOrderEntryCancellations() as $cancellation) {
            $at = HoursSupport::athens($cancellation->getCreatedAt());
            $user = $cancellation->getUser();
            $key = $cancellation->getCancellationReason() . "\0" . ($user?->getId() ?? '') . "\0" . $at->format('Y-m-d H:i');
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'count' => 0,
                    'reason' => $cancellation->getCancellationReason(),
                    'by' => $user?->getFullName(),
                    'at' => $at->format('c'),
                ];
            }
            $groups[$key]['count']++;
            if ($at->format('c') < $groups[$key]['at']) {
                $groups[$key]['at'] = $at->format('c');
            }
        }
        $rows = array_values($groups);
        usort($rows, static fn(array $a, array $b): int => strcmp($a['at'], $b['at']));

        return $rows;
    }
}
