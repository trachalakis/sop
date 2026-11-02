<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp\Api;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Domain\Entities\Scan;

/**
 * What the Hours app's actions share. The staleness rule lives here and nowhere else: the payload's
 * `openShift.stale` (ListHours) and the toggle's refusal to act on a stale shift both call {@see self::isStale()},
 * so the two cannot disagree at the boundary (spec 2026-11-03 §1.2: "past 24 h the button gates").
 */
final class HoursSupport
{
    /** The zone every instant of the Hours app is built and spelled in; nothing sets PHP's default (CLAUDE.md). */
    public const TIMEZONE = 'Europe/Athens';

    /** An open shift older than this is a forgotten one: no money is shown for it and the toggle refuses. */
    public const STALE_AFTER_SECONDS = 86400;

    public static function zone(): DateTimeZone
    {
        return new DateTimeZone(self::TIMEZONE);
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', self::zone());
    }

    /** Any instant, re-expressed in Athens (hydrated rows carry whatever offset the driver returned). */
    public static function athens(DateTimeInterface $at): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(self::zone());
    }

    /** ISO 8601 with the offset, e.g. 2026-11-03T08:30:00+02:00. */
    public static function iso(DateTimeInterface $at): string
    {
        return self::athens($at)->format('c');
    }

    /** Whole seconds an open shift has been running as of $now; never negative (a check-in "in the future" is 0). */
    public static function elapsedSeconds(Scan $open, DateTimeInterface $now): int
    {
        return max(0, $now->getTimestamp() - $open->getCheckIn()->getTimestamp());
    }

    /** Strictly past 24 h: at exactly 86 400 s the shift is still live, one second later it is stale. */
    public static function isStale(Scan $open, DateTimeInterface $now): bool
    {
        return self::elapsedSeconds($open, $now) > self::STALE_AFTER_SECONDS;
    }
}
