<?php

declare(strict_types=1);

namespace Application\Serializers;

use Application\Actions\UsersApp\Api\HoursSupport;
use DateTimeInterface;
use Domain\Entities\Scan;

/**
 * The Attendance ("Who's working") payload's shapes (spec 2026-11-03-whos-working-attendance, data rules). One day,
 * everyone, read-only. A finished row's figures are the `Scan` methods called with the request's one `$now`
 * (`getMinutes()`, `getSalary()` at the rate snapshotted on the row), so a shift is priced exactly as the Timesheets
 * page prices it. The one thing `Scan` cannot answer is a RUNNING shift (open, checked in today): `getMinutes()` is
 * null while open, so its span is computed here from `$now` with the same floor (whole minutes from timestamps).
 *
 * Three statuses, decided by whether the shift is open and, if so, whether its check-in is today in Athens (the
 * Timesheets predicate, {@see TimesheetSerializer::isOnShift()}, so the two screens cannot disagree):
 *  - `finished`    closed. Its true figures, including a doubtful row's 0 (inverted / ends in the future / no rate).
 *  - `on_shift`    open and today. Minutes run to `$now`, pay accrues, and it counts in every total.
 *  - `no_checkout` open and a past day: forgotten. No minutes, no pay (null), and it counts for NOTHING in a total.
 */
final class AttendanceSerializer
{
    public const STATUS_ON_SHIFT = 'on_shift';
    public const STATUS_NO_CHECKOUT = 'no_checkout';
    public const STATUS_FINISHED = 'finished';

    /** Attendance's own flag, orthogonal to the shift's own one: the person worked more than one shift that day. */
    public const FLAG_MULTIPLE = 'multiple';

    /**
     * The shift's own flags, the Timesheets rule unchanged ({@see TimesheetSerializer::flagOf()}) but only the ones
     * Attendance surfaces as a row chip: `no_checkout` is dropped (it is already the row's STATUS and the banner) and
     * null (a clean row, or one on shift now) carries nothing.
     */
    private const SHIFT_FLAGS = [
        TimesheetSerializer::FLAG_OVER_12H,
        TimesheetSerializer::FLAG_UNDER_1H,
        TimesheetSerializer::FLAG_WRONG,
        TimesheetSerializer::FLAG_NO_RATE,
    ];

    /**
     * A shift's flags, in display order: its own Timesheets flag first (when it is one Attendance shows), then
     * `multiple` for every shift of a person who worked two or more that day. Either can be absent; both can be present.
     *
     * @return list<string>
     */
    public static function flagsOf(Scan $scan, DateTimeInterface $now, int $shiftsForPerson): array
    {
        $flags = [];
        $own = TimesheetSerializer::flagOf($scan, $now);
        if (in_array($own, self::SHIFT_FLAGS, true)) {
            $flags[] = $own;
        }
        if ($shiftsForPerson >= 2) {
            $flags[] = self::FLAG_MULTIPLE;
        }

        return $flags;
    }

    public static function statusOf(Scan $scan, DateTimeInterface $now): string
    {
        if ($scan->getCheckOut() !== null) {
            return self::STATUS_FINISHED;
        }

        return TimesheetSerializer::isOnShift($scan, $now) ? self::STATUS_ON_SHIFT : self::STATUS_NO_CHECKOUT;
    }

    /** Whole minutes an open shift has run as of `$now`, floored like `Scan::getMinutes()`; never negative. */
    public static function runningMinutes(Scan $scan, DateTimeInterface $now): int
    {
        return intdiv(HoursSupport::elapsedSeconds($scan, $now), 60);
    }

    /**
     * What a shift adds to a total: its minutes, or null when it adds nothing (a forgotten shift).
     * Finished -> `getMinutes()`; running -> {@see self::runningMinutes()}.
     */
    public static function minutesOf(Scan $scan, DateTimeInterface $now): ?int
    {
        return match (self::statusOf($scan, $now)) {
            self::STATUS_FINISHED => $scan->getMinutes($now) ?? 0,
            self::STATUS_ON_SHIFT => self::runningMinutes($scan, $now),
            default => null,
        };
    }

    /**
     * What a shift adds to a total, unrounded: null for a forgotten shift. A finished row is `getSalary()` (a NULL
     * rate column is worth 0 instead of throwing); a running one is minutes/60 x the SNAPSHOTTED rate - never the
     * person's current rate - and a 0/NULL rate is simply 0.
     */
    public static function payOf(Scan $scan, DateTimeInterface $now): ?float
    {
        return match (self::statusOf($scan, $now)) {
            self::STATUS_FINISHED => HoursSerializer::salaryOf($scan, $now),
            self::STATUS_ON_SHIFT => (self::runningMinutes($scan, $now) / 60) * (HoursSerializer::rateOf($scan) ?? 0.0),
            default => null,
        };
    }

    /** Up to two initials, from the first two words of the name (the design's rule). */
    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = '';
        foreach (array_slice($words, 0, 2) as $word) {
            $letters .= mb_substr($word, 0, 1);
        }

        return $letters === '' ? '?' : mb_strtoupper($letters);
    }

    /** `HH:MM` on the Athens clock. */
    public static function clock(DateTimeInterface $at): string
    {
        return HoursSupport::athens($at)->format('H:i');
    }

    /**
     * The raw instant as Athens WALL time `YYYY-MM-DDTHH:MM:SS` with NO offset - what the edit dialog prefills from
     * and posts back verbatim (the Timesheets edit dialog's rule: the manager's own browser zone must never move a
     * payroll timestamp). It is the editable value behind the display-only `inAt`/`outAt` clocks.
     */
    public static function wall(DateTimeInterface $at): string
    {
        return HoursSupport::athens($at)->format('Y-m-d\TH:i:s');
    }

    /** Checked out on a later Athens calendar day than the check-in (the client appends "+1"). */
    public static function pastMidnight(Scan $scan): bool
    {
        $out = $scan->getCheckOut();

        return $out !== null
            && HoursSupport::athens($out)->format('Y-m-d') > HoursSupport::athens($scan->getCheckIn())->format('Y-m-d');
    }

    /**
     * Everything the page shows below the day bar, from the day's scans (oldest check-in first, as the repository
     * returns them). Pay is summed unrounded and rounded once at the edge, as Timesheets does, so a total is the
     * rounded SUM and can differ by a cent from the sum of rounded rows.
     *
     * @param Scan[] $scans
     * @return array{
     *     rows: list<array>, onShiftNow: list<array>, totals: array, summary: array, banner: ?array, flaggedCount: int
     * }
     */
    public static function build(array $scans, DateTimeInterface $now): array
    {
        // Per person: shifts in check-in order (their 1-based position) and the day's unrounded pay.
        $nth = [];
        $perPerson = [];
        $perPersonPay = [];
        foreach ($scans as $scan) {
            $id = $scan->getUser()->getId();
            $perPerson[$id] = ($perPerson[$id] ?? 0) + 1;
            $nth[spl_object_id($scan)] = $perPerson[$id];
            $perPersonPay[$id] = ($perPersonPay[$id] ?? 0.0) + (self::payOf($scan, $now) ?? 0.0);
        }

        $items = [];
        $minutes = 0;
        $pay = 0.0;
        $open = 0;
        $missing = [];
        foreach ($scans as $scan) {
            $id = $scan->getUser()->getId();
            $status = self::statusOf($scan, $now);
            $rowMinutes = self::minutesOf($scan, $now);
            $rowPay = self::payOf($scan, $now);
            $minutes += $rowMinutes ?? 0;
            $pay += $rowPay ?? 0.0;
            $role = TimesheetSerializer::roleOf($scan->getUser());
            $name = $scan->getUser()->getFullName();
            $out = $scan->getCheckOut();
            $flags = self::flagsOf($scan, $now, $perPerson[$id]);

            if ($status === self::STATUS_ON_SHIFT) {
                $open++;
            }
            if ($status === self::STATUS_NO_CHECKOUT) {
                $missing[] = ['scanId' => $scan->getId(), 'name' => $name, 'inAt' => self::clock($scan->getCheckIn())];
            }

            $items[] = [
                'rank' => ['on_shift' => 0, 'no_checkout' => 1, 'finished' => 2][$status],
                'row' => [
                    'scanId' => $scan->getId(),
                    'name' => $name,
                    'initials' => self::initials($name),
                    'role' => $role,
                    'sub' => self::sub($role, $nth[spl_object_id($scan)], $perPerson[$id]),
                    'inAt' => self::clock($scan->getCheckIn()),
                    'outAt' => $out === null ? null : self::clock($out),
                    'checkInAt' => self::wall($scan->getCheckIn()),
                    'checkOutAt' => $out === null ? null : self::wall($out),
                    'pastMidnight' => self::pastMidnight($scan),
                    'minutes' => $rowMinutes,
                    'pay' => $rowPay === null ? null : HoursSerializer::money($rowPay),
                    'rate' => HoursSerializer::rateOf($scan) ?? 0.0,
                    'dayPay' => $perPerson[$id] > 1 ? HoursSerializer::money($perPersonPay[$id]) : null,
                    'status' => $status,
                    'shiftIndex' => $nth[spl_object_id($scan)],
                    'shiftsForPerson' => $perPerson[$id],
                    'flags' => $flags,
                ],
                'in' => $scan->getCheckIn()->getTimestamp(),
                'id' => $scan->getId(),
            ];
        }

        usort($items, static fn(array $a, array $b): int => [$a['rank'], $a['in'], $a['id']] <=> [$b['rank'], $b['in'], $b['id']]);
        $rows = array_column($items, 'row');

        $onShiftNow = [];
        foreach ($rows as $row) {
            if ($row['status'] === self::STATUS_ON_SHIFT) {
                $onShiftNow[] = [
                    'scanId' => $row['scanId'],
                    'name' => $row['name'],
                    'initials' => $row['initials'],
                    'role' => $row['role'],
                    'inAt' => $row['inAt'],
                    'minutes' => $row['minutes'],
                ];
            }
        }

        $people = count($perPerson);
        $money = HoursSerializer::money($pay);
        $flaggedCount = 0;
        foreach ($rows as $row) {
            if ($row['flags'] !== []) {
                $flaggedCount++;
            }
        }

        return [
            'rows' => $rows,
            'onShiftNow' => $onShiftNow,
            'totals' => [
                'people' => $people,
                'shifts' => count($rows),
                'minutes' => $minutes,
                'pay' => $money,
                'openCount' => $open,
                'missingCount' => count($missing),
            ],
            'summary' => ['people' => $people, 'shifts' => count($rows), 'minutes' => $minutes, 'pay' => $money],
            'banner' => $missing === [] ? null : ['missing' => $missing],
            'flaggedCount' => $flaggedCount,
        ];
    }

    /**
     * The row's sub-line: the person's role (nothing for one with none), then, for a split shift, which one it is.
     * Greek, since it is a label the client prints as is.
     */
    private static function sub(string $role, int $nth, int $of): string
    {
        $parts = [];
        if ($role !== '') {
            $parts[] = $role;
        }
        if ($of > 1) {
            $parts[] = match ($nth) {
                1 => 'πρώτη βάρδια',
                2 => 'δεύτερη βάρδια',
                default => $nth . 'η βάρδια',
            };
        }

        return implode(' · ', $parts);
    }
}
