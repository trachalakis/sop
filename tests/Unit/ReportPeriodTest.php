<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every test hands `ReportPeriod` an explicit "now" in Europe/Athens, so none of them depends on the clock,
 * on the PHP default timezone, or on what the database holds. Athens matters: its DST changes
 * (2026-03-29 and 2026-10-25) are the ones the owner's restaurant lives through.
 */
final class ReportPeriodTest extends TestCase
{
    private static function at(string $when, string $tz = 'Europe/Athens'): DateTimeImmutable
    {
        return new DateTimeImmutable($when, new DateTimeZone($tz));
    }

    private static function f(?DateTimeImmutable $d): ?string
    {
        return $d?->format('Y-m-d H:i');
    }

    /** @return array{?string, ?string, ?string, ?string} start, end, comparisonStart, comparisonEnd */
    private static function window(ReportPeriod $p): array
    {
        return [self::f($p->start), self::f($p->end), self::f($p->comparisonStart), self::f($p->comparisonEnd)];
    }

    // ---------------------------------------------------------------- today

    public function test_today_mid_afternoon_runs_from_five_to_now_and_is_compared_at_the_same_clock_time(): void
    {
        // 2026-10-20 is a Tuesday.
        $p = ReportPeriod::for('today', null, null, self::at('2026-10-20 14:00'));

        $this->assertSame(
            ['2026-10-20 05:00', '2026-10-20 14:00', '2026-10-13 05:00', '2026-10-13 14:00'],
            self::window($p),
        );
        $this->assertSame('Τρίτη 20 Οκτ 2026 · μέχρι τώρα', $p->label);
        $this->assertSame('έναντι της προηγούμενης Τρίτης', $p->comparisonLabel);
        $this->assertTrue($p->reportable);
        $this->assertNull($p->truncatedAt);
    }

    public static function theHoursAroundTheDayOpening(): array
    {
        return [
            // The legacy page: format('G') <= 4 means yesterday.
            '00:00' => ['2026-10-21 00:00', '2026-10-20', 'so far'],
            '01:00' => ['2026-10-21 01:00', '2026-10-20', 'so far'],
            '01:59' => ['2026-10-21 01:59', '2026-10-20', 'so far'],
            '02:00 the day has just closed' => ['2026-10-21 02:00', '2026-10-20', 'closed'],
            '03:00 in the dead zone' => ['2026-10-21 03:00', '2026-10-20', 'closed'],
            '04:59' => ['2026-10-21 04:59', '2026-10-20', 'closed'],
            '05:00 the new day opens' => ['2026-10-21 05:00', '2026-10-21', 'so far'],
            '05:01' => ['2026-10-21 05:01', '2026-10-21', 'so far'],
        ];
    }

    #[DataProvider('theHoursAroundTheDayOpening')]
    public function test_today_belongs_to_the_trading_day_not_the_calendar_day(string $now, string $tradingDay, string $state): void
    {
        $p = ReportPeriod::for('today', null, null, self::at($now));

        $this->assertSame($tradingDay . ' 05:00', self::f($p->start));
        if ($state === 'so far') {
            $this->assertSame(self::f(self::at($now)), self::f($p->end));
            $this->assertStringEndsWith('· μέχρι τώρα', $p->label);
        } else {
            // Never past 02:00: nothing is "so far" once the trading day has closed.
            $this->assertSame((new DateTimeImmutable($tradingDay . ' 05:00'))->modify('+1 day')->format('Y-m-d') . ' 02:00', self::f($p->end));
            $this->assertStringNotContainsString('μέχρι τώρα', $p->label);
        }
    }

    public function test_today_at_one_in_the_morning_is_cut_at_the_same_clock_time_a_week_earlier(): void
    {
        $p = ReportPeriod::for('today', null, null, self::at('2026-10-21 01:00'));

        $this->assertSame(
            ['2026-10-20 05:00', '2026-10-21 01:00', '2026-10-13 05:00', '2026-10-14 01:00'],
            self::window($p),
        );
    }

    public function test_today_once_closed_is_compared_with_the_whole_of_the_earlier_day(): void
    {
        $p = ReportPeriod::for('today', null, null, self::at('2026-10-21 03:30'));

        $this->assertSame(
            ['2026-10-20 05:00', '2026-10-21 02:00', '2026-10-13 05:00', '2026-10-14 02:00'],
            self::window($p),
        );
    }

    public function test_today_at_the_moment_the_day_opens_is_an_empty_window_not_the_previous_day(): void
    {
        $p = ReportPeriod::for('today', null, null, self::at('2026-10-21 05:00'));

        $this->assertSame(
            ['2026-10-21 05:00', '2026-10-21 05:00', '2026-10-14 05:00', '2026-10-14 05:00'],
            self::window($p),
        );
    }

    public static function everyWeekday(): array
    {
        return [
            'Monday' => ['2026-10-19 14:00', 'Δευτέρα 19 Οκτ 2026', 'της προηγούμενης Δευτέρας'],
            'Tuesday' => ['2026-10-20 14:00', 'Τρίτη 20 Οκτ 2026', 'της προηγούμενης Τρίτης'],
            'Wednesday' => ['2026-10-21 14:00', 'Τετάρτη 21 Οκτ 2026', 'της προηγούμενης Τετάρτης'],
            'Thursday' => ['2026-10-22 14:00', 'Πέμπτη 22 Οκτ 2026', 'της προηγούμενης Πέμπτης'],
            'Friday' => ['2026-10-23 14:00', 'Παρασκευή 23 Οκτ 2026', 'της προηγούμενης Παρασκευής'],
            'Saturday (neuter)' => ['2026-10-24 14:00', 'Σάββατο 24 Οκτ 2026', 'του προηγούμενου Σαββάτου'],
            'Sunday' => ['2026-10-25 14:00', 'Κυριακή 25 Οκτ 2026', 'της προηγούμενης Κυριακής'],
        ];
    }

    #[DataProvider('everyWeekday')]
    public function test_today_names_its_weekday_and_the_weekday_it_is_compared_with(string $now, string $weekday, string $previous): void
    {
        $p = ReportPeriod::for('today', null, null, self::at($now));

        $this->assertSame($weekday . ' · μέχρι τώρα', $p->label);
        $this->assertSame('έναντι ' . $previous, $p->comparisonLabel);
    }

    // ------------------------------------------------------------ yesterday

    public function test_yesterday_is_the_whole_previous_trading_day_compared_with_the_same_weekday_a_week_earlier(): void
    {
        $p = ReportPeriod::for('yesterday', null, null, self::at('2026-10-20 14:00'));

        $this->assertSame(
            ['2026-10-19 05:00', '2026-10-20 02:00', '2026-10-12 05:00', '2026-10-13 02:00'],
            self::window($p),
        );
        $this->assertSame('Δευτέρα 19 Οκτ 2026', $p->label);
        $this->assertSame('έναντι της Δευτέρας της προηγούμενης εβδομάδας', $p->comparisonLabel);
        $this->assertTrue($p->reportable);
    }

    public function test_yesterday_at_one_in_the_morning_is_two_calendar_days_back(): void
    {
        // 01:00 on the 21st is still the 20th's trading day, so "yesterday" is the 19th.
        $p = ReportPeriod::for('yesterday', null, null, self::at('2026-10-21 01:00'));

        $this->assertSame(
            ['2026-10-19 05:00', '2026-10-20 02:00', '2026-10-12 05:00', '2026-10-13 02:00'],
            self::window($p),
        );
    }

    public function test_yesterday_is_still_the_same_window_at_five_oclock_sharp(): void
    {
        $before = ReportPeriod::for('yesterday', null, null, self::at('2026-10-21 04:59'));
        $after = ReportPeriod::for('yesterday', null, null, self::at('2026-10-21 05:00'));

        $this->assertSame('2026-10-19 05:00', self::f($before->start));
        $this->assertSame('2026-10-20 05:00', self::f($after->start));
    }

    // ----------------------------------------------------------------- week

    public function test_week_is_one_continuous_range_from_monday_five_to_now(): void
    {
        $p = ReportPeriod::for('week', null, null, self::at('2026-10-20 14:00'));

        // Not a union of two trading windows: the 02:00-05:00 gap on Tuesday morning is inside it.
        $this->assertSame(
            ['2026-10-19 05:00', '2026-10-20 14:00', '2026-10-12 05:00', '2026-10-13 14:00'],
            self::window($p),
        );
        $this->assertSame('Δευ 19 – Τρί 20 Οκτ 2026', $p->label);
        $this->assertSame('έναντι της προηγούμενης εβδομάδας', $p->comparisonLabel);
    }

    public function test_week_on_a_sunday_still_starts_the_monday_before_and_not_the_next_one(): void
    {
        $p = ReportPeriod::for('week', null, null, self::at('2026-10-18 23:00'));

        $this->assertSame(
            ['2026-10-12 05:00', '2026-10-18 23:00', '2026-10-05 05:00', '2026-10-11 23:00'],
            self::window($p),
        );
        $this->assertSame('Δευ 12 – Κυρ 18 Οκτ 2026', $p->label);
    }

    public function test_week_on_monday_morning_before_five_is_still_last_week(): void
    {
        $p = ReportPeriod::for('week', null, null, self::at('2026-10-19 04:59'));

        $this->assertSame(
            ['2026-10-12 05:00', '2026-10-19 04:59', '2026-10-05 05:00', '2026-10-12 04:59'],
            self::window($p),
        );
        $this->assertSame('Δευ 12 – Κυρ 18 Οκτ 2026', $p->label);
    }

    public function test_week_at_monday_five_oclock_is_the_new_week(): void
    {
        $p = ReportPeriod::for('week', null, null, self::at('2026-10-19 05:00'));

        $this->assertSame(
            ['2026-10-19 05:00', '2026-10-19 05:00', '2026-10-12 05:00', '2026-10-12 05:00'],
            self::window($p),
        );
        $this->assertSame('Δευ 19 Οκτ 2026', $p->label);
    }

    public function test_week_at_one_on_a_tuesday_morning_ends_its_label_on_monday(): void
    {
        $p = ReportPeriod::for('week', null, null, self::at('2026-10-20 01:00'));

        $this->assertSame('Δευ 19 Οκτ 2026', $p->label);
        $this->assertSame('2026-10-20 01:00', self::f($p->end));
    }

    public function test_week_label_names_both_months_when_it_straddles_them_and_both_years_when_it_straddles_a_year(): void
    {
        $months = ReportPeriod::for('week', null, null, self::at('2026-10-01 14:00')); // Thursday
        $this->assertSame('Δευ 28 Σεπ – Πέμ 1 Οκτ 2026', $months->label);

        $years = ReportPeriod::for('week', null, null, self::at('2027-01-03 14:00')); // Sunday
        $this->assertSame('Δευ 28 Δεκ 2026 – Κυρ 3 Ιαν 2027', $years->label);
        $this->assertSame('2026-12-28 05:00', self::f($years->start));
    }

    public function test_a_week_across_the_autumn_change_compares_the_same_wall_clock_time_not_the_same_number_of_hours(): void
    {
        // Sunday 1 Nov 14:00; the comparison window runs through the night of 25 Oct when the clocks go back.
        $p = ReportPeriod::for('week', null, null, self::at('2026-11-01 14:00'));

        $this->assertSame(
            ['2026-10-26 05:00', '2026-11-01 14:00', '2026-10-19 05:00', '2026-10-25 14:00'],
            self::window($p),
        );
        $this->assertSame('EEST', $p->comparisonStart->format('T'));
        $this->assertSame('EET', $p->comparisonEnd->format('T'));
    }

    public function test_a_week_across_the_spring_change_compares_the_same_wall_clock_time(): void
    {
        $p = ReportPeriod::for('week', null, null, self::at('2026-04-05 14:00'));

        $this->assertSame(
            ['2026-03-30 05:00', '2026-04-05 14:00', '2026-03-23 05:00', '2026-03-29 14:00'],
            self::window($p),
        );
        $this->assertSame('EET', $p->comparisonStart->format('T'));
        $this->assertSame('EEST', $p->comparisonEnd->format('T'));
    }

    public function test_the_first_week_after_a_clock_change_is_compared_with_the_same_wall_clock_time_the_week_before(): void
    {
        // Monday 26 Oct 14:00 is winter time; Monday 19 Oct 14:00 was summer time. 168 elapsed hours would say 15:00.
        $autumn = ReportPeriod::for('week', null, null, self::at('2026-10-26 14:00'));
        $this->assertSame(
            ['2026-10-26 05:00', '2026-10-26 14:00', '2026-10-19 05:00', '2026-10-19 14:00'],
            self::window($autumn),
        );

        // Monday 30 Mar 14:00 is summer time; Monday 23 Mar 14:00 was winter time. 168 elapsed hours would say 13:00.
        $spring = ReportPeriod::for('week', null, null, self::at('2026-03-30 14:00'));
        $this->assertSame(
            ['2026-03-30 05:00', '2026-03-30 14:00', '2026-03-23 05:00', '2026-03-23 14:00'],
            self::window($spring),
        );
    }

    // ---------------------------------------------------------------- month

    public function test_month_is_the_first_at_five_to_now_compared_with_the_same_number_of_days_of_the_month_before(): void
    {
        $p = ReportPeriod::for('month', null, null, self::at('2026-10-20 14:00'));

        $this->assertSame(
            ['2026-10-01 05:00', '2026-10-20 14:00', '2026-09-01 05:00', '2026-09-20 14:00'],
            self::window($p),
        );
        $this->assertSame('1 – 20 Οκτ 2026', $p->label);
        $this->assertSame('έναντι των ίδιων ημερών του Σεπτεμβρίου', $p->comparisonLabel);
    }

    public function test_month_on_the_first_is_one_day_and_says_so(): void
    {
        $p = ReportPeriod::for('month', null, null, self::at('2026-10-01 14:00'));

        $this->assertSame(['2026-10-01 05:00', '2026-10-01 14:00', '2026-09-01 05:00', '2026-09-01 14:00'], self::window($p));
        $this->assertSame('1 Οκτ 2026', $p->label);
    }

    public function test_month_at_one_in_the_morning_on_the_first_is_still_the_month_before(): void
    {
        $p = ReportPeriod::for('month', null, null, self::at('2026-11-01 01:00'));

        $this->assertSame(
            // Thirty-one days of October (less four hours) against September's thirty: all of September.
            ['2026-10-01 05:00', '2026-11-01 01:00', '2026-09-01 05:00', '2026-10-01 05:00'],
            self::window($p),
        );
        $this->assertSame('1 – 31 Οκτ 2026', $p->label);
        $this->assertSame('έναντι των ίδιων ημερών του Σεπτεμβρίου', $p->comparisonLabel);
    }

    public function test_month_flips_at_five_oclock_on_the_first_not_at_midnight(): void
    {
        $before = ReportPeriod::for('month', null, null, self::at('2026-11-01 04:59'));
        $after = ReportPeriod::for('month', null, null, self::at('2026-11-01 05:00'));

        $this->assertSame('2026-10-01 05:00', self::f($before->start));
        $this->assertSame('2026-11-01 05:00', self::f($after->start));
        $this->assertSame('2026-11-01 05:00', self::f($after->end));
    }

    public function test_month_on_the_31st_is_compared_with_all_of_a_shorter_month_and_no_more(): void
    {
        $p = ReportPeriod::for('month', null, null, self::at('2026-03-31 14:00'));

        // February has 28 days: the comparison stops at the end of the continuous February range, which is
        // March's own start, and does not run on into March.
        $this->assertSame(
            ['2026-03-01 05:00', '2026-03-31 14:00', '2026-02-01 05:00', '2026-03-01 05:00'],
            self::window($p),
        );
        $this->assertSame('έναντι των ίδιων ημερών του Φεβρουαρίου', $p->comparisonLabel);
    }

    public function test_month_on_the_31st_against_a_31_day_month_keeps_every_day(): void
    {
        $p = ReportPeriod::for('month', null, null, self::at('2026-10-31 14:00'));

        // September has 30: 31 days of October against all of September.
        $this->assertSame('2026-10-01 05:00', self::f($p->comparisonEnd));

        $q = ReportPeriod::for('month', null, null, self::at('2026-12-31 14:00')); // November has 30
        $this->assertSame('2026-12-01 05:00', self::f($q->comparisonEnd));

        $r = ReportPeriod::for('month', null, null, self::at('2026-08-31 14:00')); // July has 31
        $this->assertSame(['2026-07-01 05:00', '2026-07-31 14:00'], [self::f($r->comparisonStart), self::f($r->comparisonEnd)]);
    }

    public function test_month_in_january_compares_with_december_of_the_year_before(): void
    {
        $p = ReportPeriod::for('month', null, null, self::at('2027-01-15 14:00'));

        $this->assertSame(
            ['2027-01-01 05:00', '2027-01-15 14:00', '2026-12-01 05:00', '2026-12-15 14:00'],
            self::window($p),
        );
        $this->assertSame('έναντι των ίδιων ημερών του Δεκεμβρίου', $p->comparisonLabel);
    }

    public function test_a_month_comparison_across_the_spring_change_keeps_the_wall_clock_time(): void
    {
        // April's 30 days 9 hours against March 1 05:00 (EET): 29 Mar's change moved the clock an hour in between.
        $p = ReportPeriod::for('month', null, null, self::at('2026-04-30 14:00'));

        $this->assertSame(
            ['2026-04-01 05:00', '2026-04-30 14:00', '2026-03-01 05:00', '2026-03-30 14:00'],
            self::window($p),
        );
    }

    // --------------------------------------------------------------- custom

    public function test_custom_is_whole_trading_days_from_five_on_from_to_two_after_to(): void
    {
        $p = ReportPeriod::for('custom', '2026-10-20', '2026-10-22', self::at('2026-10-27 12:00'));

        $this->assertSame(['2026-10-20 05:00', '2026-10-23 02:00'], [self::f($p->start), self::f($p->end)]);
        $this->assertSame('20 – 22 Οκτ 2026', $p->label);
        $this->assertTrue($p->reportable);
    }

    public function test_custom_has_no_comparison_at_all(): void
    {
        $p = ReportPeriod::for('custom', '2026-10-20', '2026-10-22', self::at('2026-10-27 12:00'));

        $this->assertNull($p->comparisonStart);
        $this->assertNull($p->comparisonEnd);
        $this->assertSame('', $p->comparisonLabel);
    }

    public function test_custom_does_not_depend_on_now(): void
    {
        $a = ReportPeriod::for('custom', '2026-10-20', '2026-10-22', self::at('2026-10-27 12:00'));
        $b = ReportPeriod::for('custom', '2026-10-20', '2026-10-22', self::at('2027-05-02 03:00'));

        $this->assertSame(self::window($a), self::window($b));
        $this->assertSame($a->label, $b->label);
    }

    public function test_custom_one_day_is_labelled_as_one_day(): void
    {
        $p = ReportPeriod::for('custom', '2026-10-20', '2026-10-20', self::at('2026-10-27 12:00'));

        $this->assertSame('20 Οκτ 2026', $p->label);
        $this->assertSame(['2026-10-20 05:00', '2026-10-21 02:00'], [self::f($p->start), self::f($p->end)]);
    }

    public function test_custom_label_names_the_months_and_years_it_spans(): void
    {
        $months = ReportPeriod::for('custom', '2026-09-28', '2026-10-04', self::at('2026-10-27 12:00'));
        $this->assertSame('28 Σεπ – 4 Οκτ 2026', $months->label);

        $years = ReportPeriod::for('custom', '2026-12-30', '2027-01-02', self::at('2027-02-01 12:00'));
        $this->assertSame('30 Δεκ 2026 – 2 Ιαν 2027', $years->label);
    }

    public static function unusableCustomRanges(): array
    {
        return [
            'no from' => [null, '2026-10-22'],
            'no to' => ['2026-10-20', null],
            'neither' => [null, null],
            'empty' => ['', ''],
            'not a date' => ['yesterday', '2026-10-22'],
            'wrong order of fields' => ['20-10-2026', '22-10-2026'],
            'impossible day' => ['2026-02-30', '2026-03-02'],
            'impossible month' => ['2026-13-01', '2026-13-02'],
            'trailing junk' => ['2026-10-20 05:00', '2026-10-22'],
            'to before from' => ['2026-10-22', '2026-10-20'],
        ];
    }

    #[DataProvider('unusableCustomRanges')]
    public function test_custom_refuses_a_range_it_cannot_read_or_that_runs_backwards(?string $from, ?string $to): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReportPeriod::for('custom', $from, $to, self::at('2026-10-27 12:00'));
    }

    public function test_from_and_to_are_ignored_by_every_period_but_custom(): void
    {
        $now = self::at('2026-10-20 14:00');

        foreach (['today', 'yesterday', 'week', 'month'] as $name) {
            $this->assertSame(
                self::window(ReportPeriod::for($name, null, null, $now)),
                self::window(ReportPeriod::for($name, 'garbage', '1999-01-01', $now)),
                $name,
            );
        }
    }

    public function test_for_refuses_an_unknown_period(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReportPeriod::for('rubbish', null, null, self::at('2026-10-20 14:00'));
    }

    // ------------------------------------------------------------ timezone

    public static function everyPeriodWithAnAthensNow(): array
    {
        return [
            'today' => ['today', null, null],
            'yesterday' => ['yesterday', null, null],
            'week' => ['week', null, null],
            'month' => ['month', null, null],
            'custom' => ['custom', '2026-10-20', '2026-10-22'],
        ];
    }

    #[DataProvider('everyPeriodWithAnAthensNow')]
    public function test_every_window_is_built_in_the_timezone_of_now(string $period, ?string $from, ?string $to): void
    {
        $p = ReportPeriod::for($period, $from, $to, self::at('2026-10-27 14:00'));

        foreach (['start', 'end', 'comparisonStart', 'comparisonEnd'] as $field) {
            if ($p->$field === null) {
                $this->assertSame('custom', $period, $field);
                continue;
            }
            $this->assertSame('Europe/Athens', $p->$field->getTimezone()->getName(), "{$period} {$field}");
        }
    }

    public function test_a_custom_range_is_athens_wall_clock_time_and_not_utc(): void
    {
        $p = ReportPeriod::for('custom', '2026-10-20', '2026-10-22', self::at('2026-10-27 14:00'));

        // 05:00 and 02:00 in Athens (EEST, UTC+3) are 02:00 and 23:00 UTC.
        $this->assertSame(strtotime('2026-10-20 02:00:00 UTC'), $p->start->getTimestamp());
        $this->assertSame(strtotime('2026-10-22 23:00:00 UTC'), $p->end->getTimestamp());
        $this->assertSame('Europe/Athens', $p->start->getTimezone()->getName());
        $this->assertSame('Europe/Athens', $p->end->getTimezone()->getName());
    }

    public function test_a_custom_range_in_winter_time_is_two_hours_from_utc(): void
    {
        $p = ReportPeriod::for('custom', '2026-12-01', '2026-12-01', self::at('2026-12-10 14:00'));

        $this->assertSame(strtotime('2026-12-01 03:00:00 UTC'), $p->start->getTimestamp());
        $this->assertSame(strtotime('2026-12-02 00:00:00 UTC'), $p->end->getTimestamp());
    }

    // ------------------------------------------- the Greek copy, entry by entry

    public static function everyMonthAbbreviation(): array
    {
        $names = ['Ιαν', 'Φεβ', 'Μαρ', 'Απρ', 'Μαΐ', 'Ιουν', 'Ιουλ', 'Αυγ', 'Σεπ', 'Οκτ', 'Νοε', 'Δεκ'];
        $rows = [];
        foreach ($names as $i => $name) {
            $rows[$name] = [sprintf('2026-%02d-15', $i + 1), '15 ' . $name . ' 2026'];
        }

        return $rows;
    }

    #[DataProvider('everyMonthAbbreviation')]
    public function test_every_month_abbreviation_in_a_label(string $day, string $label): void
    {
        $this->assertSame($label, ReportPeriod::for('custom', $day, $day, self::at('2026-12-31 12:00'))->label);
    }

    public static function everyMonthTheComparisonCanNameInTheGenitive(): array
    {
        // "Now" in month N compares with month N-1.
        $names = ['Ιανουαρίου', 'Φεβρουαρίου', 'Μαρτίου', 'Απριλίου', 'Μαΐου', 'Ιουνίου',
            'Ιουλίου', 'Αυγούστου', 'Σεπτεμβρίου', 'Οκτωβρίου', 'Νοεμβρίου', 'Δεκεμβρίου'];
        $rows = [];
        foreach ($names as $i => $name) {
            $now = $i === 11 ? '2027-01-15 14:00' : sprintf('2026-%02d-15 14:00', $i + 2);
            $rows[$name] = [$now, 'έναντι των ίδιων ημερών του ' . $name];
        }

        return $rows;
    }

    #[DataProvider('everyMonthTheComparisonCanNameInTheGenitive')]
    public function test_every_month_genitive_in_the_month_comparison_label(string $now, string $label): void
    {
        $this->assertSame($label, ReportPeriod::for('month', null, null, self::at($now))->comparisonLabel);
    }

    public static function yesterdayOnEveryWeekday(): array
    {
        // "Now" is 14:00 the day after the weekday under test.
        return [
            'Monday' => ['2026-10-20 14:00', 'Δευτέρα 19 Οκτ 2026', 'έναντι της Δευτέρας της προηγούμενης εβδομάδας'],
            'Tuesday' => ['2026-10-21 14:00', 'Τρίτη 20 Οκτ 2026', 'έναντι της Τρίτης της προηγούμενης εβδομάδας'],
            'Wednesday' => ['2026-10-22 14:00', 'Τετάρτη 21 Οκτ 2026', 'έναντι της Τετάρτης της προηγούμενης εβδομάδας'],
            'Thursday' => ['2026-10-23 14:00', 'Πέμπτη 22 Οκτ 2026', 'έναντι της Πέμπτης της προηγούμενης εβδομάδας'],
            'Friday' => ['2026-10-24 14:00', 'Παρασκευή 23 Οκτ 2026', 'έναντι της Παρασκευής της προηγούμενης εβδομάδας'],
            'Saturday' => ['2026-10-25 14:00', 'Σάββατο 24 Οκτ 2026', 'έναντι του Σαββάτου της προηγούμενης εβδομάδας'],
            'Sunday' => ['2026-10-26 14:00', 'Κυριακή 25 Οκτ 2026', 'έναντι της Κυριακής της προηγούμενης εβδομάδας'],
        ];
    }

    #[DataProvider('yesterdayOnEveryWeekday')]
    public function test_yesterday_names_every_weekday_and_its_comparison_weekday(string $now, string $label, string $vs): void
    {
        $p = ReportPeriod::for('yesterday', null, null, self::at($now));

        $this->assertSame($label, $p->label);
        $this->assertSame($vs, $p->comparisonLabel);
    }

    public static function weekEndingOnEveryWeekday(): array
    {
        return [
            'Monday' => ['2026-10-19 14:00', 'Δευ 19 Οκτ 2026'],
            'Tuesday' => ['2026-10-20 14:00', 'Δευ 19 – Τρί 20 Οκτ 2026'],
            'Wednesday' => ['2026-10-21 14:00', 'Δευ 19 – Τετ 21 Οκτ 2026'],
            'Thursday' => ['2026-10-22 14:00', 'Δευ 19 – Πέμ 22 Οκτ 2026'],
            'Friday' => ['2026-10-23 14:00', 'Δευ 19 – Παρ 23 Οκτ 2026'],
            'Saturday' => ['2026-10-24 14:00', 'Δευ 19 – Σάβ 24 Οκτ 2026'],
            'Sunday' => ['2026-10-25 14:00', 'Δευ 19 – Κυρ 25 Οκτ 2026'],
        ];
    }

    #[DataProvider('weekEndingOnEveryWeekday')]
    public function test_week_label_abbreviates_every_weekday(string $now, string $label): void
    {
        $this->assertSame($label, ReportPeriod::for('week', null, null, self::at($now))->label);
    }

    // ------------------------------------------------- the trading day, DST

    public static function theDaysAroundTheClockChanges(): array
    {
        return [
            'the day that ends on the night the clocks go forward' => ['2026-03-28'],
            'the first day on summer time' => ['2026-03-29'],
            'the day after' => ['2026-03-30'],
            'the day that ends on the night the clocks go back' => ['2026-10-24'],
            'the first day back on winter time' => ['2026-10-25'],
            'the day after that' => ['2026-10-26'],
        ];
    }

    #[DataProvider('theDaysAroundTheClockChanges')]
    public function test_a_trading_day_is_exactly_21_hours_and_ends_at_two_by_the_wall_clock(string $day): void
    {
        $p = ReportPeriod::for('custom', $day, $day, self::at('2026-12-01 12:00'));

        $this->assertSame(21 * 3600, $p->end->getTimestamp() - $p->start->getTimestamp());
        $this->assertSame('05:00', $p->start->format('H:i'));
        // Both transitions fall in the 02:00-05:00 dead zone, so 21 elapsed hours and 02:00 coincide.
        $this->assertSame('02:00', $p->end->format('H:i'));
    }

    public static function opensAtFiveOnTheClockChangeDays(): array
    {
        return [
            // After the clocks go forward at 03:00 the 05:30 reading is already 2.5 hours into the day, but a
            // naive "now minus five hours" lands on 23:30 the day before and reports yesterday.
            'spring 05:30' => ['2026-03-29 05:30', '2026-03-29 05:00'],
            'spring 04:30 is still the day before' => ['2026-03-29 04:30', '2026-03-28 05:00'],
            // After the clocks go back, 04:30 is still the night before; "now minus five hours" calls it today.
            'autumn 04:30 is still the day before' => ['2026-10-25 04:30', '2026-10-24 05:00'],
            'autumn 05:30' => ['2026-10-25 05:30', '2026-10-25 05:00'],
        ];
    }

    #[DataProvider('opensAtFiveOnTheClockChangeDays')]
    public function test_the_day_opens_at_five_by_the_wall_clock_even_on_the_days_the_clocks_change(string $now, string $expectedStart): void
    {
        $p = ReportPeriod::for('today', null, null, self::at($now));

        $this->assertSame($expectedStart, self::f($p->start));
    }

    public function test_today_on_a_clock_change_day_compares_the_same_wall_clock_time_a_week_earlier(): void
    {
        $autumn = ReportPeriod::for('today', null, null, self::at('2026-10-25 14:00'));
        $this->assertSame(
            ['2026-10-25 05:00', '2026-10-25 14:00', '2026-10-18 05:00', '2026-10-18 14:00'],
            self::window($autumn),
        );
        // Last week was still summer time: a fixed 7 * 24 hours would land on 15:00.
        $this->assertSame('EEST', $autumn->comparisonEnd->format('T'));

        $spring = ReportPeriod::for('today', null, null, self::at('2026-03-29 14:00'));
        $this->assertSame(
            ['2026-03-29 05:00', '2026-03-29 14:00', '2026-03-22 05:00', '2026-03-22 14:00'],
            self::window($spring),
        );
        $this->assertSame('EET', $spring->comparisonEnd->format('T'));
    }

    public function test_the_timezone_is_the_one_of_the_now_it_is_given(): void
    {
        $p = ReportPeriod::for('today', null, null, self::at('2026-10-20 14:00', 'UTC'));

        $this->assertSame('UTC', $p->start->getTimezone()->getName());
        $this->assertSame(['2026-10-20 05:00', '2026-10-20 14:00', '2026-10-13 05:00', '2026-10-13 14:00'], self::window($p));
    }

    // ------------------------------------------------- the price-format cutoff

    public function test_the_cutoff_is_the_first_of_january_2024(): void
    {
        $this->assertSame('2024-01-01', ReportPeriod::FORMAT_CHANGED_AT);
    }

    public function test_a_range_wholly_after_the_cutoff_is_reportable_and_untouched(): void
    {
        $p = ReportPeriod::for('custom', '2024-08-01', '2024-08-31', self::at('2026-10-27 12:00'));

        $this->assertTrue($p->reportable);
        $this->assertNull($p->truncatedAt);
        $this->assertSame(['2024-08-01 05:00', '2024-09-01 02:00'], [self::f($p->start), self::f($p->end)]);
    }

    public function test_a_range_ending_before_the_cutoff_is_not_reportable(): void
    {
        $p = ReportPeriod::for('custom', '2023-08-01', '2023-08-31', self::at('2026-10-27 12:00'));

        $this->assertFalse($p->reportable);
        // It still says what was asked for, so the screen can show it, and it is not presented as truncated.
        $this->assertSame('2023-08-01 05:00', self::f($p->start));
        $this->assertNull($p->truncatedAt);
    }

    public function test_the_last_trading_day_that_ends_before_the_cutoff_is_not_reportable_but_the_next_one_is(): void
    {
        // 30 Dec ends at 02:00 on 31 Dec; 31 Dec ends at 02:00 on 1 Jan, two hours past the cutoff.
        $before = ReportPeriod::for('custom', '2023-12-30', '2023-12-30', self::at('2026-10-27 12:00'));
        $this->assertFalse($before->reportable);

        $across = ReportPeriod::for('custom', '2023-12-31', '2023-12-31', self::at('2026-10-27 12:00'));
        $this->assertTrue($across->reportable);
        $this->assertSame('2024-01-01 00:00', self::f($across->start));
        $this->assertSame('2024-01-01 02:00', self::f($across->end));
    }

    public function test_a_range_straddling_the_cutoff_reports_only_the_covered_part_and_says_where_it_was_cut(): void
    {
        $p = ReportPeriod::for('custom', '2023-12-20', '2024-01-10', self::at('2026-10-27 12:00'));

        $this->assertTrue($p->reportable);
        $this->assertSame('2024-01-01 00:00', self::f($p->start));
        $this->assertSame('2024-01-01 00:00', self::f($p->truncatedAt));
        $this->assertSame('2024-01-11 02:00', self::f($p->end));
        // The label is what was asked for, not what is covered.
        $this->assertSame('20 Δεκ 2023 – 10 Ιαν 2024', $p->label);
    }

    public function test_a_range_ending_exactly_on_the_cutoff_covers_nothing(): void
    {
        // Monday 2024-01-01 00:00: the trading day is Sunday the 31st, and the week runs to "now".
        $at = ReportPeriod::for('week', null, null, self::at('2024-01-01 00:00'));
        $this->assertFalse($at->reportable);

        $after = ReportPeriod::for('week', null, null, self::at('2024-01-01 00:01'));
        $this->assertTrue($after->reportable);
        $this->assertSame('2024-01-01 00:00', self::f($after->start));
        $this->assertSame('2024-01-01 00:00', self::f($after->truncatedAt));
    }

    public function test_the_cutoff_is_midnight_in_the_timezone_of_now(): void
    {
        $athens = ReportPeriod::for('custom', '2023-12-31', '2023-12-31', self::at('2026-10-27 12:00'));
        $utc = ReportPeriod::for('custom', '2023-12-31', '2023-12-31', self::at('2026-10-27 12:00', 'UTC'));

        $this->assertSame(strtotime('2023-12-31 22:00:00 UTC'), $athens->truncatedAt->getTimestamp());
        $this->assertSame(strtotime('2024-01-01 00:00:00 UTC'), $utc->truncatedAt->getTimestamp());
    }

    public function test_a_comparison_that_reaches_before_the_cutoff_is_dropped_whole_not_half_covered(): void
    {
        // Tuesday 2024-01-02: the week started Monday the 1st, so last week is wholly December 2023.
        $week = ReportPeriod::for('week', null, null, self::at('2024-01-02 14:00'));
        $this->assertSame('2024-01-01 05:00', self::f($week->start));
        $this->assertNull($week->comparisonStart);
        $this->assertNull($week->comparisonEnd);
        $this->assertSame('', $week->comparisonLabel);

        $today = ReportPeriod::for('today', null, null, self::at('2024-01-03 14:00'));
        $this->assertNull($today->comparisonStart);
        $this->assertSame('', $today->comparisonLabel);

        $month = ReportPeriod::for('month', null, null, self::at('2024-01-15 14:00'));
        $this->assertNull($month->comparisonStart);
        $this->assertSame('', $month->comparisonLabel);
    }

    public function test_a_comparison_just_inside_the_cutoff_is_kept(): void
    {
        $p = ReportPeriod::for('today', null, null, self::at('2024-01-08 14:00'));

        $this->assertSame('2024-01-01 05:00', self::f($p->comparisonStart));
        $this->assertSame('2024-01-01 14:00', self::f($p->comparisonEnd));
        $this->assertSame('έναντι της προηγούμενης Δευτέρας', $p->comparisonLabel);
    }

    // ------------------------------------------------------------- sanitise

    public static function everyPeriod(): array
    {
        return array_map(static fn(string $p) => [$p], ReportPeriod::PERIODS);
    }

    #[DataProvider('everyPeriod')]
    public function test_sanitise_keeps_a_known_period(string $period): void
    {
        $this->assertSame($period, ReportPeriod::sanitise($period));
    }

    public static function stalePeriods(): array
    {
        return [
            'rubbish' => ['rubbish'],
            'null' => [null],
            'empty' => [''],
            'wrong case' => ['TODAY'],
            'padded' => [' week'],
            'numeric' => ['0'],
        ];
    }

    #[DataProvider('stalePeriods')]
    public function test_sanitise_turns_anything_else_into_today(?string $stale): void
    {
        $this->assertSame('today', ReportPeriod::sanitise($stale));
    }

    public function test_the_periods_are_the_five_the_api_speaks(): void
    {
        $this->assertSame(['today', 'yesterday', 'week', 'month', 'custom'], ReportPeriod::PERIODS);
    }
}
