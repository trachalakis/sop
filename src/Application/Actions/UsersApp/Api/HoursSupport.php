<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp\Api;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Domain\Entities\Scan;
use Throwable;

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

    /**
     * Ending a shift LESS than this many seconds after it started is a double-tap, not work: the row is deleted
     * (spec 2026-11-03 §1.2). Exactly this many seconds and older is a shift.
     */
    public const DOUBLE_TAP_SECONDS = 60;

    /** First key of the two-int advisory lock the toggle takes; the second key is the user id. Nothing else locks on it. */
    public const LOCK_NAMESPACE = 20261103;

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

    /**
     * Younger than {@see self::DOUBLE_TAP_SECONDS} and not from the future: a check-in AFTER "now" is a typo
     * somebody keyed, not a double-tap, and the one DELETE this app performs must never reach it.
     */
    public static function isDoubleTap(Scan $open, DateTimeInterface $now): bool
    {
        $age = $now->getTimestamp() - $open->getCheckIn()->getTimestamp();

        return $age >= 0 && $age < self::DOUBLE_TAP_SECONDS;
    }

    /**
     * The one door for the Hours app's writes: a transaction that first takes `pg_advisory_xact_lock` on the user,
     * so two toggles of the same user serialise and the second reads what the first committed (the table has no
     * unique index that could do it, and no migration is allowed to add one). The lock is per USER, so nobody
     * else waits. `$work` receives the request's ONE `$now`, built AFTER the lock is held: a toggle that waited
     * for the first one must not stamp a check-out earlier than the check-in it is closing.
     *
     * It relies on READ COMMITTED (the default, and DDEV's): each statement after the lock sees what the toggle that
     * held it committed. REPEATABLE READ would take its snapshot at the lock statement, before the wait, and quietly
     * undo the serialisation.
     *
     * A {@see HoursRefusal} thrown by `$work` rolls back whatever it wrote and propagates for the action to answer;
     * so does any other throwable. `$work` flushes nothing itself - this does, before the commit.
     *
     * @template T
     * @param Closure(DateTimeImmutable): T $work
     * @param Closure(): DateTimeImmutable|null $clock replaces the wall clock (tests); the result is re-expressed in Athens
     * @return T
     */
    public static function write(EntityManagerInterface $em, int $userId, Closure $work, ?Closure $clock = null): mixed
    {
        $connection = $em->getConnection();
        $connection->beginTransaction();
        try {
            self::lock($connection, $userId);
            $now = self::athens($clock === null ? self::now() : $clock());
            $result = $work($now);
            $em->flush();
            $connection->commit();

            return $result;
        } catch (Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    private static function lock(Connection $connection, int $userId): void
    {
        $connection->executeQuery(
            'SELECT pg_advisory_xact_lock(?, ?)',
            [self::LOCK_NAMESPACE, $userId],
            [ParameterType::INTEGER, ParameterType::INTEGER]
        )->free();
    }
}
