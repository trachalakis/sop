<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DatePeriod;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Entities\Scan;
use Domain\Entities\User;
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

	public function findLastUserCheckIn($user)
	{
		$qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('s')
            ->from(Scan::class, 's')
            ->andWhere(
                $qb->expr()->andX(
                    $qb->expr()->isNotNull('s.checkIn'),
                    $qb->expr()->isNull('s.checkOut'),
                    $qb->expr()->eq('s.user', ':user')
                )
            )
            ->setParameter(':user', $user);

        $result = $qb->getQuery()->getResult();

       	if (count($result) == 0) {
       		return null;
       	} else if (count($result) == 1) {
       		return $qb->getQuery()->getResult()[0];
       	} else {
       		throw new \Exception('Scan table is corrupt');
       	}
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
            ->setParameter(':startDate', $datePeriod->getStartDate())
            ->setParameter(':endDate', $datePeriod->getEndDate())
            ->orderBy('s.checkIn', 'asc');

        return $qb->getQuery()->getResult();
    }

    /**
     * The user's scans with no check-out, newest check-in first. Normally zero or one; two is the state
     * findLastUserCheckIn() calls corrupt, and a read endpoint must still be able to describe it.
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
     * instead of trusting the caller: this id, this user's, still OPEN, and checked in strictly less than $seconds
     * before $now but not after it. A caller that mixed up a row, a user or a clock deletes nothing.
     * The instants go out as offset-carrying timestamps, so the session zone cannot move the window. The stored
     * check-in is floored to the second before it is compared, because PHP's verdict (HoursSupport::isDoubleTap())
     * works in whole seconds: a check-in with a fraction (a raw-SQL writer, the legacy clock) must not be a
     * double-tap to PHP and survive the DELETE.
     */
    public function deleteOpenScanYoungerThan(Scan $scan, DateTimeInterface $now, int $seconds): int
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
                'user' => $scan->getUser()->getId(),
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
}
