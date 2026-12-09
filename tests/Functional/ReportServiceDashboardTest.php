<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\ReportPeriod;
use Application\Services\ReportService;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\Table;
use Ramsey\Uuid\Uuid;
use Tests\Support\DatabaseTestCase;

/**
 * The two additive reads the back-office Dashboard makes of `ReportService`: a per-item ranking and the
 * order counts. Both must agree with the Reports figures they mirror, so the guards here are reconciliations.
 *
 * Seeds its own orders inside the rolled-back transaction in a period of the test's choosing (a Tuesday in
 * 2026), so nothing depends on the clock or on the live data.
 */
final class ReportServiceDashboardTest extends DatabaseTestCase
{
    private const NOW = '2026-02-17 14:30:00';
    private const EPSILON = 1e-9;

    private ?Table $table = null;
    private ?MenuSection $section = null;

    public function test_top_items_rank_by_money_and_reconcile_with_the_categories(): void
    {
        $grill = $this->item('Grill');
        $wine = $this->item('Wine');
        $salad = $this->item('Salad', $grill->getMenuSection());

        $this->seed('2026-02-17 12:00', true, [
            [$grill, 10.0, 2],
            [$wine, 4.0, 1],
        ]);
        $this->seed('2026-02-17 13:00', false, [
            [$grill, 6.0, 1],
            [$salad, 3.0, 1],
        ]);

        $period = $this->period();
        $rows = $this->service()->topItems($period);

        $this->assertSame([1, 2, 3], array_column($rows, 'rank'));
        $this->assertSame(
            [$grill->getId(), $wine->getId(), $salad->getId()],
            array_column($rows, 'id')
        );
        $this->assertSame(
            [$this->itemName($grill), $this->itemName($wine), $this->itemName($salad)],
            array_column($rows, 'name')
        );
        $this->assertSame(
            [$this->sectionName($grill), $this->sectionName($wine), $this->sectionName($salad)],
            array_column($rows, 'category')
        );
        $this->assertSame([3, 1, 1], array_column($rows, 'quantity'));
        $this->assertEqualsWithDelta([26.0, 4.0, 3.0], array_column($rows, 'money'), self::EPSILON);
        $this->assertIsInt($rows[0]['quantity']);
        $this->assertIsFloat($rows[0]['money']);

        // Reconciliation: the ranking is categories()'s own lines regrouped, so the sums cannot drift.
        $categories = $this->service()->overview($period)['categories'];
        $this->assertEqualsWithDelta(
            array_sum(array_column($categories, 'sales')),
            array_sum(array_column($rows, 'money')),
            self::EPSILON
        );
    }

    public function test_top_items_cap_at_the_limit_and_respect_the_window_and_menu(): void
    {
        $a = $this->item('A');
        $b = $this->item('B');
        $c = $this->item('C');
        $other = $this->otherMenuItem();

        $this->seed('2026-02-17 12:00', true, [[$a, 9.0, 1], [$b, 5.0, 1], [$c, 1.0, 1]]);
        // Outside the window: before the trading day starts, and at the (exclusive) end.
        $this->seed('2026-02-17 04:59', true, [[$c, 500.0, 1]]);
        $this->seed('2026-02-17 14:30', true, [[$c, 500.0, 1]]);
        $this->seed('2026-02-17 12:30', true, [[$other, 7.0, 1]]);

        $period = $this->period();

        $limited = $this->service()->topItems($period, null, 2);
        $this->assertCount(2, $limited);
        $this->assertSame([$a->getId(), $other->getId()], array_column($limited, 'id'));

        $menuId = $a->getMenuSection()->getMenu()->getId();
        $inMenu = $this->service()->topItems($period, $menuId);
        $this->assertSame([$a->getId(), $b->getId(), $c->getId()], array_column($inMenu, 'id'));
        $this->assertEqualsWithDelta([9.0, 5.0, 1.0], array_column($inMenu, 'money'), self::EPSILON);
    }

    public function test_top_items_are_empty_when_nothing_sold(): void
    {
        $this->assertSame([], $this->service()->topItems($this->period()));
        // A far-past period with no order in it goes through the ordinary query and answers nothing.
        $this->assertSame([], $this->service()->topItems(
            ReportPeriod::for('custom', '2019-01-01', '2019-01-31', $this->now())
        ));
    }

    public function test_order_counts_split_at_table_and_take_away_and_match_the_overview(): void
    {
        $item = $this->item('Counted');
        $this->seed('2026-02-17 12:00', true, [[$item, 10.0, 1]]);
        $this->seed('2026-02-17 12:30', true, [[$item, 20.0, 1]]);
        $this->seed('2026-02-17 13:00', false, [[$item, 40.0, 1]]);
        // Outside the window.
        $this->seed('2026-02-17 04:00', false, [[$item, 40.0, 1]]);
        $this->seed('2026-02-10 12:00', true, [[$item, 40.0, 1]]);

        $period = $this->period();
        $counts = $this->service()->orderCounts($period);

        $this->assertSame(['orders' => 3, 'atTable' => 2, 'takeAway' => 1], $counts);
        $this->assertSame($counts['orders'], $counts['atTable'] + $counts['takeAway']);
        $this->assertSame(
            $this->service()->overview($period)['kpis']['tables']['value'],
            $counts['atTable']
        );
    }

    public function test_order_counts_respect_the_menu_filter_and_cancelled_orders(): void
    {
        $item = $this->item('Menu counted');
        $other = $this->otherMenuItem();
        $this->seed('2026-02-17 12:00', true, [[$item, 10.0, 1]]);
        $this->seed('2026-02-17 12:10', false, [[$item, 10.0, 1]]);
        $this->seed('2026-02-17 12:20', true, [[$other, 10.0, 1]]);
        $cancelled = $this->seed('2026-02-17 12:30', true, [[$item, 10.0, 1]]);
        $this->em->getConnection()->executeStatement(
            'UPDATE orders SET cancelled_at = now() WHERE id = :id',
            ['id' => $cancelled->getId()]
        );

        $menuId = $item->getMenuSection()->getMenu()->getId();
        $this->assertSame(
            ['orders' => 2, 'atTable' => 1, 'takeAway' => 1],
            $this->service()->orderCounts($this->period(), $menuId)
        );
    }

    public function test_order_counts_are_zero_for_a_period_with_no_orders(): void
    {
        $this->assertSame(
            ['orders' => 0, 'atTable' => 0, 'takeAway' => 0],
            $this->service()->orderCounts(ReportPeriod::for('custom', '2019-01-01', '2019-01-31', $this->now()))
        );
    }

    public function test_an_order_before_2024_is_counted_and_ranked(): void
    {
        $item = $this->item('Old season');
        $this->seed('2019-08-15 12:00', true, [[$item, 10.0, 2]]);
        $period = ReportPeriod::for('custom', '2019-08-01', '2019-08-31', $this->now());

        $this->assertSame(['orders' => 1, 'atTable' => 1, 'takeAway' => 0], $this->service()->orderCounts($period));
        $top = $this->service()->topItems($period);
        $this->assertSame([$item->getId()], array_column($top, 'id'));
        $this->assertSame(2, $top[0]['quantity']);
    }

    // ---------------------------------------------------------------- helpers

    private function service(): ReportService
    {
        return new ReportService($this->em->getConnection());
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW, new DateTimeZone('Europe/Athens'));
    }

    private function period(string $period = 'today', ?string $from = null, ?string $to = null): ReportPeriod
    {
        return ReportPeriod::for($period, $from, $to, $this->now());
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(3));
    }

    /** An item in the shared section (or the given one); a fresh section is made on first use. */
    private function item(string $name, ?MenuSection $section = null): MenuItem
    {
        if ($section === null) {
            // Each distinct item name gets its own section so categories differ across items.
            $menu = $this->section?->getMenu() ?? MenuEntitiesTest::makeMenu($this->em, $this->suffix());
            $section = MenuEntitiesTest::makeSection($this->em, $menu, $name . ' section ' . $this->suffix());
            $this->section ??= $section;
        }
        $item = MenuEntitiesTest::makeItem($this->em, $section, $name . ' item ' . $this->suffix());
        $this->em->flush();

        return $item;
    }

    private function otherMenuItem(): MenuItem
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, 'other ' . $this->suffix());
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'other section ' . $this->suffix());
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'other item ' . $this->suffix());
        $this->em->flush();

        return $item;
    }

    private function itemName(MenuItem $item): string
    {
        return $item->getTranslation($this->defaultLanguage()->getIsoCode())->getName();
    }

    private function sectionName(MenuItem $item): string
    {
        return $item->getMenuSection()->getTranslation($this->defaultLanguage()->getIsoCode())->getName();
    }

    private function table(): Table
    {
        if ($this->table === null) {
            $table = new Table();
            $table->setName('D' . $this->suffix());
            $table->setPosition(1);
            $table->setIsActive(true);
            $this->em->persist($table);
            $this->em->flush();
            $this->table = $table;
        }

        return $this->table;
    }

    /** @param list<array{0: MenuItem, 1: float, 2: int}> $lines [item, unit price, quantity] */
    private function seed(string $at, bool $atTable, array $lines): Order
    {
        $createdAt = new DateTimeImmutable($at, new DateTimeZone('Europe/Athens'));

        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($createdAt);
        $order->setPaidAt($createdAt);
        $order->setStatus('PAID');
        $order->setAdults(0);
        $order->setMinors(0);
        $order->setNotes('');
        $order->setTable($atTable ? $this->table() : null);
        $order->setWaiter(null);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setTicketNumber(null);

        $entries = [];
        foreach ($lines as [$item, $unit, $quantity]) {
            $entry = new OrderEntry();
            $entry->setOrder($order);
            $entry->setMenuItem($item);
            $entry->setMenuItemPrice($unit);
            $entry->setQuantity($quantity);
            $entry->setWeight(null);
            $entry->setDiscount(0.0);
            $entry->setDiscountReason(null);
            $entry->setNotes('');
            $entry->setFamily(1);
            $entry->setTiming(1);
            $entry->setIsPaid(true);
            $entry->setOrderEntryGroup(null);
            $entry->setOrderEntryExtras([]);
            $entry->setOrderEntryCancellations([]);
            $entries[] = $entry;
        }
        $order->setOrderEntries($entries);
        $order->setOrderEntryGroups([]);
        $this->em->persist($order);
        foreach ($entries as $entry) {
            $this->em->persist($entry);
        }
        $this->em->flush();

        return $order;
    }
}
