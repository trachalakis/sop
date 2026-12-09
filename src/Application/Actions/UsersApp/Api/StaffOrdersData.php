<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp\Api;

use Application\Actions\OrdersApp\Api\MenuData;
use Application\Serializers\TimesheetSerializer;
use DateTimeImmutable;
use Domain\Entities\Order;
use Domain\Entities\Printer;
use Domain\Entities\User;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\PrintersRepository;

/**
 * The My orders (staff meals) page's props and every answer's base: the "Stuff" menu to order from, the active
 * printers a ticket goes to, and the session user's own order history grouped by Athens calendar month.
 *
 * Only the user's own, non-cancelled orders count (any status); money is integer cents, summed from
 * `Order::getPrice()` per order. A month is the Athens calendar month of `created_at`.
 */
final class StaffOrdersData
{
    public const MENU_NAME = 'Stuff';

    private const WEEKDAYS = [1 => 'Δευ', 2 => 'Τρί', 3 => 'Τετ', 4 => 'Πέμ', 5 => 'Παρ', 6 => 'Σάβ', 7 => 'Κυρ'];

    public function __construct(
        private OrdersRepository $orders,
        private PrintersRepository $printers,
        private MenuData $menu,
    ) {
    }

    public function menuLanguage(): ?\Domain\Entities\Language
    {
        return $this->menu->language();
    }

    /** @return array<string, mixed> */
    public function payload(User $user, ?DateTimeImmutable $now = null): array
    {
        $now = HoursSupport::athens($now ?? HoursSupport::now());
        $language = $this->menu->language();

        $months = [];
        $allTime = 0;
        /** @var Order $order */
        foreach ($this->orders->findStaffOrdersWithEntries($user) as $order) {
            $at = HoursSupport::athens($order->getCreatedAt());
            $key = $at->format('Y-m');
            $total = 0;
            $parts = [];
            $entries = [];
            foreach ($order->getOrderEntries() as $entry) {
                $entries[] = $entry;
            }
            usort($entries, static fn($a, $b): int => $a->getId() <=> $b->getId());
            foreach ($entries as $entry) {
                $total += (int) round($entry->getPrice() * 100);
                if ($entry->getQuantity() > 0) {
                    $name = MenuData::itemName($entry->getMenuItem(), $language);
                    $parts[] = $entry->getQuantity() > 1 ? $entry->getQuantity() . '× ' . $name : $name;
                }
            }
            $allTime += $total;

            $months[$key] ??= [
                'key' => $key,
                'label' => self::label((int) $at->format('Y'), (int) $at->format('n')),
                'orders' => 0,
                'total' => 0,
                'list' => [],
            ];
            $months[$key]['orders']++;
            $months[$key]['total'] += $total;
            $months[$key]['list'][] = [
                'id' => $order->getId(),
                'day' => self::WEEKDAYS[(int) $at->format('N')] . ' ' . $at->format('j'),
                'time' => $at->format('H:i'),
                'items' => implode(', ', $parts),
                'total' => $total,
            ];
        }
        krsort($months);

        $currentKey = $now->format('Y-m');
        $current = $months[$currentKey] ?? null;

        return [
            'serverNow' => HoursSupport::iso($now),
            'user' => ['name' => $user->getFullName()],
            'menu' => $this->menu->payload(self::MENU_NAME),
            'printers' => array_map(
                static fn(Printer $p): array => ['id' => $p->getId(), 'name' => $p->getName(), 'isReceiptPrinter' => $p->getIsReceiptPrinter()],
                $this->printers->findBy(['isActive' => true], ['name' => 'asc', 'id' => 'asc']),
            ),
            'thisMonth' => [
                'key' => $currentKey,
                'label' => self::label((int) $now->format('Y'), (int) $now->format('n')),
                'orders' => $current['orders'] ?? 0,
                'total' => $current['total'] ?? 0,
            ],
            'months' => array_values($months),
            'allTime' => ['total' => $allTime, 'since' => $months === [] ? null : array_key_last($months)],
        ];
    }

    private static function label(int $year, int $month): string
    {
        return TimesheetSerializer::MONTH_NAMES[$month] . ' ' . $year;
    }
}
