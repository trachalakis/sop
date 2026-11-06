<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\OrdersReportService;
use Application\Services\ReportPeriod;
use Application\Services\ReportService;
use Application\Services\TakeOutOrderFactory;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Order;
use Domain\Repositories\OrdersRepository;
use Tests\Support\DatabaseTestCase;

/**
 * Task 2 of the Take-away redesign: a cancelled order (`cancelled_at` set) is not a sale, in the new report
 * service (every query that selects orders) and in the legacy one the `/admin/report` page and Predict still use.
 *
 * Seeded in 2037 (an empty window on this install) through the real take-out factory and then dated by hand, so the
 * assertions are literals: sibling 1 x 6.5, cancelled 4 x 6.5 = 26.
 */
final class ReportExcludesCancelledTest extends DatabaseTestCase
{
    private const NOW = '2037-05-05 14:30:00';
    private const AT = '2037-05-05 12:00:00';
    private const EPSILON = 1e-9;

    /** @return array{0: Order, 1: Order} [the live sibling, the cancelled order] */
    private function seedPair(): array
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Gyros', 6.5);
        $waiter = StaffEntitiesTest::makeUser($this->em, 'Till', 'till-' . bin2hex(random_bytes(4)) . '@example.test');
        $this->em->flush();

        $make = function (int $quantity) use ($item, $waiter): Order {
            $order = $this->container->get(TakeOutOrderFactory::class)->create([[
                'menuItem' => $item, 'menuItemPrice' => 6.5, 'quantity' => $quantity, 'timing' => 1,
                'notes' => '', 'weight' => null, 'extras' => [],
            ]], '', $waiter, false);
            $order->setCreatedAt(new DateTimeImmutable(self::AT, new DateTimeZone('Europe/Athens')));

            return $order;
        };

        $sibling = $make(1);
        $cancelled = $make(4);
        $cancelled->cancel(new DateTimeImmutable(self::NOW, new DateTimeZone('Europe/Athens')));
        $this->em->flush();

        return [$sibling, $cancelled];
    }

    private function period(): ReportPeriod
    {
        return ReportPeriod::for('today', null, null, new DateTimeImmutable(self::NOW, new DateTimeZone('Europe/Athens')));
    }

    public function test_the_report_service_does_not_count_a_cancelled_order_as_a_sale(): void
    {
        [$sibling, $cancelled] = $this->seedPair();
        $this->assertEqualsWithDelta(26.0, $cancelled->getPrice(), self::EPSILON, 'the fixture is worth money');

        $service = new ReportService($this->em->getConnection());
        $overview = $service->overview($this->period());

        $this->assertEqualsWithDelta($sibling->getPrice(), $overview['kpis']['sales']['value'], self::EPSILON);

        $rows = iterator_to_array($service->orderRows($this->period()), false);
        $this->assertSame([$sibling->getId()], array_column($rows, 'id'), 'the order list omits it too');

        $waiters = $service->waiters($this->period());
        $this->assertEqualsWithDelta($sibling->getPrice(), $waiters['kpis']['sales']['value'] ?? $overview['kpis']['sales']['value'], self::EPSILON);

        $hours = array_sum(array_column($overview['hours'], 'sales'));
        $this->assertEqualsWithDelta($sibling->getPrice(), $hours, self::EPSILON, 'nor does the hourly shape');
    }

    public function test_the_comparison_window_does_not_count_it_either(): void
    {
        [, $cancelled] = $this->seedPair();
        // Put the cancelled order a week earlier, i.e. in today's comparison window; the sibling stays today.
        $cancelled->setCreatedAt(new DateTimeImmutable('2037-04-28 12:00:00', new DateTimeZone('Europe/Athens')));
        $this->em->flush();

        $overview = (new ReportService($this->em->getConnection()))->overview($this->period());

        $this->assertEqualsWithDelta(0.0, $overview['kpis']['sales']['comparison'], self::EPSILON);
    }

    public function test_the_legacy_report_service_leaves_a_cancelled_order_out(): void
    {
        [$sibling, $cancelled] = $this->seedPair();
        [$siblingId, $cancelledId] = [$sibling->getId(), $cancelled->getId()];
        $this->em->clear(); // as the page gets them: hydrated, with their collections

        $legacy = $this->container->get(OrdersReportService::class);
        $sibling = $this->em->find(Order::class, $siblingId);
        $report = $legacy->buildReport([$sibling, $this->em->find(Order::class, $cancelledId)], new DateTimeImmutable(self::NOW));

        $this->assertEqualsWithDelta($sibling->getPrice(), $report['sales'], self::EPSILON);
        $this->assertEqualsWithDelta($sibling->getPrice(), $report['salesTakeAway'], self::EPSILON);
    }

    public function test_the_repository_that_feeds_predict_does_not_return_it(): void
    {
        [$sibling, $cancelled] = $this->seedPair();
        $this->em->clear();

        $ids = array_map(
            fn (Order $o) => $o->getId(),
            $this->container->get(OrdersRepository::class)->findByDate(new \DateTime('2037-05-05'))
        );

        $this->assertContains($sibling->getId(), $ids);
        $this->assertNotContains($cancelled->getId(), $ids);
    }
}
