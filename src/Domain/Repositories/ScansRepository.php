<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DatePeriod;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;

class ScansRepository extends EntityRepository
{
	public function add(Scan $scan)
	{
        $this->getEntityManager()->persist($scan);
        $this->getEntityManager()->flush();
	}

	public function persist(Scan $scan)
	{
        $this->getEntityManager()->persist($scan);
        $this->getEntityManager()->flush();
	}

    public function delete(Scan $scan)
    {
        $this->getEntityManager()->remove($scan);
        $this->getEntityManager()->flush();
    }

    public function findCheckInsByDate(\Datetime $datetime)
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('s')
            ->from(Scan::class, 's')
            ->andWhere(
                $qb->expr()->eq('DATE(s.checkIn)', ':checkIn')
            )
            ->setParameter(':checkIn', $datetime->format('Y-m-d'))
            ->orderBy('s.checkIn', 'asc');

        return $qb->getQuery()->getResult();
    }

    public function findUserScans(User $user, DatePeriod $datePeriod)
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('s')
            ->from(Scan::class, 's')
            ->andWhere(
                $qb->expr()->andX(
                    $qb->expr()->eq('s.user', ':user'),
                    $qb->expr()->gte('s.checkIn', ':startDate'),
                    $qb->expr()->lt('s.checkIn', ':endDate')
                )
            )
            ->setParameter(':user', $user)
            // datetimetz, not the type a DateTime infers (datetime, wall digits): the window must be the instants it names
            ->setParameter(':startDate', \DateTime::createFromInterface($datePeriod->getStartDate()), Types::DATETIMETZ_MUTABLE)
            ->setParameter(':endDate', \DateTime::createFromInterface($datePeriod->getEndDate()), Types::DATETIMETZ_MUTABLE)
            ->orderBy('s.checkIn', 'asc');

        return $qb->getQuery()->getResult();
    }

    /**
     * The user's scans with no check-out, newest check-in first. Normally zero or one; two is a corrupt
     * state (a repair is the back office's job), and a read endpoint must still be able to describe it.
     *
     * @return Scan[]
     */
    public function findOpenScans(User $user): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('s')
            ->from(Scan::class, 's')
            ->andWhere('s.user = :user')
            ->andWhere('s.checkIn IS NOT NULL')
            ->andWhere('s.checkOut IS NULL')
            ->setParameter('user', $user)
            ->orderBy('s.checkIn', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Deletes ONE scan - the only DELETE the employee app performs - and says how many rows went (0 or 1).
     *
     * It removes a double-tap (spec 2026-11-03 §1.2) and nothing else, so the statement itself carries every limit
     * instead of trusting the caller: this id, the SESSION user's (`$sessionUserId`, who the request is made by; the
     * scan's own user is true of every hydrated row and would limit nothing), still OPEN, and checked in strictly
     * less than $seconds before $now but not after it. A caller that mixed up a row, a user or a clock deletes nothing.
     * The instants go out as offset-carrying timestamps, so the session zone cannot move the window. The stored
     * check-in is floored to the second before it is compared, because PHP's verdict (HoursSupport::isDoubleTap())
     * works in whole seconds: a check-in with a fraction (a raw-SQL writer, the legacy clock) must not be a
     * double-tap to PHP and survive the DELETE.
     */
    public function deleteOpenScanYoungerThan(Scan $scan, int $sessionUserId, DateTimeInterface $now, int $seconds): int
    {
        $upper = DateTimeImmutable::createFromInterface($now)->setTimestamp($now->getTimestamp());
        $lower = $upper->setTimestamp($upper->getTimestamp() - $seconds);

        $deleted = (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM scans
             WHERE id = :id
               AND user_id = :user
               AND check_out IS NULL
               AND date_trunc(\'second\', check_in) > CAST(:lower AS timestamptz)
               AND date_trunc(\'second\', check_in) <= CAST(:upper AS timestamptz)',
            [
                'id' => $scan->getId(),
                'user' => $sessionUserId,
                'lower' => $lower->format('c'),
                'upper' => $upper->format('c'),
            ]
        );
        if ($deleted > 0) {
            $this->getEntityManager()->detach($scan);
        }

        return $deleted;
    }

    /**
     * Each user's most recent scan: when it started and whether it is still open (no check-out).
     * One query for everyone; users with no scan are absent. Ties on check_in go to the higher id.
     *
     * @return array<int, array{at: DateTimeImmutable, onShift: bool}> keyed by user id
     */
    public function activityByUser(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT ON (user_id) user_id, check_in, check_out IS NULL AS on_shift
             FROM scans
             WHERE check_in IS NOT NULL
             ORDER BY user_id, check_in DESC, id DESC'
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['user_id']] = [
                'at' => new DateTimeImmutable($row['check_in']),
                'onShift' => (bool) $row['on_shift'],
            ];
        }
        return $out;
    }

    /**
     * The scans whose check-in falls in the given calendar month IN ATHENS, oldest first: a shift belongs to its
     * check-in day, so a check-out after midnight (or after month end) does not move it. The bounds are Athens
     * midnights built here and bound as offset-carrying instants, the way findUserScans() does, so the session
     * zone cannot move the window.
     *
     * @return Scan[]
     */
    public function scansForUserInMonth(User $user, int $year, int $month): array
    {
        [$start, $end] = self::monthBounds($year, $month);

        return $this->getEntityManager()->createQueryBuilder()
            ->select('s')
            ->from(Scan::class, 's')
            ->andWhere('s.user = :user')
            ->andWhere('s.checkIn >= :start')
            ->andWhere('s.checkIn < :end')
            ->setParameter('user', $user)
            ->setParameter('start', $start, Types::DATETIMETZ_MUTABLE)
            ->setParameter('end', $end, Types::DATETIMETZ_MUTABLE)
            ->orderBy('s.checkIn', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Everyone the month's roster lists, each with the scans that month holds for them (oldest check-in first):
     * every user with at least one scan whose check-in is in the month, ACTIVE OR NOT - a leaver's payslip survives
     * - and, when $withActive is set (the caller says so for the current month), every active user, scanless ones
     * included, with an empty list. One statement for the scans (users and their roles fetch-joined) plus one for
     * the active users, whatever the month holds.
     *
     * @return list<array{user: User, scans: Scan[]}> ordered by user id
     */
    public function rosterForMonth(int $year, int $month, bool $withActive = false): array
    {
        [$start, $end] = self::monthBounds($year, $month);
        $em = $this->getEntityManager();

        $scans = $em->createQueryBuilder()
            ->select('s', 'u', 'r')
            ->from(Scan::class, 's')
            ->join('s.user', 'u')
            ->leftJoin('u.roles', 'r')
            ->andWhere('s.checkIn >= :start')
            ->andWhere('s.checkIn < :end')
            ->setParameter('start', $start, Types::DATETIMETZ_MUTABLE)
            ->setParameter('end', $end, Types::DATETIMETZ_MUTABLE)
            ->orderBy('s.checkIn', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();

        $byUser = [];
        foreach ($scans as $scan) {
            $user = $scan->getUser();
            $byUser[$user->getId()] ??= ['user' => $user, 'scans' => []];
            $byUser[$user->getId()]['scans'][] = $scan;
        }

        if ($withActive) {
            $active = $em->createQueryBuilder()
                ->select('u', 'r')
                ->from(User::class, 'u')
                ->leftJoin('u.roles', 'r')
                ->andWhere('u.isActive = true')
                ->getQuery()
                ->getResult();
            foreach ($active as $user) {
                $byUser[$user->getId()] ??= ['user' => $user, 'scans' => []];
            }
        }

        ksort($byUser);

        return array_values($byUser);
    }

    /**
     * The calendar month (in Athens) of the oldest check-in on record, for one user or - with none given - for
     * everybody; null when there is no scan. It is the floor of the Timesheets month range and the "since" of a
     * person (there is no hire date). A bare MIN, so it costs one aggregate however much history there is.
     *
     * @return array{year: int, month: int}|null
     */
    public function earliestScanMonth(?User $user = null): ?array
    {
        $connection = $this->getEntityManager()->getConnection();
        // AT TIME ZONE on a timestamptz answers wall digits in THAT zone, whatever the session's zone is.
        $sql = 'SELECT to_char(MIN(check_in) AT TIME ZONE \'Europe/Athens\', \'YYYY-MM\') FROM scans WHERE check_in IS NOT NULL';
        $params = [];
        if ($user !== null) {
            $sql .= ' AND user_id = :user';
            $params['user'] = $user->getId();
        }

        $earliest = $connection->fetchOne($sql, $params);
        if (!is_string($earliest) || preg_match('/\A(\d{4})-(\d{2})\z/', $earliest, $m) !== 1) {
            return null;
        }

        return ['year' => (int) $m[1], 'month' => (int) $m[2]];
    }

    /**
     * Every scan whose check-in falls on one calendar day IN ATHENS - the day the given instant is on - with the
     * person and their roles fetch-joined, oldest check-in first (ties by id). A shift belongs to its check-in day,
     * so one that ends after midnight stays on the day it began and the next day's query does not return it. The
     * window is [Athens midnight, the next Athens midnight), built here and bound as offset-carrying instants like
     * scansForUserInMonth(), so no session zone moves it; `+1 day` is a wall-clock step, so a 23- or 25-hour
     * clock-change day is still one calendar day. Open and closed scans alike: classifying them is the serializer's.
     *
     * @return Scan[]
     */
    public function scansCheckedInOnDay(DateTimeInterface $dayStartAthens): array
    {
        $zone = new \DateTimeZone('Europe/Athens');
        $start = \DateTime::createFromInterface($dayStartAthens)->setTimezone($zone)->setTime(0, 0);
        $end = (clone $start)->modify('+1 day');

        return $this->getEntityManager()->createQueryBuilder()
            ->select('s', 'u', 'r')
            ->from(Scan::class, 's')
            ->join('s.user', 'u')
            ->leftJoin('u.roles', 'r')
            ->andWhere('s.checkIn >= :start')
            ->andWhere('s.checkIn < :end')
            ->setParameter('start', $start, Types::DATETIMETZ_MUTABLE)
            ->setParameter('end', $end, Types::DATETIMETZ_MUTABLE)
            ->orderBy('s.checkIn', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every scan checked in within `[start, end)` -- a `ReportPeriod` window, the Dashboard's trading day -- with the
     * person and their roles fetch-joined, oldest check-in first (ties by id). Same shape, binds and ordering as
     * scansCheckedInOnDay(), over the caller's window instead of an Athens calendar day, so the Dashboard's staff
     * figures cover the very hours its sales do. Open and closed alike.
     *
     * @return Scan[]
     */
    public function scansForTradingDay(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('s', 'u', 'r')
            ->from(Scan::class, 's')
            ->join('s.user', 'u')
            ->leftJoin('u.roles', 'r')
            ->andWhere('s.checkIn >= :start')
            ->andWhere('s.checkIn < :end')
            ->setParameter('start', $start, Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('end', $end, Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('s.checkIn', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * How many people are on shift at `$now`: open scans whose check-in falls on `$now`'s Athens calendar day. The same
     * population as `TimesheetSerializer::isOnShift()` (an open scan from an earlier day was forgotten, not running),
     * counted rather than hydrated, for the sidebar badge. One COUNT, bound with offsets like `scansCheckedInOnDay()`.
     */
    public function countOnShiftNow(DateTimeInterface $now): int
    {
        $zone = new \DateTimeZone('Europe/Athens');
        $start = \DateTime::createFromInterface($now)->setTimezone($zone)->setTime(0, 0);
        $end = (clone $start)->modify('+1 day');

        return (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(Scan::class, 's')
            ->andWhere('s.checkOut IS NULL')
            ->andWhere('s.checkIn >= :start')
            ->andWhere('s.checkIn < :end')
            ->setParameter('start', $start, Types::DATETIMETZ_MUTABLE)
            ->setParameter('end', $end, Types::DATETIMETZ_MUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The Athens calendar day (`YYYY-MM-DD`) of the oldest check-in on record, or null when there is no scan: the
     * floor of the Attendance page's day range. earliestScanMonth() is only month-granular. A bare MIN.
     */
    public function earliestScanDay(): ?string
    {
        $earliest = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT to_char(MIN(check_in) AT TIME ZONE \'Europe/Athens\', \'YYYY-MM-DD\') FROM scans WHERE check_in IS NOT NULL'
        );

        return is_string($earliest) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $earliest) === 1 ? $earliest : null;
    }

    /**
     * The id of the user a scan belongs to, or null when there is no such scan. A bare column read through DBAL, so
     * it hydrates nothing: the Timesheets writes need the person BEFORE they take that person's advisory lock, and
     * an entity loaded before the lock would sit in the identity map as a stale copy of what the lock then protects.
     * A scan's owner never changes, so reading it unlocked is safe.
     */
    public function ownerIdOf(int $scanId): ?int
    {
        $owner = $this->getEntityManager()->getConnection()->fetchOne('SELECT user_id FROM scans WHERE id = ?', [$scanId]);

        return $owner === false || $owner === null ? null : (int) $owner;
    }

    /**
     * The user's scans that MAY overlap [$in, $out) as instants: checked in before $out and not ended by $in (an
     * open one has no end yet, so it is always returned). A coarse superset on purpose - the caller (the Timesheets
     * writer) decides which of them count, because "closed", "other than the one being edited" and "has a real
     * span" are rules, and a rule lives in one place. Both bounds go out as offset-carrying instants, so no
     * session zone moves the window.
     *
     * @return Scan[] oldest check-in first
     */
    public function overlapCandidates(User $user, DateTimeInterface $in, DateTimeInterface $out): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('s')
            ->from(Scan::class, 's')
            ->andWhere('s.user = :user')
            ->andWhere('s.checkIn < :out')
            ->andWhere('s.checkOut IS NULL OR s.checkOut > :in')
            ->setParameter('user', $user)
            ->setParameter('in', \DateTime::createFromInterface($in), Types::DATETIMETZ_MUTABLE)
            ->setParameter('out', \DateTime::createFromInterface($out), Types::DATETIMETZ_MUTABLE)
            ->orderBy('s.checkIn', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * [first instant of the month, first instant of the next], as Athens midnights.
     *
     * @return array{0: \DateTime, 1: \DateTime}
     */
    private static function monthBounds(int $year, int $month): array
    {
        $start = new \DateTime(sprintf('%04d-%02d-01 00:00:00', $year, $month), new \DateTimeZone('Europe/Athens'));
        $end = (clone $start)->modify('+1 month');

        return [$start, $end];
    }
}
