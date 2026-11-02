<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;
use Domain\Services\PrintJobRetry;
use Domain\Services\PrinterHealth;

class PrintJobsRepository extends EntityRepository
{
	/** How long a failed job stays on the page. */
	public const FAILED_VISIBLE_DAYS = 7;

	/** The queue page's chips (spec 2026-11-02-print-queue-page 1.2), in the order the page shows them. */
	public const CHIPS = ['pending', 'failed', 'printed', 'cancelled', 'all'];

	public const DEFAULT_CHIP = 'pending';

	/** How long a `completed` job counts as "printed" on the page: the design's "printed today", a day. */
	public const PRINTED_WINDOW_SECONDS = 24 * 3600;

	public function persist(PrintJob $printJob)
	{
        $this->getEntityManager()->persist($printJob);
       	$this->getEntityManager()->flush();
	}

	/**
	 * Write out every change held in the unit of work.
	 *
	 * For a caller that changed several jobs at once and wants ONE transaction rather than one each: `persist()`
	 * flushes, so calling it per job on the hot poll path costs a round trip per job.
	 */
	public function flush(): void
	{
		$this->getEntityManager()->flush();
	}

	public function delete(PrintJob $printJob)
	{
        $this->getEntityManager()->remove($printJob);
       	$this->getEntityManager()->flush();
	}

	/**
	 * What `/admin/print-jobs` lists (spec 2026-10-29-printer-liveness 1.5): everything created since `$since`, plus every
	 * pending job whatever its age, plus the jobs that FAILED in the last FAILED_VISIBLE_DAYS days.
	 *
	 * Pending is unbounded because an old pending row is the jam. Failed is bounded because otherwise the page would open
	 * on the migration's strandings forever, which is the permanent noise that hid the jam in the first place.
	 *
	 * The failed window counts from `failed_at`, not from `created_at`, and that is the whole point of the column. A job
	 * that sat pending through a three-week outage and is then failed - by the retry ceiling once the device comes back,
	 * or for being stranded - was created three weeks ago, so a window keyed on creation dropped it from the page at the
	 * exact moment it stopped being recoverable, and its content exists nowhere else. Keying on failure also covers the
	 * stranded-on-contact failure, which never handed the job out and so has `last_attempted_at` NULL.
	 *
	 * Rows failed before the column existed have `failed_at` NULL, and NULL fails the `>=` naturally, so the 37 the
	 * previous migration stranded stay off the page - the outcome spec 1.5 argues for, reached without a backfilled
	 * guess at a time nothing recorded.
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
				'(p.status = :failed AND p.failedAt >= :failedSince)',
			))
			->setParameter('since', $since, Types::DATETIMETZ_IMMUTABLE)
			->setParameter('pending', PrintJobStatus::pending)
			->setParameter('failed', PrintJobStatus::failed)
			->setParameter('failedSince', new DateTimeImmutable('-' . self::FAILED_VISIBLE_DAYS . ' days'), Types::DATETIMETZ_IMMUTABLE)
			// Newest first, and the page has no limit, so the whole answer is sent. If a limit is ever added it would
			// discard the OLDEST rows under this ordering - which are the stranded ones, the only rows on the page
			// nobody can see anywhere else. A test pins the direction so that trade-off cannot be changed silently.
			->orderBy('p.createdAt', 'desc')
			->getQuery()
			->getResult();
	}

	/**
	 * The job to hand this printer next: the oldest pending one that is not in flight, has tries left, and is not
	 * stranded.
	 *
	 * The age bound is what keeps the queue from spraying paper (spec 0.3's anti-goal: "Printing five-month-old bills.
	 * Resolving the backlog must not spray paper"). Without it a printer dead for three weeks, once repaired, is
	 * answered with the OLDEST job and drains three weeks of bills and kitchen tickets chronologically at one a minute.
	 * The cutoff is PrinterHealth::STRANDED_AFTER_SECONDS, the same instant that makes the page call a job stranded, so
	 * the queue and the word it publishes agree: a job this query refuses is one the page has already given up on, and
	 * `strandedFor()` is what then fails it rather than leaving it pending for ever.
	 *
	 * It is the exact complement of PrinterHealth::isStranded() - that asks `createdAt + STRANDED < now`, this asks
	 * `createdAt >= now - STRANDED` - so every pending job is either handed out or stranded, never both and never
	 * neither.
	 *
	 * "In flight" is a job handed out within IN_FLIGHT_SECONDS of `$now` (see PrintJobRetry). Both cutoffs are bound as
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
			->andWhere('p.createdAt >= :notBefore')
			->andWhere('p.lastAttemptedAt IS NULL OR p.lastAttemptedAt < :cutoff')
			->setParameter('printer', $printer)
			->setParameter('status', PrintJobStatus::pending)
			->setParameter('max', PrintJobRetry::MAX_ATTEMPTS)
			->setParameter('notBefore', $this->strandedCutoff($now), Types::DATETIMETZ_IMMUTABLE)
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
	 * Pending jobs too old to be real: ones `nextFor()` will never hand out again because they are past
	 * PrinterHealth::STRANDED_AFTER_SECONDS. The caller fails them, so the age bound on hand-out does not simply leave
	 * them pending for ever.
	 *
	 * Strictly older than the cutoff, the exact complement of `nextFor()`'s bound to the microsecond, because both read
	 * `strandedCutoff()` off the same `$now`: a job on the boundary is handed out, not failed. (PrinterHealth::
	 * isStranded() asks the same question of a single job but adds its seconds to the job's wall clock rather than
	 * subtracting them from now, so across a DST change the two disagree for an hour. Harmless -- one colours a badge
	 * and this one decides a write -- but they are not the same arithmetic, so do not read one as proving the other.)
	 *
	 * In flight is excluded, exactly as `exhaustedFor()` excludes it, and for a sharper reason: a job handed out ten
	 * seconds before it crossed the threshold is *printing right now*. Sweeping it would mark a successful print
	 * `failed` with a reason saying it was never printed, and then discard the device's answer when it arrives,
	 * because the row is no longer pending. It is swept on a later poll if no answer ever comes.
	 *
	 * @return list<PrintJob>
	 */
	public function strandedFor(string $printer, DateTimeImmutable $now): array
	{
		return $this->createQueryBuilder('p')
			->where('p.printer = :printer')
			->andWhere('p.status = :status')
			->andWhere('p.createdAt < :notBefore')
			->andWhere('p.lastAttemptedAt IS NULL OR p.lastAttemptedAt < :cutoff')
			->setParameter('printer', $printer)
			->setParameter('status', PrintJobStatus::pending)
			->setParameter('notBefore', $this->strandedCutoff($now), Types::DATETIMETZ_IMMUTABLE)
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

	/**
	 * What the Printers page says about one printer's queue: `{pending, failed, retryable}`, counted by the name
	 * `print_jobs.printer` stores (spec 2026-10-30-printers-page-design 1.2).
	 *
	 * `failed` is every failure; `retryable` is the subset `Try again` can act on, which is NOT the same number and
	 * is why both are published. `nextFor()` refuses a job created more than PrinterHealth::STRANDED_AFTER_SECONDS
	 * ago and `strandedFor()` re-fails it on the next poll, so re-queueing an older failure either does nothing or,
	 * if nothing ever polls, leaves it pending for ever (spec 1.7). The live queue is the extreme case: 37
	 * failures, every one of them months old, so `retryable` is 0 on all four printers and a button drawn from
	 * `failed` would do nothing on every click.
	 *
	 * The bound is `nextFor()`'s own, read off `strandedCutoff()`, and it is the same arithmetic as
	 * `PrintJob::isRetryable()` -- `createdAt >= now - STRANDED_AFTER_SECONDS` -- so the count and the per-job
	 * answer the retry endpoint gives cannot disagree. A row with NULL `created_at` (the column is nullable) fails
	 * the comparison and so is not counted retryable, exactly as `isRetryable()` refuses one whose age is unknown.
	 *
	 * "Now" is built here, in Europe/Athens because nothing sets PHP's default zone, rather than taken from the
	 * caller: every figure this feeds is a display, and the clock it is compared against is 48 hours wide.
	 *
	 * @return array{pending: int, failed: int, retryable: int}
	 */
	public function countFor(string $printer): array
	{
		$now = new DateTimeImmutable('now', new DateTimeZone('Europe/Athens'));

		$row = $this->createQueryBuilder('p')
			->select(
				'SUM(CASE WHEN p.status = :pending THEN 1 ELSE 0 END) AS pending',
				'SUM(CASE WHEN p.status = :failed THEN 1 ELSE 0 END) AS failed',
				'SUM(CASE WHEN p.status = :failed AND p.createdAt >= :notBefore THEN 1 ELSE 0 END) AS retryable',
			)
			->where('p.printer = :printer')
			->setParameter('printer', $printer)
			// The enum's VALUE, because the CASE sits in the SELECT where Doctrine infers no type from a mapped
			// field and would hand the enum object itself to the driver.
			->setParameter('pending', PrintJobStatus::pending->value)
			->setParameter('failed', PrintJobStatus::failed->value)
			->setParameter('notBefore', $this->strandedCutoff($now), Types::DATETIMETZ_IMMUTABLE)
			->getQuery()
			->getSingleResult();

		// SUM over no rows is NULL, which is 0 jobs.
		return [
			'pending' => (int) ($row['pending'] ?? 0),
			'failed' => (int) ($row['failed'] ?? 0),
			'retryable' => (int) ($row['retryable'] ?? 0),
		];
	}

	/**
	 * Move this printer's whole queue onto its new name, and report how many rows moved.
	 *
	 * `print_jobs.printer` holds the NAME with no foreign key, and a device's SDP `ID` must equal that name for
	 * `/printers/sdp` to recognise it (spec 2026-10-30-printers-page-design 1.4). So a rename that touched only the
	 * `printers` row would leave the queue addressed to a printer that answers to nothing: never handed out, never
	 * failed by the retry ceiling, and invisible to every screen. The caller runs this inside the SAME transaction
	 * as the name change, so the two cannot half-happen.
	 *
	 * **The match is exact, and that is load-bearing.** A bound parameter compares the whole string, so
	 * `label-x2` and `label-x ` are different printers rather than variants of `label-x`. Written as a prefix or a
	 * LIKE it would sweep a neighbour's queue onto this printer's new name, which no screen would ever show.
	 *
	 * **Why it cannot interleave destructively with a poll.** `/printers/sdp` selects a candidate by name but
	 * CLAIMS it with `claim()`, a conditional UPDATE on `id` -- not on the name. So a poll that selected rows under
	 * the old name and reaches its claim after this statement commits still claims the same ROW, and prints the
	 * same job, under whichever name the row now carries; it cannot claim a job twice and cannot lose one. The one
	 * real consequence is physical and outside the database: the device keeps its old `ID` until the owner
	 * reconfigures it, which is what the rename dialog warns about, naming the new value.
	 *
	 * Raw SQL rather than DQL: this is a bulk UPDATE over a column with no entity relation, and any PrintJob the
	 * caller's unit of work happens to hold is a display row the response rebuilds from the database anyway.
	 */
	public function renamePrinter(string $old, string $new): int
	{
		return (int) $this->getEntityManager()->getConnection()->executeStatement(
			'UPDATE print_jobs SET printer = :new WHERE printer = :old',
			['new' => $new, 'old' => $old],
			['new' => Types::STRING, 'old' => Types::STRING],
		);
	}

	private function inFlightCutoff(DateTimeImmutable $now): DateTimeImmutable
	{
		return $now->modify('-' . PrintJobRetry::IN_FLIGHT_SECONDS . ' seconds');
	}

	/** The instant a pending job older than which is stranded: the one meaning, read from PrinterHealth. */
	private function strandedCutoff(DateTimeImmutable $now): DateTimeImmutable
	{
		return $now->modify('-' . PrinterHealth::STRANDED_AFTER_SECONDS . ' seconds');
	}

	/**
	 * The rows a chip of the queue page lists, newest first (spec 2026-11-02-print-queue-page 1.5):
	 *
	 *  - pending   every `pending` row, any age (an old pending row is the jam);
	 *  - failed    every `failed` row still in the table, `failed_at` NULL or not -- the 37 the migration failed have
	 *              none, and they are exactly the rows the owner has to be able to see and cancel;
	 *  - printed   `completed` and last handed out within PRINTED_WINDOW_SECONDS, on the clock `PrintJobRetention` ages completed rows by,
	 *              COALESCE(last_attempted_at, created_at): there is no completed-at column, `Sdp` completes a job on the device's
	 *              confirmation of its LAST hand-out, and a job created yesterday and retried now must appear here;
	 *  - cancelled every `cancelled` row still in the table (retention bounds it);
	 *  - all       the union of the four windows (a completed row past the printed window is on no chip).
	 *
	 * An unrecognised chip is the default chip, so a caller cannot ask for an unfiltered table by accident.
	 *
	 * Ordering is `created_at` descending with `id` descending as the tie-break: rows created in the same instant
	 * (a round of tickets is written in one request) would otherwise come back in whatever order the plan happens to
	 * produce, and the list would shuffle between two polls.
	 *
	 * @return PrintJob[]
	 */
	public function findForChip(string $chip, DateTimeImmutable $now): array
	{
		$query = $this->createQueryBuilder('p');
		switch (in_array($chip, self::CHIPS, true) ? $chip : self::DEFAULT_CHIP) {
			case 'failed':
				$query->where('p.status = :status')->setParameter('status', PrintJobStatus::failed);
				break;
			case 'printed':
				$query->where('p.status = :status AND COALESCE(p.lastAttemptedAt, p.createdAt) >= :printedSince')
					->setParameter('status', PrintJobStatus::completed)
					->setParameter('printedSince', $this->printedCutoff($now), Types::DATETIMETZ_IMMUTABLE);
				break;
			case 'cancelled':
				$query->where('p.status = :status')->setParameter('status', PrintJobStatus::cancelled);
				break;
			case 'all':
				// The four windows, spelled out rather than "everything": a completed row older than the printed
				// window is in the table (retention keeps it a week) and is on no chip.
				$query->where('p.status IN (:open) OR (p.status = :completed AND COALESCE(p.lastAttemptedAt, p.createdAt) >= :printedSince)')
					->setParameter('open', [PrintJobStatus::pending, PrintJobStatus::failed, PrintJobStatus::cancelled])
					->setParameter('completed', PrintJobStatus::completed)
					->setParameter('printedSince', $this->printedCutoff($now), Types::DATETIMETZ_IMMUTABLE);
				break;
			default:
				$query->where('p.status = :status')->setParameter('status', PrintJobStatus::pending);
		}

		return $query->orderBy('p.createdAt', 'desc')->addOrderBy('p.id', 'desc')->getQuery()->getResult();
	}

	/**
	 * The size of every chip, in one statement, whichever chip is being viewed. `all` is the sum of the other four,
	 * which is what `findForChip('all')` lists.
	 *
	 * `completedInTable` is NOT a chip and is not part of `all`: it is every `completed` row in the table, past the Printed
	 * window and up to the second the payload's `serverNow` shows, which is what Clear printed deletes. The confirmation
	 * names this number and posts that `serverNow` back as `before`, so the count the owner is shown and the rows that die
	 * are the same set (`clearCompleted()`). It is bound to the whole second `serverNow` prints, not to the microsecond
	 * `$now` carries, so a row completing in the fraction after the printed second is in neither.
	 *
	 * @return array{pending: int, failed: int, printed: int, cancelled: int, all: int, completedInTable: int}
	 */
	public function chipCounts(DateTimeImmutable $now): array
	{
		$row = $this->createQueryBuilder('p')
			->select(
				'SUM(CASE WHEN p.status = :pending THEN 1 ELSE 0 END) AS pending',
				'SUM(CASE WHEN p.status = :failed THEN 1 ELSE 0 END) AS failed',
				'SUM(CASE WHEN p.status = :completed AND COALESCE(p.lastAttemptedAt, p.createdAt) >= :printedSince THEN 1 ELSE 0 END) AS printed',
				'SUM(CASE WHEN p.status = :cancelled THEN 1 ELSE 0 END) AS cancelled',
				'SUM(CASE WHEN p.status = :completed AND COALESCE(p.lastAttemptedAt, p.createdAt) <= :asOf THEN 1 ELSE 0 END) AS completedInTable',
			)
			// The enum's VALUE: the CASEs sit in the SELECT, where Doctrine infers no type from a mapped field.
			->setParameter('pending', PrintJobStatus::pending->value)
			->setParameter('failed', PrintJobStatus::failed->value)
			->setParameter('completed', PrintJobStatus::completed->value)
			->setParameter('cancelled', PrintJobStatus::cancelled->value)
			->setParameter('printedSince', $this->printedCutoff($now), Types::DATETIMETZ_IMMUTABLE)
			->setParameter('asOf', $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s')), Types::DATETIMETZ_IMMUTABLE)
			->getQuery()
			->getSingleResult();

		// SUM over no rows is NULL, which is 0 jobs.
		$counts = [
			'pending' => (int) ($row['pending'] ?? 0),
			'failed' => (int) ($row['failed'] ?? 0),
			'printed' => (int) ($row['printed'] ?? 0),
			'cancelled' => (int) ($row['cancelled'] ?? 0),
		];
		$counts['all'] = array_sum($counts);
		$counts['completedInTable'] = (int) ($row['completedInTable'] ?? 0);

		return $counts;
	}

	/**
	 * What the sidebar badge shows (spec 2026-11-02-print-queue-page 1.1): the jobs that need a person's attention, which
	 * is `pending` and `failed` and nothing else -- not `cancelled`, not `completed`, and not the chip windows. A failed
	 * job counts at ANY age, so the 37 rows the stranding migration failed count until someone cancels them (spec claim 6):
	 * the badge is the honest size of the queue, and the page's chip windows (Pending, Failed and the rest, see `ListJobs`) are views of it, not the queue.
	 *
	 * One grouped query over `print_jobs_status_idx`, run on every back-office page load, so it selects nothing but the
	 * status and the count.
	 *
	 * @return array{pending: int, failed: int}
	 */
	public function badgeCounts(): array
	{
		$rows = $this->createQueryBuilder('p')
			->select('p.status AS status', 'COUNT(p.id) AS n')
			->where('p.status IN (:statuses)')
			->setParameter('statuses', [PrintJobStatus::pending, PrintJobStatus::failed])
			->groupBy('p.status')
			->getQuery()
			->getArrayResult();

		$counts = ['pending' => 0, 'failed' => 0];
		foreach ($rows as $row) {
			$status = $row['status'] instanceof PrintJobStatus ? $row['status'] : PrintJobStatus::from($row['status']);
			if (array_key_exists($status->value, $counts)) {
				$counts[$status->value] = (int) $row['n'];
			}
		}

		return $counts;
	}

	private function printedCutoff(DateTimeImmutable $now): DateTimeImmutable
	{
		return $now->modify('-' . self::PRINTED_WINDOW_SECONDS . ' seconds');
	}
}
