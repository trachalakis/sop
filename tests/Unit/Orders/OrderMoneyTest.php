<?php

declare(strict_types=1);

namespace Tests\Unit\Orders;

use Application\Services\Orders\OrderMoney;
use PHPUnit\Framework\TestCase;

final class OrderMoneyTest extends TestCase
{
    private function line(int $id, int $family, int $total, int $quantity = 1): array
    {
        return ['id' => $id, 'family' => $family, 'total' => $total, 'quantity' => $quantity];
    }

    private function pay(int $amount, ?int $family = null, ?int $index = null, ?int $count = null, ?int $base = null): array
    {
        return ['family' => $family, 'amount' => $amount, 'shareIndex' => $index, 'shareCount' => $count, 'shareBase' => $base];
    }

    public function test_empty_order_is_all_zeros(): void
    {
        $f = OrderMoney::figures([], []);
        $this->assertSame(['total' => 0, 'paid' => 0, 'due' => 0, 'families' => [], 'paidLineIds' => [], 'split' => null], $f);
    }

    public function test_no_payments(): void
    {
        $f = OrderMoney::figures([$this->line(1, 1, 60, 2), $this->line(2, 2, 40)], []);
        $this->assertSame(100, $f['total']);
        $this->assertSame(0, $f['paid']);
        $this->assertSame(100, $f['due']);
        $this->assertSame([1 => ['total' => 60, 'paid' => 0, 'due' => 60, 'itemCount' => 2], 2 => ['total' => 40, 'paid' => 0, 'due' => 40, 'itemCount' => 1]], $f['families']);
        $this->assertSame([], $f['paidLineIds']);
    }

    public function test_family_payment_settles_only_that_family(): void
    {
        $f = OrderMoney::figures(
            [$this->line(1, 1, 30), $this->line(2, 1, 30), $this->line(3, 2, 40)],
            [$this->pay(60, 1)]
        );
        $this->assertSame(40, $f['due']);
        $this->assertSame(0, $f['families'][1]['due']);
        $this->assertSame(60, $f['families'][1]['paid']);
        $this->assertSame(40, $f['families'][2]['due']);
        $this->assertSame([1, 2], $f['paidLineIds']);
    }

    public function test_table_payment_pool_goes_to_families_in_order(): void
    {
        $f = OrderMoney::figures([$this->line(1, 1, 60), $this->line(2, 2, 40)], [$this->pay(50)]);
        $this->assertSame(10, $f['families'][1]['due']);
        $this->assertSame(40, $f['families'][2]['due']);
        $this->assertSame(50, $f['families'][1]['due'] + $f['families'][2]['due']);
        $this->assertSame(50, $f['due']);
        $this->assertSame([], $f['paidLineIds']);
    }

    public function test_overpaid_family_feeds_the_pool(): void
    {
        // A was paid 60, then a cancellation cut it to 20: 40 spills into B (total 100).
        $f = OrderMoney::figures([$this->line(1, 1, 20), $this->line(2, 2, 100)], [$this->pay(60, 1)]);
        $this->assertSame(120, $f['total']);
        $this->assertSame(0, $f['families'][1]['due']);
        $this->assertSame(60, $f['families'][2]['due']);
        $this->assertSame(60, $f['due']);
        $this->assertSame([1], $f['paidLineIds']);
    }

    public function test_negative_due_marks_every_line_paid(): void
    {
        $f = OrderMoney::figures([$this->line(1, 1, 30), $this->line(2, 2, 0, 0)], [$this->pay(50)]);
        $this->assertSame(-20, $f['due']);
        $this->assertSame(0, $f['families'][1]['due']);
        $this->assertSame(0, $f['families'][2]['due']);
        $this->assertSame([1, 2], $f['paidLineIds']);
    }

    public function test_payment_naming_a_family_without_a_line_goes_to_the_pool(): void
    {
        $f = OrderMoney::figures([$this->line(1, 1, 50)], [$this->pay(20, 3)]);
        $this->assertSame(30, $f['families'][1]['due']);
        $this->assertSame(30, $f['due']);
        $this->assertSame([1], array_keys($f['families']));
    }

    public function test_zero_quantity_line_counts_nothing_but_keeps_its_family(): void
    {
        $f = OrderMoney::figures([$this->line(1, 1, 50), $this->line(2, 2, 0, 0)], []);
        $this->assertSame(0, $f['families'][2]['itemCount']);
        $this->assertSame(0, $f['families'][2]['due']);
        $this->assertSame(50, $f['due']);
        $this->assertSame([2], $f['paidLineIds']);
    }

    public function test_shares(): void
    {
        $this->assertSame([333, 333, 334], OrderMoney::shares(1000, 3));
        $this->assertSame([500, 500], OrderMoney::shares(1000, 2));
        $this->assertSame([0, 0, 2], OrderMoney::shares(2, 3));
    }

    public function test_split_active_after_first_share(): void
    {
        $f = OrderMoney::figures([$this->line(1, 1, 1000)], [$this->pay(333, null, 1, 3, 1000)]);
        $this->assertSame(['count' => 3, 'base' => 1000, 'shares' => [333, 333, 334], 'paidIndexes' => [1]], $f['split']);
        $this->assertSame(667, $f['due']);
    }

    public function test_split_inactive_once_all_paid(): void
    {
        $f = OrderMoney::figures([$this->line(1, 1, 1000)], [
            $this->pay(333, null, 1, 3, 1000), $this->pay(333, null, 2, 3, 1000), $this->pay(334, null, 3, 3, 1000),
        ]);
        $this->assertNull($f['split']);
    }

    public function test_split_inactive_after_a_later_non_share_payment(): void
    {
        $f = OrderMoney::figures([$this->line(1, 1, 1000)], [$this->pay(333, null, 1, 3, 1000), $this->pay(100)]);
        $this->assertNull($f['split']);
    }

    public function test_split_inactive_when_total_moved_under_it(): void
    {
        $f = OrderMoney::figures([$this->line(1, 1, 1200)], [$this->pay(333, null, 1, 3, 1000)]);
        $this->assertSame(867, $f['due']);
        $this->assertNull($f['split']);
    }

    public function test_family_dues_sum_to_positive_due_on_mixed_cases(): void
    {
        $cases = [
            [[$this->line(1, 1, 70), $this->line(2, 2, 30), $this->line(3, 3, 55)], [$this->pay(80, 2), $this->pay(10), $this->pay(5, 3)]],
            [[$this->line(1, 1, 10), $this->line(2, 2, 10)], [$this->pay(35, 1), $this->pay(1, 9)]],
            [[$this->line(1, 2, 99), $this->line(2, 1, 1, 0)], [$this->pay(40), $this->pay(60, 2)]],
            [[$this->line(1, 1, 25)], []],
        ];
        foreach ($cases as [$lines, $payments]) {
            $f = OrderMoney::figures($lines, $payments);
            $sum = array_sum(array_column($f['families'], 'due'));
            $this->assertSame(max(0, $f['due']), $sum);
        }
    }
}
