<?php

declare(strict_types=1);

namespace Application\Serializers;

use Application\Actions\UsersApp\Api\HoursSupport;
use DateTimeInterface;
use Domain\Entities\Scan;
use Domain\Entities\User;

/**
 * The Hours payload's shapes (spec 2026-11-03 §1.2). Every figure here is one `Scan` method called with the
 * request's single `$now`; nothing is re-derived from hours and a rate.
 */
final class HoursSerializer
{
    /** Why a closed span shows zero (or no) money. `inverted` and `future` come from Scan::isUnaccountable(). */
    public const REASON_INVERTED = 'inverted';
    public const REASON_FUTURE = 'future';
    public const REASON_NO_RATE = 'no_rate';

    /**
     * The rate this row was snapshotted at. Null when the column is NULL: Doctrine then leaves the non-nullable
     * `float $hourlyRate` uninitialised and reading it throws (458 rows from 2021 are like that).
     */
    public static function rateOf(Scan $scan): ?float
    {
        try {
            return $scan->getHourlyRate();
        } catch (\Error) {
            return null;
        }
    }

    /** Scan::getSalary(), except that a row with no readable rate is worth 0 instead of throwing. */
    public static function salaryOf(Scan $scan, DateTimeInterface $now): float
    {
        return self::rateOf($scan) === null ? 0.0 : $scan->getSalary($now);
    }

    /** A rate that is NULL or 0 recorded no pay: the shift is real, its money is not knowable from the row. */
    public static function hasNoRate(Scan $scan): bool
    {
        $rate = self::rateOf($scan);

        return $rate === null || $rate <= 0.0;
    }

    public static function money(float $amount): float
    {
        return round($amount, 2);
    }

    /** @return array{name: string, rateNow: ?float, hasRate: bool} */
    public static function me(User $user): array
    {
        $rate = $user->getHourlyRate();

        return [
            'name' => $user->getFullName(),
            'rateNow' => $rate,
            'hasRate' => $rate !== null && $rate > 0.0,
        ];
    }

    /**
     * The running shift. Past the stale line `earnedSoFar` is ABSENT (not zero): the card must not show money
     * for a shift somebody forgot. `rate` is the rate this scan was snapshotted at (0 when none), published so the
     * card's ticking money grows at the shift's OWN rate and not at a slope read back off the cent-rounded
     * `earnedSoFar`, nor at the user's current rate, which may have changed since the shift began.
     */
    public static function openShift(Scan $open, DateTimeInterface $now): array
    {
        $stale = HoursSupport::isStale($open, $now);
        $minutes = intdiv(HoursSupport::elapsedSeconds($open, $now), 60);
        $rate = self::rateOf($open) ?? 0.0;

        $shift = [
            'checkInAt' => HoursSupport::iso($open->getCheckIn()),
            'elapsedMinutes' => $minutes,
            'stale' => $stale,
            'rate' => $rate,
        ];
        if (!$stale) {
            $shift['earnedSoFar'] = self::money(($minutes / 60) * $rate);
        }

        return $shift;
    }

    /** One span of a day: closed, open, or closed-but-unbelievable (then `reason` says which). */
    public static function span(Scan $scan, DateTimeInterface $now): array
    {
        if ($scan->getCheckOut() === null) {
            return [
                'in' => HoursSupport::iso($scan->getCheckIn()),
                'out' => null,
                'minutes' => null,
                'money' => null,
                'open' => true,
            ];
        }

        $minutes = $scan->getMinutes($now);
        $span = [
            'in' => HoursSupport::iso($scan->getCheckIn()),
            'out' => HoursSupport::iso($scan->getCheckOut()),
            'minutes' => $minutes,
            'money' => self::money(self::salaryOf($scan, $now)),
            'open' => false,
        ];

        $reason = self::reasonOf($scan, $now);
        if ($reason !== null) {
            $span['reason'] = $reason;
        }

        return $span;
    }

    /** Null for an open span, a believable span, and a zero-length row; otherwise inverted | future | no_rate. */
    public static function reasonOf(Scan $scan, DateTimeInterface $now): ?string
    {
        if ($scan->getCheckOut() === null) {
            return null;
        }
        if ($scan->isInverted()) {
            return self::REASON_INVERTED;
        }
        if ($scan->endsInFuture($now)) {
            return self::REASON_FUTURE;
        }
        if (self::hasNoRate($scan) && ($scan->getMinutes($now) ?? 0) > 0) {
            return self::REASON_NO_RATE;
        }

        return null;
    }
}
