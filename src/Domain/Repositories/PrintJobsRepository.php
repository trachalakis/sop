<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;
use Domain\Services\PrintJobRetry;

class PrintJobsRepository extends EntityRepository
{
	public function persist(PrintJob $printJob)
	{
        $this->getEntityManager()->persist($printJob);
       	$this->getEntityManager()->flush();
	}

	public function delete(PrintJob $printJob)
	{
        $this->getEntityManager()->remove($printJob);
       	$this->getEntityManager()->flush();
	}

	public function findSince(DateTimeImmutable $since): array
	{
		return $this->createQueryBuilder('p')
			->where('p.createdAt >= :since')
			->setParameter('since', $since)
			->orderBy('p.createdAt', 'desc')
			->getQuery()
			->getResult();
	}

	/**
	 * The job to hand this printer next: the oldest pending one that is not in flight and has tries left.
	 *
	 * "In flight" is a job handed out within IN_FLIGHT_SECONDS of `$now` (see PrintJobRetry). The cutoff is bound as a
	 * timestamptz so the comparison is between instants whatever zone PHP or the database session runs in; a plain
	 * DateTimeImmutable parameter is sent as a wall-clock string with no offset, and would shift the window by the zone
	 * difference.
	 */
	public function nextFor(string $printer, DateTimeImmutable $now): ?PrintJob
	{
		return $this->createQueryBuilder('p')
			->where('p.printer = :printer')
			->andWhere('p.status = :status')
			->andWhere('p.attempts < :max')
			->andWhere('p.lastAttemptedAt IS NULL OR p.lastAttemptedAt < :cutoff')
			->setParameter('printer', $printer)
			->setParameter('status', PrintJobStatus::pending)
			->setParameter('max', PrintJobRetry::MAX_ATTEMPTS)
			->setParameter('cutoff', $this->inFlightCutoff($now), Types::DATETIMETZ_IMMUTABLE)
			->orderBy('p.createdAt', 'ASC')
			->addOrderBy('p.id', 'ASC')
			->setMaxResults(1)
			->getQuery()
			->getOneOrNullResult();
	}

	/**
	 * Pending jobs that have used every hand-out and are no longer in flight, so no answer can still arrive for the last
	 * one: these are the jobs that will never be handed out again and must be failed rather than left pending.
	 *
	 * @return list<PrintJob>
	 */
	public function exhaustedFor(string $printer, DateTimeImmutable $now): array
	{
		return $this->createQueryBuilder('p')
			->where('p.printer = :printer')
			->andWhere('p.status = :status')
			->andWhere('p.attempts >= :max')
			->andWhere('p.lastAttemptedAt IS NULL OR p.lastAttemptedAt < :cutoff')
			->setParameter('printer', $printer)
			->setParameter('status', PrintJobStatus::pending)
			->setParameter('max', PrintJobRetry::MAX_ATTEMPTS)
			->setParameter('cutoff', $this->inFlightCutoff($now), Types::DATETIMETZ_IMMUTABLE)
			->orderBy('p.createdAt', 'ASC')
			->addOrderBy('p.id', 'ASC')
			->getQuery()
			->getResult();
	}

	private function inFlightCutoff(DateTimeImmutable $now): DateTimeImmutable
	{
		return $now->modify('-' . PrintJobRetry::IN_FLIGHT_SECONDS . ' seconds');
	}
}
