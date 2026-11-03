<?php

declare(strict_types=1);

namespace Application\Serializers;

use Application\Actions\UsersApp\Api\HoursSupport;
use DateTimeInterface;
use Domain\Entities\Role;
use Domain\Entities\Scan;
use Domain\Entities\User;

/**
 * The Timesheets payload's shapes (spec 2026-11-03-timesheets-page §1.2/§1.3). Every figure is one `Scan` method
 * called with the request's single `$now` - minutes from `getMinutes()`, money from `getSalary()` at the rate
 * snapshotted on the row - and nothing is re-derived from hours and a current rate. This class is also the ONE
 * place that says what a flag is, so the day table, the issues list, the KPI and the roster's count cannot differ.
 */
final class TimesheetSerializer
{
    public const FLAG_NO_CHECKOUT = 'no_checkout';
    public const FLAG_OVER_12H = 'over12';
    public const FLAG_UNDER_1H = 'under1';
    public const FLAG_WRONG = 'wrong';
    public const FLAG_NO_RATE = 'no_rate';

    /** A shift longer than this many minutes (strictly) is flagged `over12`. */
    public const OVER_MINUTES = 720;

    /** A shift shorter than this many minutes (strictly) is flagged `under1`. */
    public const UNDER_MINUTES = 60;

    /**
     * An open shift whose check-in is on today's Athens date: still running, so its hours tick and it is not a
     * problem. Any other open shift was forgotten.
     */
    public static function isOnShift(Scan $scan, DateTimeInterface $now): bool
    {
        return $scan->getCheckOut() === null
            && HoursSupport::athens($scan->getCheckIn())->format('Y-m-d') === HoursSupport::athens($now)->format('Y-m-d');
    }

    /**
     * Null for a clean row and for a shift that is on now. The order is the rule: `wrong` (inverted or ending in the
     * future, so it counts zero) first - its minutes are 0, which would otherwise read as "under an hour" - then
     * `no_rate` (a real span, minutes > 0, whose snapshotted rate is NULL or 0, so its money is not knowable from the
     * row; a no-rate row is not also "under1"/"over12"), then the time thresholds. Consistent with the Hours app's
     * `no_rate` reason.
     */
    public static function flagOf(Scan $scan, DateTimeInterface $now): ?string
    {
        if ($scan->getCheckOut() === null) {
            return self::isOnShift($scan, $now) ? null : self::FLAG_NO_CHECKOUT;
        }
        if ($scan->isUnaccountable($now)) {
            return self::FLAG_WRONG;
        }

        $minutes = $scan->getMinutes($now) ?? 0;
        if ($minutes > 0 && HoursSerializer::hasNoRate($scan)) {
            return self::FLAG_NO_RATE;
        }
        if ($minutes > self::OVER_MINUTES) {
            return self::FLAG_OVER_12H;
        }

        return $minutes < self::UNDER_MINUTES ? self::FLAG_UNDER_1H : null;
    }

    /**
     * Whether an entry is something a manager should fix: every flag there is. A clean row and a shift that is on
     * now carry no flag. This one predicate is the KPI, the roster badge AND the issues list, so the three cannot
     * differ: `kpis.needsLook === count(issues)`.
     */
    public static function needsLook(?string $flag): bool
    {
        return $flag !== null;
    }

    /** Whole-minute worked time of a closed row, 0 for an open one: what a total adds. */
    public static function countedMinutes(Scan $scan, DateTimeInterface $now): int
    {
        return $scan->getMinutes($now) ?? 0;
    }

    /**
     * Money a total adds, unrounded. An open row is worth 0 (getSalary says so), and a row whose rate column is
     * NULL (458 rows from 2021) is worth 0 instead of throwing.
     */
    public static function countedPay(Scan $scan, DateTimeInterface $now): float
    {
        return HoursSerializer::salaryOf($scan, $now);
    }

    /**
     * One shift of a day. `minutes`/`pay` are null while the shift is open (nothing is known of its span, and a
     * running shift's hours tick on the client from `in` and `serverNow`); an unaccountable row is 0 and 0.
     *
     * @return array{id: int, in: string, out: ?string, minutes: ?int, pay: ?float, open: bool, onShift: bool, flag: ?string}
     */
    public static function shift(Scan $scan, DateTimeInterface $now): array
    {
        $open = $scan->getCheckOut() === null;

        return [
            'id' => $scan->getId(),
            'in' => HoursSupport::iso($scan->getCheckIn()),
            'out' => $open ? null : HoursSupport::iso($scan->getCheckOut()),
            'minutes' => $open ? null : $scan->getMinutes($now),
            'pay' => $open ? null : HoursSerializer::money(self::countedPay($scan, $now)),
            'open' => $open,
            'onShift' => self::isOnShift($scan, $now),
            'flag' => self::flagOf($scan, $now),
        ];
    }

    /** @return array{scanId: int, date: string, in: string, out: ?string, flag: string, why: string} */
    public static function issue(Scan $scan, string $flag): array
    {
        return [
            'scanId' => $scan->getId(),
            'date' => HoursSupport::athens($scan->getCheckIn())->format('Y-m-d'),
            'in' => HoursSupport::iso($scan->getCheckIn()),
            'out' => $scan->getCheckOut() === null ? null : HoursSupport::iso($scan->getCheckOut()),
            'flag' => $flag,
            'why' => self::why($flag),
        ];
    }

    public static function why(string $flag): string
    {
        return match ($flag) {
            self::FLAG_NO_CHECKOUT => 'Δεν καταγράφηκε αποχώρηση',
            self::FLAG_OVER_12H => 'Βάρδια πάνω από 12 ώρες',
            self::FLAG_UNDER_1H => 'Βάρδια κάτω από 1 ώρα',
            self::FLAG_WRONG => 'Λάθος καταγραφή: η αποχώρηση είναι πριν την προσέλευση ή στο μέλλον',
            self::FLAG_NO_RATE => 'Χωρίς ωρομίσθιο — ορίστε το στο προσωπικό',
            default => '',
        };
    }

    /**
     * The person's roles as the people who run the place name them: the `employee` role is the base every
     * employee has, so it is shown only for someone who has nothing else.
     */
    public static function roleOf(User $user): string
    {
        $labels = [];
        $base = null;
        foreach ($user->getRoles() as $role) {
            /** @var Role $role */
            if ($role->getName() === 'employee') {
                $base = $role->getLabel();
                continue;
            }
            $labels[] = $role->getLabel();
        }

        return $labels === [] ? (string) $base : implode(', ', $labels);
    }

    /** @return array{key: string, label: string, current: bool, range: array{0: string, 1: string}} */
    public static function month(int $year, int $month, bool $current, string $earliest, string $latest): array
    {
        return [
            'key' => sprintf('%04d-%02d', $year, $month),
            'label' => self::MONTH_NAMES[$month] . ' ' . $year,
            'current' => $current,
            'range' => [$earliest, $latest],
        ];
    }

    private const MONTH_NAMES = [
        1 => 'Ιανουάριος', 2 => 'Φεβρουάριος', 3 => 'Μάρτιος', 4 => 'Απρίλιος', 5 => 'Μάιος', 6 => 'Ιούνιος',
        7 => 'Ιούλιος', 8 => 'Αύγουστος', 9 => 'Σεπτέμβριος', 10 => 'Οκτώβριος', 11 => 'Νοέμβριος', 12 => 'Δεκέμβριος',
    ];
}
