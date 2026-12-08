<?php

declare(strict_types=1);

namespace Application\Services\Orders;

use Domain\Entities\Order;

/**
 * The one place a table's money is worked out: pure, integer cents, no database. Rules are the spec's Money,
 * Payments and Even split sections.
 */
final class OrderMoney
{
    /**
     * @param list<array{id:int, family:int, total:int, quantity:int}> $lines
     * @param list<array{family:?int, amount:int, shareIndex:?int, shareCount:?int, shareBase:?int}> $payments non-voided, oldest first
     * @return array{total:int, paid:int, due:int,
     *   families: array<int, array{total:int, paid:int, due:int, itemCount:int}>,
     *   paidLineIds: list<int>,
     *   split: null|array{count:int, base:int, shares:list<int>, paidIndexes:list<int>}}
     */
    public static function figures(array $lines, array $payments): array
    {
        $total = 0;
        $familyTotal = [];
        $itemCount = [];
        foreach ($lines as $line) {
            $total += $line['total'];
            $f = $line['family'];
            $familyTotal[$f] = ($familyTotal[$f] ?? 0) + $line['total'];
            $itemCount[$f] = ($itemCount[$f] ?? 0) + $line['quantity'];
        }
        ksort($familyTotal);

        $paid = 0;
        $paidOwn = [];
        $pool = 0;
        foreach ($payments as $p) {
            $paid += $p['amount'];
            if ($p['family'] !== null && isset($familyTotal[$p['family']])) {
                $paidOwn[$p['family']] = ($paidOwn[$p['family']] ?? 0) + $p['amount'];
            } else {
                $pool += $p['amount'];
            }
        }
        $due = $total - $paid;

        $families = [];
        $remaining = [];
        foreach ($familyTotal as $f => $ft) {
            $own = $paidOwn[$f] ?? 0;
            $pool += max(0, $own - $ft);
            $remaining[$f] = max(0, $ft - $own);
        }
        foreach ($familyTotal as $f => $ft) {
            $apply = min($pool, $remaining[$f]);
            $pool -= $apply;
            $familyDue = $remaining[$f] - $apply;
            $families[$f] = [
                'total' => $ft,
                'paid' => $ft - $familyDue,
                'due' => $familyDue,
                'itemCount' => $itemCount[$f],
            ];
        }

        $paidLineIds = [];
        foreach ($lines as $line) {
            if ($due <= 0 || $families[$line['family']]['due'] === 0) {
                $paidLineIds[] = $line['id'];
            }
        }

        return [
            'total' => $total,
            'paid' => $paid,
            'due' => $due,
            'families' => $families,
            'paidLineIds' => $paidLineIds,
            'split' => self::split($payments, $due),
        ];
    }

    /** @return list<int> floor(base/count) each, the last takes the remainder */
    public static function shares(int $base, int $count): array
    {
        $each = intdiv($base, $count);
        $shares = array_fill(0, $count, $each);
        $shares[$count - 1] = $base - $each * ($count - 1);

        return $shares;
    }

    /** @return array{total:int, paid:int, due:int, families: array, paidLineIds: list<int>, split: ?array} */
    public static function of(Order $order): array
    {
        $lines = [];
        foreach ($order->getOrderEntries() as $entry) {
            $lines[] = [
                'id' => $entry->getId(),
                'family' => $entry->getFamily(),
                'total' => (int) round($entry->getPrice() * 100),
                'quantity' => $entry->getQuantity(),
            ];
        }

        $payments = [];
        foreach ($order->getPayments() as $payment) {
            if ($payment->isVoided()) {
                continue;
            }
            $payments[] = [
                'family' => $payment->getFamily(),
                'amount' => $payment->getAmountCents(),
                'shareIndex' => $payment->getShareIndex(),
                'shareCount' => $payment->getShareCount(),
                'shareBase' => $payment->getShareBaseCents(),
            ];
        }

        return self::figures($lines, $payments);
    }

    private static function split(array $payments, int $due): ?array
    {
        if ($payments === []) {
            return null;
        }
        $last = $payments[array_key_last($payments)];
        $count = $last['shareCount'];
        $base = $last['shareBase'];
        if ($count === null || $base === null || $count < 1) {
            return null;
        }

        $indexes = [];
        $sum = 0;
        foreach ($payments as $p) {
            if ($p['shareCount'] === $count && $p['shareBase'] === $base) {
                $sum += $p['amount'];
                if ($p['shareIndex'] !== null) {
                    $indexes[$p['shareIndex']] = true;
                }
            }
        }
        $paidIndexes = array_keys($indexes);
        sort($paidIndexes);

        if (count($paidIndexes) >= $count || $due !== $base - $sum) {
            return null;
        }

        return ['count' => $count, 'base' => $base, 'shares' => self::shares($base, $count), 'paidIndexes' => $paidIndexes];
    }
}
