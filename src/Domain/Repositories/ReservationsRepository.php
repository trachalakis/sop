<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Reservation;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;

class ReservationsRepository extends EntityRepository
{
	public function findByDate(\Datetime $date)
	{
		$qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('r')
            ->from(Reservation::class, 'r')
            ->andWhere(
                $qb->expr()->eq('DATE(r.dateTime)', ':date')
            )
            ->orderBy('r.dateTime', 'asc')
            ->setParameter(':date', $date->format('Y-m-d'));

        return $qb->getQuery()->getResult();
	}

	/**
	 * The bookings of one trading day: `date_time` in the half-open window [$start, $end), oldest first (ties by id).
	 * The bounds bind as instants WITH their offset, so the window is right whatever zone PHP and PostgreSQL run in.
	 *
	 * @return Reservation[]
	 */
	public function reservationsForTradingDay(DateTimeImmutable $start, DateTimeImmutable $end): array
	{
		return $this->getEntityManager()->createQueryBuilder()
			->select('r')
			->from(Reservation::class, 'r')
			->where('r.dateTime >= :start')
			->andWhere('r.dateTime < :end')
			->orderBy('r.dateTime', 'asc')
			->addOrderBy('r.id', 'asc')
			->setParameter('start', $start, Types::DATETIMETZ_IMMUTABLE)
			->setParameter('end', $end, Types::DATETIMETZ_IMMUTABLE)
			->getQuery()
			->getResult();
	}

	public function persist(Reservation $reservation)
	{
		$this->getEntityManager()->persist($reservation);
	   	$this->getEntityManager()->flush();
	}

	public function delete(Reservation $reservation)
	{
		$this->getEntityManager()->remove($reservation);
	   	$this->getEntityManager()->flush();
	}
}