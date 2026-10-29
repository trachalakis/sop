<?php

declare(strict_types=1);

namespace Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * What a reporting period means: its window, the window it is compared with, and the Greek copy that
 * describes both. Pure -- it never reads the clock or the database; the caller passes "now".
 *
 * The trading day is the one `Application\Actions\Admin\Report` already uses: it opens at 05:00 and runs 21
 * hours, to 02:00. A request made between 00:00 and 04:59 therefore belongs to the previous trading day (the
 * legacy page decides this with `format('G') <= 4`, and so does this class). Both DST transitions fall
 * inside the 02:00-05:00 dead zone, so a trading day never straddles one: 21 elapsed hours and the
 * 02:00 wall clock are the same instant. A week or a month, being many days, does straddle them, which is why
 * comparison windows are shifted by wall-clock days and not by a fixed number of seconds.
 *
 * Every date is built in the timezone of the `$now` that is passed in, and the callers that make one build it
 * in {@see self::TIMEZONE}: a trading day is an Athens wall-clock notion, so it must not be whatever
 * `date.timezone` the host happens to have.
 */
final class ReportPeriod
{
    /**
     * The zone every reporting figure is computed in: the trading day, the hour buckets, the export's time column.
     * A caller builds its "now" from this -- `new DateTimeImmutable('now', new DateTimeZone(ReportPeriod::TIMEZONE))`
     * -- and not from PHP's default zone, which nothing in the application sets.
     */
    public const TIMEZONE = 'Europe/Athens';

    /**
     * Orders before this are in the old price format (spec 0.1.1) and cannot be reported.
     *
     * Twin of `FORMAT_CHANGED_AT` in migrations/convert_2023_order_entries_to_current_price_format.php, which is
     * standalone and cannot load this class: the same date, written twice. Change one and go and change the other.
     */
    public const FORMAT_CHANGED_AT = '2024-01-01';

    public const PERIODS = ['today', 'yesterday', 'week', 'month', 'custom'];

    private const DAY_OPENS_AT_HOUR = 5;
    private const DAY_LENGTH_HOURS = 21;

    private const WEEKDAYS = ['Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο', 'Κυριακή'];
    private const WEEKDAYS_SHORT = ['Δευ', 'Τρί', 'Τετ', 'Πέμ', 'Παρ', 'Σάβ', 'Κυρ'];
    /** Genitive with its article: "έναντι της Τρίτης της προηγούμενης εβδομάδας". */
    private const WEEKDAYS_GENITIVE = [
        'της Δευτέρας', 'της Τρίτης', 'της Τετάρτης', 'της Πέμπτης', 'της Παρασκευής', 'του Σαββάτου', 'της Κυριακής',
    ];
    /** "έναντι της προηγούμενης Τρίτης": the same weekday, last week. */
    private const WEEKDAYS_PREVIOUS = [
        'της προηγούμενης Δευτέρας', 'της προηγούμενης Τρίτης', 'της προηγούμενης Τετάρτης',
        'της προηγούμενης Πέμπτης', 'της προηγούμενης Παρασκευής', 'του προηγούμενου Σαββάτου',
        'της προηγούμενης Κυριακής',
    ];
    private const MONTHS_SHORT = ['Ιαν', 'Φεβ', 'Μαρ', 'Απρ', 'Μαΐ', 'Ιουν', 'Ιουλ', 'Αυγ', 'Σεπ', 'Οκτ', 'Νοε', 'Δεκ'];
    private const MONTHS_GENITIVE = [
        'Ιανουαρίου', 'Φεβρουαρίου', 'Μαρτίου', 'Απριλίου', 'Μαΐου', 'Ιουνίου',
        'Ιουλίου', 'Αυγούστου', 'Σεπτεμβρίου', 'Οκτωβρίου', 'Νοεμβρίου', 'Δεκεμβρίου',
    ];

    private function __construct(
        public readonly string $period,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly ?DateTimeImmutable $comparisonStart,
        public readonly ?DateTimeImmutable $comparisonEnd,
        public readonly string $label,
        public readonly string $comparisonLabel,
        public readonly ?DateTimeImmutable $truncatedAt,
        public readonly bool $reportable,
    ) {
    }

    /** A member of PERIODS; anything else (a stale bookmark, null) is "today". */
    public static function sanitise(?string $period): string
    {
        return in_array($period, self::PERIODS, true) ? $period : 'today';
    }

    /**
     * @throws InvalidArgumentException for an unknown period, and for a custom range whose `from`/`to` are
     *         missing, not real Y-m-d dates, or in the wrong order. `from`/`to` are ignored otherwise.
     */
    public static function for(string $period, ?string $from, ?string $to, DateTimeImmutable $now): self
    {
        if (!in_array($period, self::PERIODS, true)) {
            throw new InvalidArgumentException("Unknown report period '{$period}'.");
        }

        $today = self::tradingDayStart($now);

        switch ($period) {
            case 'today':
                $start = $today;
                $end = min($now, self::dayEnd($start));
                $open = $now < self::dayEnd($start);
                $label = self::weekdayName($start) . ' ' . self::dayMonthYear($start)
                    . ($open ? ' · μέχρι τώρα' : '');
                $compStart = $start->modify('-7 days');
                $compEnd = min($end->modify('-7 days'), self::dayEnd($compStart));
                $vs = 'έναντι ' . self::WEEKDAYS_PREVIOUS[self::weekdayIndex($start)];
                break;

            case 'yesterday':
                $start = $today->modify('-1 day');
                $end = self::dayEnd($start);
                $label = self::weekdayName($start) . ' ' . self::dayMonthYear($start);
                $compStart = $start->modify('-7 days');
                $compEnd = self::dayEnd($compStart);
                $vs = 'έναντι ' . self::WEEKDAYS_GENITIVE[self::weekdayIndex($start)] . ' της προηγούμενης εβδομάδας';
                break;

            case 'week':
                $start = $today->modify('-' . self::weekdayIndex($today) . ' days');
                $end = $now;
                $label = self::dayRange($start, self::lastTradingDay($end), true);
                $compStart = $start->modify('-7 days');
                $compEnd = $end->modify('-7 days');
                $vs = 'έναντι της προηγούμενης εβδομάδας';
                break;

            case 'month':
                $start = $today->modify('first day of this month');
                $end = $now;
                $label = self::dayRange($start, self::lastTradingDay($end), false);
                $compStart = $start->modify('first day of previous month');
                // The same number of days, however long the previous month was: never past this month's
                // own start, so 31 March is compared with all of February and not with 3 March.
                $compEnd = min(self::wallAdd($compStart, self::wallSeconds($start, $end)), $start);
                $vs = 'έναντι των ίδιων ημερών του ' . self::monthGenitiveName($compStart);
                break;

            default: // custom
                [$firstDay, $lastDay] = self::customDays($from, $to, $now->getTimezone());
                $start = $firstDay->setTime(self::DAY_OPENS_AT_HOUR, 0);
                $end = self::dayEnd($lastDay->setTime(self::DAY_OPENS_AT_HOUR, 0));
                $label = self::dayRange($start, $lastDay, false);
                $compStart = $compEnd = null;
                $vs = '';
        }

        // A comparison that reaches before the format change cannot be trusted either, and a half-covered
        // one would compare unlike lengths: it is dropped whole.
        $cutoff = new DateTimeImmutable(self::FORMAT_CHANGED_AT, $now->getTimezone());
        if ($compStart !== null && $compStart < $cutoff) {
            $compStart = $compEnd = null;
            $vs = '';
        }

        $truncatedAt = null;
        $reportable = $end > $cutoff;
        if ($reportable && $start < $cutoff) {
            $start = $cutoff;
            $truncatedAt = $cutoff;
        }

        return new self($period, $start, $end, $compStart, $compEnd, $label, $vs, $truncatedAt, $reportable);
    }

    /** 05:00 of the trading day `$now` falls in. Decided on the wall-clock hour, exactly as Report does. */
    private static function tradingDayStart(DateTimeImmutable $now): DateTimeImmutable
    {
        $day = (int) $now->format('G') < self::DAY_OPENS_AT_HOUR ? $now->modify('-1 day') : $now;

        return $day->setTime(self::DAY_OPENS_AT_HOUR, 0);
    }

    private static function dayEnd(DateTimeImmutable $start): DateTimeImmutable
    {
        // Elapsed time, as Report's `add(new DateInterval('PT21H'))` is.
        return $start->add(new \DateInterval('PT' . self::DAY_LENGTH_HOURS . 'H'));
    }

    /**
     * The trading day (05:00) an instant that closes a range belongs to. The label and the export's filename both
     * name a range's last day with this, so they cannot disagree about it.
     */
    public static function lastTradingDay(DateTimeImmutable $end): DateTimeImmutable
    {
        return self::tradingDayStart($end);
    }

    /**
     * The trading day (05:00) an instant falls in. The export's filename names a range's first day with this, from
     * the **clipped** start: a range clipped to the format change starts at 00:00 on 2024-01-01, which is the tail
     * of 2023-12-31's trading day, and a name that said "2024-01-01" would read backwards against a label whose
     * last day is the 31st. A start is never after its end, so the day of one is never after the day of the other.
     */
    public static function tradingDayOf(DateTimeImmutable $instant): DateTimeImmutable
    {
        return self::tradingDayStart($instant);
    }

    /** 0 = Monday ... 6 = Sunday. */
    private static function weekdayIndex(DateTimeImmutable $d): int
    {
        return (int) $d->format('N') - 1;
    }

    private static function weekdayName(DateTimeImmutable $d): string
    {
        return self::WEEKDAYS[self::weekdayIndex($d)];
    }

    private static function monthGenitiveName(DateTimeImmutable $d): string
    {
        return self::MONTHS_GENITIVE[(int) $d->format('n') - 1];
    }

    private static function dayMonthYear(DateTimeImmutable $d): string
    {
        return $d->format('j') . ' ' . self::MONTHS_SHORT[(int) $d->format('n') - 1] . ' ' . $d->format('Y');
    }

    /**
     * "Δευ 14 – Τρί 20 Οκτ 2026" (with weekdays) or "1 – 20 Οκτ 2026" (without). The month appears on the
     * first day only when the two differ, the year likewise; one day collapses to a single date.
     */
    private static function dayRange(DateTimeImmutable $first, DateTimeImmutable $last, bool $weekdays): string
    {
        $part = function (DateTimeImmutable $d, bool $withMonth, bool $withYear) use ($weekdays): string {
            $s = ($weekdays ? self::WEEKDAYS_SHORT[self::weekdayIndex($d)] . ' ' : '') . $d->format('j');
            if ($withMonth) {
                $s .= ' ' . self::MONTHS_SHORT[(int) $d->format('n') - 1];
            }
            if ($withYear) {
                $s .= ' ' . $d->format('Y');
            }

            return $s;
        };

        if ($first->format('Y-m-d') === $last->format('Y-m-d')) {
            return $part($first, true, true);
        }
        $sameYear = $first->format('Y') === $last->format('Y');
        $sameMonth = $sameYear && $first->format('n') === $last->format('n');

        return $part($first, !$sameMonth, !$sameYear) . ' – ' . $part($last, true, true);
    }

    /** @return array{DateTimeImmutable, DateTimeImmutable} midnight of the first and the last day */
    private static function customDays(?string $from, ?string $to, DateTimeZone $tz): array
    {
        $parse = static function (?string $value, string $name) use ($tz): DateTimeImmutable {
            if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1
                || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new InvalidArgumentException("A custom period needs '{$name}' as a Y-m-d date.");
            }

            return new DateTimeImmutable($value . ' 00:00:00', $tz);
        };

        $first = $parse($from, 'from');
        $last = $parse($to, 'to');
        if ($first > $last) {
            throw new InvalidArgumentException("A custom period cannot end ('to') before it starts ('from').");
        }

        return [$first, $last];
    }

    /** Wall-clock seconds from $a to $b, as a clock on the wall would count them (DST ignored). */
    private static function wallSeconds(DateTimeImmutable $a, DateTimeImmutable $b): int
    {
        return self::asUtc($b)->getTimestamp() - self::asUtc($a)->getTimestamp();
    }

    private static function wallAdd(DateTimeImmutable $d, int $seconds): DateTimeImmutable
    {
        $naive = self::asUtc($d)->modify("+{$seconds} seconds");

        // Whole seconds only: `$d` is always a 05:00:00 trading-day start, and wallSeconds() is whole seconds.
        return new DateTimeImmutable($naive->format('Y-m-d H:i:s'), $d->getTimezone());
    }

    private static function asUtc(DateTimeImmutable $d): DateTimeImmutable
    {
        return new DateTimeImmutable($d->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
    }
}
