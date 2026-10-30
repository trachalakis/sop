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
	/** How long a failed job stays on the page. */
	public const FAILED_VISIBLE_DAYS = 7;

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

	/**
	 * What `/admin/print-jobs` lists (spec 2026-10-29-printer-liveness 1.5): everything created since `$since`, plus every
	 * pending job whatever its age, plus the failed jobs of the last FAILED_VISIBLE_DAYS days.
	 *
	 * Pending is unbounded because an old pending row is the jam. Failed is bounded because otherwise the page would open
	 * on the migration's strandings forever, which is the permanent noise that hid the jam in the first place.
	 *
	 * Both cutoffs are bound as timestamptz, as nextFor() binds its own, so the comparison is between instants whatever
	 * zone PHP or the database session runs in.
	 */
	public function findSince(DateTimeImmutable $since): array
	{
		$query = $this->createQueryBuilder('p');

		return $query
			->where($query->expr()->orX(
				'p.createdAt >= :since',
				'p.status = :pending',
				'(p.status = :failed AND p.createdAt >= :failedSince)',
			))
			->setParameter('since', $since, Types::DATETIMETZ_IMMUTABLE)
			->setParameter('pending', PrintJobStatus::pending)
			->setParameter('failed', PrintJobStatus::failed)
			->setParameter('failedSince', new DateTimeImmutable('-' . self::FAILED_VISIBLE_DAYS . ' days'), Types::DATETIMETZ_IMMUTABLE)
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

	/**
	 * Take a job for hand-out: count the attempt and stamp it, in ONE statement, and report whether this caller won it.
	 *
	 * Selecting a job and handing it out are separate steps, so two devices polling under one printer's name can both
	 * select the same row. The conditional UPDATE is what makes exactly one of them win: the loser finds the winner's
	 * stamp inside the window and changes no row. The increment is inside the statement too. Counting it through the
	 * entity (read, add one, write) would let each racer write the same number, and the ceiling the whole retry scheme
	 * rests on would undercount by one per racer.
	 *
	 * `attempts < :max` keeps the claim correct on its own terms rather than only in the context of its caller. `$now` is
	 * taken when the request starts, so a request that stalls past the window before reaching this UPDATE can find the row
	 * freshly claimable by a second request that selected it meanwhile; without the clause that second claim would take
	 * the attempts past the ceiling and hand out one more ticket.
	 *
	 * The parentheses round the OR are load-bearing: raw SQL gets none from Doctrine, and without them AND binds
	 * tighter and the statement claims any row last handed out before the cutoff.
	 *
	 * On success the managed entity is refreshed, because the UPDATE bypassed the identity map and the caller is about
	 * to build a response from it.
	 */
	public function claim(PrintJob $job, DateTimeImmutable $now): bool
	{
		$connection = $this->getEntityManager()->getConnection();
		$claimed = $connection->executeStatement(
			'UPDATE print_jobs
			    SET attempts = attempts + 1, last_attempted_at = :now
			  WHERE id = :id
			    AND status = :status
			    AND attempts < :max
			    AND (last_attempted_at IS NULL OR last_attempted_at < :cutoff)',
			[
				'now' => $now,
				'id' => $job->getId(),
				'status' => PrintJobStatus::pending->value,
				'max' => PrintJobRetry::MAX_ATTEMPTS,
				'cutoff' => $this->inFlightCutoff($now),
			],
			[
				'now' => Types::DATETIMETZ_IMMUTABLE,
				'id' => Types::INTEGER,
				'status' => Types::STRING,
				'max' => Types::INTEGER,
				'cutoff' => Types::DATETIMETZ_IMMUTABLE,
			],
		);

		if ($claimed !== 1) {
			return false;
		}

		$this->getEntityManager()->refresh($job);

		return true;
	}

	private function inFlightCutoff(DateTimeImmutable $now): DateTimeImmutable
	{
		return $now->modify('-' . PrintJobRetry::IN_FLIGHT_SECONDS . ' seconds');
	}
}
