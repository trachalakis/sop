<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Dashboard\ListData;
use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Services\ReportPeriod;
use Application\Services\ReportService;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\Printer;
use Domain\Entities\Reservation;
use Domain\Entities\Scan;
use Domain\Entities\Table;
use Domain\Entities\User;
use Domain\Enums\PrinterType;
use Ramsey\Uuid\Uuid;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * The Dashboard's read payload: one builder over the services Reports already trusts, for the current trading day.
 *
 * Seeds its own rows inside the rolled-back transaction. The install is live (printers, open tables, today's scans),
 * so the live panels are asserted as a change from a baseline taken before seeding, and the trading-day panels use a
 * Tuesday in 2026 (as ReportServiceTest does) or an empty 2019 day.
 */
final class DashboardApiTest extends DatabaseTestCase
{
    private const NOW = '2026-02-17 14:30:00';
    private const EMPTY_NOW = '2019-03-14 12:00:41';
    private const EPSILON = 1e-9;

    private ?Table $table = null;
    private ?MenuSection $section = null;

    private function now(string $when = self::NOW): DateTimeImmutable
    {
        return new DateTimeImmutable($when, new DateTimeZone('Europe/Athens'));
    }

    private function payload(string $now = self::NOW): array
    {
        $this->em->clear();

        return $this->container->get(ListData::class)->payload($this->now($now));
    }

    public function test_the_payload_carries_every_panel(): void
    {
        $grill = $this->item('Grill');
        $wine = $this->item('Wine');
        $this->order('2026-02-17 12:00', true, 2, 1, [[$grill, 10.0, 2], [$wine, 4.0, 1]]);
        $this->order('2026-02-17 13:00', false, 0, 0, [[$grill, 6.0, 1]]);

        $user = $this->user('Dash Cook', 10.0);
        $this->scan($user, '2026-02-17 08:00', '2026-02-17 12:00', 10.0);     // 4 h closed = 40.00
        $running = $this->user('Dash Runner', 10.0);
        $this->scan($running, '2026-02-17 13:00', null, 10.0);                 // on shift
        $this->book('Dash Later', '2026-02-17 20:30', 3, 1, 'pending');
        $this->book('Dash Earlier', '2026-02-17 19:00', 2, 0, 'arrived');
        $this->book('Dash Cancelled', '2026-02-17 18:00', 5, 0, 'cancelled');
        $this->book('Dash Past', '2026-02-17 10:00', 4, 0, 'pending');

        $p = $this->payload();

        $this->assertSame(
            ['serverNow', 'dateLine', 'kpis', 'chart', 'topItems', 'rightNow', 'staff'],
            array_keys($p)
        );
        $this->assertSame('2026-02-17T14:30:00+02:00', $p['serverNow']);
        $this->assertStringContainsString('14:30', $p['dateLine']);
        $this->assertStringContainsString('17', $p['dateLine']);

        // KPIs: 24.0 + 6.0 = 30.00 over 3 guests; two orders, one at a table, one take-away.
        $this->assertEqualsWithDelta(30.0, $p['kpis']['sales']['value'], self::EPSILON);
        $this->assertSame(3, $p['kpis']['guests']['value']);
        $this->assertEqualsWithDelta(10.0, $p['kpis']['perGuest']['value'], self::EPSILON);
        $this->assertSame(2, $p['kpis']['orders']['value']);
        $this->assertSame(1, $p['kpis']['orders']['atTable']);
        $this->assertSame(1, $p['kpis']['orders']['takeAway']);
        $this->assertSame(
            $p['kpis']['orders']['value'],
            $p['kpis']['orders']['atTable'] + $p['kpis']['orders']['takeAway']
        );
        $this->assertArrayNotHasKey('delta', $p['kpis']['orders']);

        // The chart's bars add up to the sales figure, and name the hours.
        $this->assertNotSame([], $p['chart']['bars']);
        $this->assertEqualsWithDelta($p['kpis']['sales']['value'], $p['chart']['total'], self::EPSILON);
        $byHour = array_column($p['chart']['bars'], 'money', 'hour');
        $this->assertEqualsWithDelta(24.0, $byHour[12], self::EPSILON);
        $this->assertEqualsWithDelta(6.0, $byHour[13], self::EPSILON);

        // Top items: Grill (26) beats Wine (4).
        $this->assertSame(1, $p['topItems'][0]['rank']);
        $this->assertStringContainsString('Grill', $p['topItems'][0]['name']);
        $this->assertSame(3, $p['topItems'][0]['quantity']);
        $this->assertEqualsWithDelta(26.0, $p['topItems'][0]['money'], self::EPSILON);
        $this->assertSame(['rank', 'name', 'category', 'quantity', 'money'], array_keys($p['topItems'][0]));

        // Right now: the earlier of the two upcoming bookings is named; cancelled and past ones are not counted.
        $res = $p['rightNow']['reservations'];
        $this->assertSame(2, $res['count']);
        $this->assertSame(2 + 4, $res['guests']);
        $this->assertSame(['time' => '19:00', 'name' => 'Dash Earlier', 'size' => 2], $res['next']);
        $this->assertSame(['count', 'total', 'guests'], array_keys($p['rightNow']['openTables']));
        $this->assertSame(['count', 'total'], array_keys($p['rightNow']['takeAway']));
        $this->assertIsInt($p['rightNow']['printersOffline']['count']);

        // Staff: one closed shift of 4 h at 10.00; the open one is on now and its name is listed.
        $staff = $p['staff'];
        $this->assertContains('Dash Runner', $staff['names']);
        $this->assertNotContains('Dash Cook', $staff['names']);
        $this->assertGreaterThanOrEqual(1, $staff['onNow']);
        $this->assertGreaterThanOrEqual(240, $staff['hoursToday']);
        $this->assertGreaterThanOrEqual(40.0, $staff['wageToday']);
        $this->assertEqualsWithDelta($staff['wageToday'] / $p['kpis']['sales']['value'], $staff['wageShareOfSales'], 1e-4);
    }

    public function test_deltas_are_percent_change_against_last_weeks_same_time_and_absent_without_one(): void
    {
        $item = $this->item('Delta');
        // Today 12:00 -> 30.0 over 2 guests; last Tuesday 12:00 -> 20.0 over 4 guests.
        $this->order('2026-02-17 12:00', true, 2, 0, [[$item, 30.0, 1]]);
        $this->order('2026-02-10 12:00', true, 4, 0, [[$item, 20.0, 1]]);

        $kpis = $this->payload()['kpis'];

        $this->assertEqualsWithDelta(50.0, $kpis['sales']['delta'], self::EPSILON);      // 30 vs 20
        $this->assertEqualsWithDelta(-50.0, $kpis['guests']['delta'], self::EPSILON);    // 2 vs 4
        $this->assertEqualsWithDelta(200.0, $kpis['perGuest']['delta'], self::EPSILON);  // 15 vs 5
        $this->assertEqualsWithDelta(15.0, $kpis['perGuest']['value'], self::EPSILON);
    }

    public function test_per_guest_is_sales_over_guests_and_zero_without_guests(): void
    {
        $item = $this->item('NoGuests');
        $this->order('2026-02-17 12:00', false, 0, 0, [[$item, 8.0, 1]]);

        $kpis = $this->payload()['kpis'];

        $this->assertEqualsWithDelta(8.0, $kpis['sales']['value'], self::EPSILON);
        $this->assertSame(0, $kpis['guests']['value']);
        $this->assertEqualsWithDelta(0.0, $kpis['perGuest']['value'], self::EPSILON);
        $this->assertArrayNotHasKey('delta', $kpis['perGuest']);
    }

    public function test_the_live_panels_move_with_open_tables_take_away_and_printers(): void
    {
        $base = $this->payload()['rightNow'];
        $item = $this->item('Live');

        $this->order('2026-02-17 12:00', true, 3, 0, [[$item, 10.0, 1]], 'OPEN');
        $this->order('2026-02-17 12:10', false, 0, 0, [[$item, 7.5, 2]], 'OPEN');
        $this->printer();

        $now = $this->payload()['rightNow'];

        $this->assertSame($base['openTables']['count'] + 1, $now['openTables']['count']);
        $this->assertEqualsWithDelta($base['openTables']['total'] + 10.0, $now['openTables']['total'], 1e-6);
        $this->assertSame($base['openTables']['guests'] + 3, $now['openTables']['guests']);
        $this->assertSame($base['takeAway']['count'] + 1, $now['takeAway']['count']);
        $this->assertEqualsWithDelta($base['takeAway']['total'] + 15.0, $now['takeAway']['total'], 1e-6);
        // A new printer nobody has heard from is not known to be working.
        $this->assertSame($base['printersOffline']['count'] + 1, $now['printersOffline']['count']);
    }

    public function test_an_empty_trading_day_answers_zeroes_and_empty_lists_with_no_deltas(): void
    {
        $p = $this->payload(self::EMPTY_NOW);

        $this->assertSame(0, $p['kpis']['guests']['value']);
        $this->assertEqualsWithDelta(0.0, $p['kpis']['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(0.0, $p['kpis']['perGuest']['value'], self::EPSILON);
        foreach (['sales', 'guests', 'perGuest'] as $name) {
            $this->assertArrayNotHasKey('delta', $p['kpis'][$name], $name);
        }
        $this->assertSame(['value' => 0, 'atTable' => 0, 'takeAway' => 0], $p['kpis']['orders']);
        // An empty day is computed by the ordinary queries (no cut-off since 2026-12-09): the chart is its hours, every
        // one at zero, exactly as for a closed day this season.
        foreach ($p['chart']['bars'] as $bar) {
            $this->assertEqualsWithDelta(0.0, $bar['money'], self::EPSILON, (string) $bar['hour']);
        }
        $this->assertEqualsWithDelta(0.0, $p['chart']['total'], self::EPSILON);
        $this->assertSame([], $p['topItems']);
        $this->assertSame(['count' => 0, 'guests' => 0, 'next' => null], $p['rightNow']['reservations']);
        $this->assertSame([], $p['staff']['names']);
        $this->assertSame(0, $p['staff']['hoursToday']);
        $this->assertEqualsWithDelta(0.0, $p['staff']['wageToday'], self::EPSILON);
        $this->assertEqualsWithDelta(0.0, $p['staff']['wageShareOfSales'], self::EPSILON);
    }

    public function test_the_figures_are_reports_figures_for_the_same_trading_day(): void
    {
        $item = $this->item('Agree');
        $this->order('2026-02-17 12:00', true, 2, 0, [[$item, 12.0, 1]]);
        $this->order('2026-02-17 23:30', true, 2, 0, [[$item, 8.0, 1]]);
        // Before 05:00 is yesterday's trading day, not today's.
        $this->order('2026-02-17 04:00', true, 9, 0, [[$item, 500.0, 1]]);

        $period = ReportPeriod::for('today', null, null, $this->now('2026-02-17 23:45:00'));
        $overview = (new ReportService($this->em->getConnection()))->overview($period);
        $p = $this->payload('2026-02-17 23:45:00');

        $this->assertEqualsWithDelta($overview['kpis']['sales']['value'], $p['kpis']['sales']['value'], self::EPSILON);
        $this->assertEqualsWithDelta(20.0, $p['kpis']['sales']['value'], self::EPSILON);
        $this->assertSame($overview['kpis']['guests']['value'], $p['kpis']['guests']['value']);
    }

    public function test_on_now_and_names_are_one_population_including_a_pre_dawn_check_in(): void
    {
        $prep = $this->user('Dash Prep', 10.0);
        $this->scan($prep, '2026-02-17 04:30', null, 10.0);      // before the 05:00 window, still in at 10:00
        $mid = $this->user('Dash Mid', 10.0);
        $this->scan($mid, '2026-02-17 09:00', null, 10.0);
        $this->scan($mid, '2026-02-17 09:30', null, 10.0);       // a second open scan: still one person

        $staff = $this->payload('2026-02-17 10:00:00')['staff'];

        $this->assertSame($staff['onNow'], count($staff['names']));
        $this->assertContains('Dash Prep', $staff['names']);
        $this->assertSame(1, count(array_keys($staff['names'], 'Dash Mid', true)));
        $this->assertGreaterThanOrEqual(2, $staff['onNow']);
    }

    public function test_the_shift_window_is_the_trading_day_not_the_calendar_day(): void
    {
        $person = $this->user('Dash Window', 10.0);
        // 01:00 on the 18th is still the 17th's trading day; 03:30 is neither day's window.
        $this->scan($person, '2026-02-18 00:30', '2026-02-18 01:30', 10.0);
        $this->scan($person, '2026-02-17 03:00', '2026-02-17 04:00', 10.0);
        $inside = $this->payload('2026-02-18 01:45:00')['staff'];
        $this->assertSame(60, $inside['hoursToday']);
        $this->assertEqualsWithDelta(10.0, $inside['wageToday'], self::EPSILON);
    }

    public function test_the_action_answers_json_and_the_route_is_a_read_only_get(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/dashboard');
        $response = $this->container->get(ListData::class)($request, new Response());

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('kpis', $body);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $body['serverNow']);
    }

    // ---------------------------------------------------------------- helpers

    private function suffix(): string
    {
        return bin2hex(random_bytes(3));
    }

    private function item(string $name): MenuItem
    {
        $menu = $this->section?->getMenu() ?? MenuEntitiesTest::makeMenu($this->em, $this->suffix());
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $name . ' section ' . $this->suffix());
        $this->section ??= $section;
        $item = MenuEntitiesTest::makeItem($this->em, $section, $name . ' item ' . $this->suffix());
        $this->em->flush();

        return $item;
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
    private function order(string $at, bool $atTable, int $adults, int $minors, array $lines, string $status = 'PAID'): Order
    {
        $createdAt = new DateTimeImmutable($at, new DateTimeZone('Europe/Athens'));

        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($createdAt);
        $order->setPaidAt($status === 'PAID' ? $createdAt : null);
        $order->setStatus($status);
        $order->setAdults($adults);
        $order->setMinors($minors);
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
            $entry->setIsPaid($status === 'PAID');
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

    private function user(string $name, float $rate): User
    {
        $user = new User(true, 'dash-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, $rate, []);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function scan(User $user, string $in, ?string $out, float $rate): Scan
    {
        $zone = HoursSupport::zone();
        $scan = new Scan($rate, new DateTime($in, $zone), $out === null ? null : new DateTime($out, $zone), $user);
        $this->em->persist($scan);
        $this->em->flush();

        return $scan;
    }

    private function book(string $name, string $when, int $adults, int $minors, string $status): void
    {
        $r = new Reservation();
        $r->setName($name);
        $r->setAdults($adults);
        $r->setMinors($minors);
        $r->setCreatedAt(new DateTime('2037-01-01 10:00:00'));
        $r->setDateTime(new DateTime('2037-01-02 20:00:00'));
        $r->setEmailAddress(null);
        $r->setComments('');
        $r->setIsTableLocked(false);
        $r->setStatus($status);
        $r->setTables([]);
        $r->setTelephoneNumber('6900000001');
        $r->setDurationMinutes(120);
        $r->setCustomerRequests('');
        $this->em->persist($r);
        $this->em->flush();
        $this->em->getConnection()->executeStatement(
            'UPDATE reservations SET date_time = CAST(:t AS timestamptz) WHERE id = :id',
            ['t' => $when . ' Europe/Athens', 'id' => $r->getId()]
        );
    }

    private function printer(): Printer
    {
        $printer = new Printer();
        $printer->setName('dash-' . $this->suffix());
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.9');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter(false);
        $printer->setIsReceiptPrinter(false);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }
}
