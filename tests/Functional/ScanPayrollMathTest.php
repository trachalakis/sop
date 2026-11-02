<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\ScansReportService;
use DateTime;
use DateTimeZone;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Tests\Support\DatabaseTestCase;

/**
 * The payroll math of Scan (spec 2026-11-03-employee-hours-app-design.md §0): the whole span is counted, days
 * included; a backwards row counts as zero and says so; an open shift has no span yet. Every figure here is built
 * with an explicit Europe/Athens zone because nothing sets PHP's default.
 *
 * The recurring fixture is the shape of live scan #14238: 47 h 48 min (= 47.8 h) at 9 EUR/h. Its interval is
 * d=1 h=23 i=48, so the OLD arithmetic (h and i only) paid 23.8 h = 214.20 EUR; the whole span pays 430.20 EUR.
 * Both numbers are asserted, so a fixture can never again pass by coinciding with the wrong answer.
 */
final class ScanPayrollMathTest extends DatabaseTestCase
{
    private const RATE = 9.0;

    private function athens(string $when): DateTime
    {
        return new DateTime($when, new DateTimeZone('Europe/Athens'));
    }

    private function user(): User
    {
        return new User(true, 'scan-math-' . bin2hex(random_bytes(4)) . '@example.test', '1234', 'Scan Math', self::RATE, []);
    }

    private function scan(string $in, ?string $out, float $rate = self::RATE, ?array $roles = null): Scan
    {
        return new Scan($rate, $this->athens($in), $out === null ? null : $this->athens($out), $this->user(), $roles);
    }

    public function test_a_shift_over_24_hours_pays_its_whole_span(): void
    {
        $scan = $this->scan('2026-07-01 08:00:00', '2026-07-03 07:48:00');

        // Pin the shape that makes this fixture discriminating: a whole day AND h/i components that differ from the span.
        $interval = $scan->getInterval();
        $this->assertSame(1, $interval->d);
        $this->assertSame(23, $interval->h);
        $this->assertSame(48, $interval->i);

        $this->assertSame(2868, $scan->getMinutes());
        $this->assertNotSame(23 * 60 + 48, $scan->getMinutes(), 'the day-dropping figure must not come back');
        $this->assertEqualsWithDelta(430.20, $scan->getSalary(), 0.0001);
        $this->assertNotEqualsWithDelta(214.20, $scan->getSalary(), 0.01, 'the old h/i-only pay');
        $this->assertFalse($scan->isInverted());
    }

    public function test_a_multi_day_shift_with_exact_hours_still_counts_the_days(): void
    {
        // d=2 h=0 i=0: the h/i components alone say zero minutes.
        $scan = $this->scan('2026-07-01 08:00:00', '2026-07-03 08:00:00');

        $this->assertSame(2880, $scan->getMinutes());
        $this->assertEqualsWithDelta(432.0, $scan->getSalary(), 0.0001);
    }

    public function test_an_inverted_scan_counts_zero_and_flags(): void
    {
        // Same day, then a whole-day-and-a-bit backwards: the two shapes of the live backwards rows.
        $sameDay = $this->scan('2026-07-01 18:00:00', '2026-07-01 10:00:00');
        $days    = $this->scan('2026-07-03 08:00:00', '2026-07-01 05:30:00');

        foreach ([$sameDay, $days] as $scan) {
            $this->assertTrue($scan->isInverted());
            $this->assertSame(0, $scan->getMinutes());
            $this->assertSame(0.0, $scan->getSalary());
        }
    }

    public function test_a_normal_row_is_not_flagged_even_though_php_marks_its_interval_inverted(): void
    {
        $scan = $this->scan('2026-07-01 08:00:00', '2026-07-01 16:00:00');

        // getInterval() diffs check_in FROM check_out, so PHP's own flag is the opposite of the truth.
        $this->assertSame(1, $scan->getInterval()->invert);
        $this->assertFalse($scan->isInverted());
        $this->assertSame(480, $scan->getMinutes());
    }

    public function test_a_zero_length_scan_is_zero_but_not_inverted(): void
    {
        $scan = $this->scan('2026-07-01 08:00:00', '2026-07-01 08:00:00');

        $this->assertFalse($scan->isInverted());
        $this->assertSame(0, $scan->getMinutes());
        $this->assertSame(0.0, $scan->getSalary());
    }

    public function test_an_open_scan_has_null_minutes_and_zero_salary(): void
    {
        $scan = $this->scan('2026-07-01 08:00:00', null);

        $this->assertNull($scan->getMinutes());
        $this->assertSame(0.0, $scan->getSalary());
        $this->assertFalse($scan->isInverted());
    }

    public function test_seconds_are_dropped_never_rounded_up(): void
    {
        $scan = $this->scan('2026-07-01 08:00:00', '2026-07-01 10:30:59');
        $this->assertSame(150, $scan->getMinutes());
        $this->assertEqualsWithDelta(2.5 * self::RATE, $scan->getSalary(), 0.0001);

        $short = $this->scan('2026-07-01 08:00:00', '2026-07-01 08:00:59');
        $this->assertSame(0, $short->getMinutes());
    }

    public function test_the_salary_uses_the_rate_snapshotted_on_the_row(): void
    {
        $scan = $this->scan('2026-07-01 08:00:00', '2026-07-03 07:48:00', 12.5);

        $this->assertEqualsWithDelta(2868 / 60 * 12.5, $scan->getSalary(), 0.0001);
    }

    public function test_a_dst_spanning_shift_counts_utc_minutes(): void
    {
        // The Athens fold: at 01:00 UTC on 2026-10-25 clocks go 04:00 EEST -> 03:00 EET. Both ends read 03:30 on the wall.
        $in  = (new DateTime('2026-10-25 00:30:00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Athens'));
        $out = (new DateTime('2026-10-25 01:30:00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Athens'));
        $this->assertSame('03:30', $in->format('H:i'));
        $this->assertSame('03:30', $out->format('H:i'));

        $scan = new Scan(self::RATE, $in, $out, $this->user());
        $this->assertSame(60, $scan->getMinutes());
        $this->assertEqualsWithDelta(9.0, $scan->getSalary(), 0.0001);

        // Two wall-clock days that are 49 real hours: the interval's days component says 48.
        $in2   = $this->athens('2026-10-24 22:00:00');
        $out2  = $this->athens('2026-10-26 22:00:00');
        $utcIn = (clone $in2)->setTimezone(new DateTimeZone('UTC'));
        $utcOut = (clone $out2)->setTimezone(new DateTimeZone('UTC'));
        $expected = intdiv($utcOut->getTimestamp() - $utcIn->getTimestamp(), 60);
        $this->assertSame(49 * 60, $expected);

        $scan2 = new Scan(self::RATE, $in2, $out2, $this->user());
        $this->assertSame($expected, $scan2->getMinutes());
        $this->assertEqualsWithDelta(49 * self::RATE, $scan2->getSalary(), 0.0001);
        $this->assertSame(2 * 1440, $scan2->getInterval()->d * 1440 + $scan2->getInterval()->h * 60 + $scan2->getInterval()->i, 'the trap this fixture exists to avoid');
    }

    private function athensInstant(string $when): DateTime
    {
        return $this->athens($when);
    }

    public function test_a_check_out_in_the_future_counts_zero_and_flags_unaccountable(): void
    {
        // The live #13393 shape: a 2028 check-out typo on a 2025 check-in. Whole-span arithmetic would pay
        // 26,312.5 h x 7.50 = 197,343.75; the row cannot back that, so it pays nothing.
        $now  = $this->athensInstant('2026-11-03 12:00:00');
        $scan = $this->scan('2025-05-17 13:00:00', '2028-05-17 21:30:00', 7.5);

        $this->assertTrue($scan->endsInFuture($now));
        $this->assertTrue($scan->isUnaccountable($now));
        $this->assertSame(0, $scan->getMinutes($now));
        $this->assertSame(0.0, $scan->getSalary($now));
        $this->assertNotEqualsWithDelta(197343.75, $scan->getSalary($now), 1.0);
        $this->assertFalse($scan->isInverted(), 'isInverted() keeps its strict meaning');
    }

    public function test_both_sides_of_now(): void
    {
        $now = $this->athensInstant('2026-11-03 12:00:00');

        $justAfter = $this->scan('2026-11-03 08:00:00', '2026-11-03 12:00:01');
        $this->assertTrue($justAfter->endsInFuture($now));
        $this->assertSame(0, $justAfter->getMinutes($now));

        $atNow = $this->scan('2026-11-03 08:00:00', '2026-11-03 12:00:00');
        $this->assertFalse($atNow->endsInFuture($now));
        $this->assertFalse($atNow->isUnaccountable($now));
        $this->assertSame(240, $atNow->getMinutes($now));
        $this->assertEqualsWithDelta(36.0, $atNow->getSalary($now), 0.0001);

        $before = $this->scan('2026-11-03 08:00:00', '2026-11-03 11:59:59');
        $this->assertFalse($before->endsInFuture($now));
        $this->assertSame(239, $before->getMinutes($now));
    }

    public function test_inverted_and_future_are_different_flags_of_the_same_unaccountable(): void
    {
        $now      = $this->athensInstant('2026-11-03 12:00:00');
        $inverted = $this->scan('2026-11-01 18:00:00', '2026-11-01 10:00:00');
        $future   = $this->scan('2026-11-03 08:00:00', '2026-11-04 08:00:00');
        $normal   = $this->scan('2026-11-01 08:00:00', '2026-11-01 16:00:00');
        $open     = $this->scan('2026-11-03 08:00:00', null);

        $this->assertSame([true, false, true], [$inverted->isInverted(), $inverted->endsInFuture($now), $inverted->isUnaccountable($now)]);
        $this->assertSame([false, true, true], [$future->isInverted(), $future->endsInFuture($now), $future->isUnaccountable($now)]);
        $this->assertSame([false, false, false], [$normal->isInverted(), $normal->endsInFuture($now), $normal->isUnaccountable($now)]);
        $this->assertSame([false, false, false], [$open->isInverted(), $open->endsInFuture($now), $open->isUnaccountable($now)]);
    }

    public function test_the_default_clock_is_the_real_now(): void
    {
        $realNow = new DateTime('now', new DateTimeZone('Europe/Athens'));

        $tomorrow = new Scan(self::RATE, (clone $realNow)->modify('-1 hour'), (clone $realNow)->modify('+1 day'), $this->user());
        $this->assertTrue($tomorrow->isUnaccountable());
        $this->assertSame(0, $tomorrow->getMinutes());

        $lastHour = new Scan(self::RATE, (clone $realNow)->modify('-3 hours'), (clone $realNow)->modify('-1 hour'), $this->user());
        $this->assertFalse($lastHour->isUnaccountable());
        $this->assertContains($lastHour->getMinutes(), [119, 120, 121]);
    }

    public function test_the_report_service_counts_a_future_check_out_as_nothing(): void
    {
        $now    = $this->athensInstant('2026-11-03 12:00:00');
        $typo   = $this->scan('2025-05-17 13:00:00', '2028-05-17 21:30:00', 7.5, ['waiter']);
        $honest = $this->scan('2026-11-02 08:00:00', '2026-11-02 10:30:00', 10.0, ['waiter']);

        $report = (new ScansReportService())->buildReport([$typo, $honest], $now);

        $this->assertSame(2, $report['manHours']);
        $this->assertSame(30, $report['manMinutes']);
        $this->assertEqualsWithDelta(25.0, $report['salaries'], 0.0001);
        $this->assertEqualsWithDelta(25.0, $report['salariesPerRole']['waiter'], 0.0001);
    }

    public function test_the_report_service_honours_the_clock_it_is_given(): void
    {
        // Past by the real clock, future by the injected one: 26 h that the report must not count at the earlier "now"...
        $shift = $this->scan('2026-09-30 08:00:00', '2026-10-01 10:00:00', 10.0, ['waiter']);

        $early = (new ScansReportService())->buildReport([$shift], $this->athensInstant('2026-09-30 20:00:00'));
        $this->assertSame(0, $early['manHours']);
        $this->assertSame(0.0, $early['salaries']);
        $this->assertSame(0.0, $early['salariesPerRole']['waiter']);

        // ...and counts at a later one.
        $late = (new ScansReportService())->buildReport([$shift], $this->athensInstant('2026-10-01 10:00:00'));
        $this->assertSame(26, $late['manHours']);
        $this->assertEqualsWithDelta(260.0, $late['salaries'], 0.0001);
    }

    public function test_the_report_service_agrees_with_the_entity(): void
    {
        $long     = $this->scan('2026-07-01 08:00:00', '2026-07-03 07:48:00', 9.0, ['waiter']);         // 2868 min
        $short    = $this->scan('2026-07-04 10:00:00', '2026-07-04 11:30:00', 10.0, ['waiter', 'bar']); // 90 min
        $backward = $this->scan('2026-07-05 18:00:00', '2026-07-05 10:00:00', 20.0, ['waiter']);       // counts nothing
        $open     = $this->scan('2026-07-06 18:00:00', null, 30.0, ['bar']);

        $report = (new ScansReportService())->buildReport([$long, $short, $backward, $open]);

        // 2868 + 90 = 2958 min = 49 h 18 min. The old h/i arithmetic gave 25 h 18 min.
        $this->assertSame(49, $report['manHours']);
        $this->assertSame(18, $report['manMinutes']);
        $this->assertSame(0, $report['manSeconds']);

        $this->assertEqualsWithDelta(430.20 + 15.0, $report['salaries'], 0.0001);
        $this->assertEqualsWithDelta($long->getSalary() + $short->getSalary(), $report['salaries'], 0.0001);

        $this->assertEqualsWithDelta(430.20 + 15.0, $report['salariesPerRole']['waiter'], 0.0001);
        $this->assertEqualsWithDelta(15.0, $report['salariesPerRole']['bar'], 0.0001);
        $this->assertSame(['manHours', 'manMinutes', 'manSeconds', 'salaries', 'salariesPerRole'], array_keys($report));
    }

    public function test_the_report_service_with_nothing_to_count(): void
    {
        $report = (new ScansReportService())->buildReport([$this->scan('2026-07-06 18:00:00', null, 30.0, ['cook'])]);

        $this->assertSame(0, $report['manHours']);
        $this->assertSame(0, $report['manMinutes']);
        $this->assertSame(0.0, $report['salaries']);
        $this->assertSame([], $report['salariesPerRole'], 'an open shift does not even open a role line');
    }

    public function test_a_persisted_scan_hydrates_with_the_same_figures(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Hydrated', 'hydrated-' . bin2hex(random_bytes(4)) . '@example.test');
        $scan = StaffEntitiesTest::makeScan($this->em, $user, '2026-07-01 08:00:00', '2026-07-03 07:48:00');
        $id   = $scan->getId();
        $this->em->clear();

        $loaded = $this->em->find(Scan::class, $id);

        $this->assertSame(2868, $loaded->getMinutes());
        $this->assertEqualsWithDelta(2868 / 60 * $user->getHourlyRate(), $loaded->getSalary(), 0.0001);
    }
}
