<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Query;
use Domain\Entities\Printer;
use Domain\Entities\PrintJob;
use Domain\Entities\User;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintJobsRepository;
use Domain\Services\PrinterHealth;
use Domain\Services\PrintJobRetention;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

/**
 * What the queue page's write actions share (spec 2026-11-02-print-queue-page 1.6, 1.7, 1.9): one transaction that
 * prunes, the row locks that make the in-flight rule real, the refusals every action words the same way, and the
 * refreshed payload every action answers.
 *
 * **`write()` is the one door.** It opens a transaction, runs the action's work, flushes, prunes finished rows past
 * retention (unless told not to) and commits - so a queue write cannot forget to prune (1.7), and a refusal (a `QueueRefusal` returned from
 * the work) rolls back and prunes nothing. The prune is `PrintJobRetention`'s raw DELETE on the same connection, so it
 * joins this transaction.
 *
 * **Jobs are read under `FOR UPDATE`, refreshed from the database.** "Nothing moves or cancels a job in flight" is a
 * claim about the state of the row at the moment of the write, and the device's `claim()` is an UPDATE that can land
 * between an unlocked read and our flush: Move would then reset `last_attempted_at` on a job another printer is
 * printing (a dish cooked twice). Locking the row serialises the two - the claim waits for our commit and then finds
 * the job no longer pending/claimable, or we wait for its commit and see the in-flight stamp. The same lock stops a late
 * device success (`Sdp` writes `completed`) racing Retry into a re-pended, already-printed job. The refresh hint makes
 * the read authoritative even when the unit of work already holds the entity.
 *
 * **APCu is not cleared by any of this**, deliberately: the 12-hour cache serves the waiter apps' `useCachedResults`
 * queries (menus, printers, routes), and no cached query reads `print_jobs`. The one reader of jobs over GraphQL is the
 * retiring legacy page, which never asks for the cache. The Printers page's own Discard keeps its clear, because it
 * always had one.
 */
final class QueueSupport
{
    /** Cancelled-by when nobody is signed in: unreachable behind the admin middleware, but `cancel()` wants a string. */
    public const UNKNOWN_ACTOR = 'άγνωστος';

    /** The column's length, as for `created_by`. */
    public const ACTOR_LENGTH = 64;

    /** @var Closure(): mixed */
    private Closure $sessionUser;

    /**
     * @param (callable(): mixed)|null $sessionUser the signed-in user (app/dependencies.php passes the 'SessionUser' entry)
     */
    public function __construct(
        private PrintJobsRepository $jobs,
        private EntityManager $em,
        private PrintJobRetention $retention,
        private ListJobs $list,
        ?callable $sessionUser = null
    ) {
        $this->sessionUser = $sessionUser === null ? fn() => null : Closure::fromCallable($sessionUser);
    }

    public function jobs(): PrintJobsRepository
    {
        return $this->jobs;
    }

    /** "Now" in the zone the application keeps its clock in; nothing sets PHP's default. */
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(ListJobs::TIMEZONE));
    }

    /**
     * Run `$work($now)` in one transaction that flushes and prunes; return what it returned.
     *
     * A `QueueRefusal` from the work rolls back and is returned as it is, to be answered by the action.
     *
     * `$prune` is true for every queue-PAGE write (spec 1.7: "any queue-page write action"). The one caller that passes
     * false is the Printers page's Discard, which is not a queue-page action: its contract is that it touches failures
     * and nothing else, and retention riding on it would delete old completed rows from a button that says otherwise.
     *
     * @template T
     * @param Closure(DateTimeImmutable): T $work
     * @return T|QueueRefusal
     */
    public function write(Closure $work, bool $prune = true): mixed
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $now = $this->now();
            $result = $work($now);
            if ($result instanceof QueueRefusal) {
                $connection->rollBack();

                return $result;
            }
            $this->em->flush();
            if ($prune) {
                $this->retention->prune($now);
            }
            $connection->commit();

            return $result;
        } catch (Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    /** The job with this id, locked and re-read from the database, or null. Must run inside `write()`. */
    public function lockedJob(?int $id): ?PrintJob
    {
        if ($id === null) {
            return null;
        }

        return $this->lockedQuery('SELECT p FROM Domain\Entities\PrintJob p WHERE p.id = :id')
            ->setParameter('id', $id)
            ->getOneOrNullResult();
    }

    /**
     * Every failed job - or only those under one printer NAME - locked and re-read. Must run inside `write()`.
     *
     * @return list<PrintJob>
     */
    public function lockedFailed(?string $printerName = null): array
    {
        $query = $this->lockedQuery(
            'SELECT p FROM Domain\Entities\PrintJob p WHERE p.status = :status'
            . ($printerName === null ? '' : ' AND p.printer = :printer')
            . ' ORDER BY p.id'
        )->setParameter('status', PrintJobStatus::failed);
        if ($printerName !== null) {
            $query->setParameter('printer', $printerName);
        }

        return $query->getResult();
    }

    /** The printer with this id as the database has it now, or null: the move re-reads its target inside the transaction. */
    public function freshPrinter(int $id): ?Printer
    {
        return $this->em->createQuery('SELECT p FROM Domain\Entities\Printer p WHERE p.id = :id')
            ->setParameter('id', $id)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    private function lockedQuery(string $dql): Query
    {
        return $this->em->createQuery($dql)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true);
    }

    /** The word for a job's state, as the stored status except that an in-flight pending job is `printing`. */
    public function stateOf(PrintJob $job, DateTimeImmutable $now): string
    {
        return $job->isInFlight($now) ? 'printing' : $job->getStatus();
    }

    /** The Greek word for each state a refusal can name. */
    private const STATE_LABELS = [
        'pending' => 'Σε αναμονή',
        'printing' => 'Τυπώνεται',
        'failed' => 'Αποτυχία',
        'completed' => 'Εκτυπώθηκε',
        'cancelled' => 'Ακυρώθηκε',
    ];

    /** The refusal for an action that does not apply to the job's state, naming the state both ways. */
    public function wrongState(PrintJob $job, DateTimeImmutable $now): QueueRefusal
    {
        $state = $this->stateOf($job, $now);

        return QueueRefusal::conflict(
            sprintf('Η ενέργεια δεν είναι δυνατή: η εργασία είναι «%s»', self::STATE_LABELS[$state] ?? $state),
            ['status' => $state]
        );
    }

    /** The refusal while the device may be mid-print: wait out the withhold. */
    public function inFlight(): QueueRefusal
    {
        return QueueRefusal::conflict(
            'Η εργασία τυπώνεται αυτή τη στιγμή — δοκιμάστε ξανά σε ένα λεπτό',
            ['status' => 'printing']
        );
    }

    /** The refusal for a job too old for the queue to hand out, where the only way out is to cancel it. */
    public function stranded(): QueueRefusal
    {
        return QueueRefusal::conflict(
            sprintf(
                'Η εργασία είναι παλιότερη από %d ώρες και δεν μπορεί να ξανασταλεί — ακυρώστε την',
                PrinterHealth::STRANDED_AFTER_SECONDS / 3600
            ),
            ['status' => 'stranded']
        );
    }

    /** Who is doing this: the session user's full name, cut to the column, as `created_by` is. */
    public function actor(): string
    {
        $user = ($this->sessionUser)();
        $name = $user instanceof User ? trim($user->getFullName()) : '';

        return $name === '' ? self::UNKNOWN_ACTOR : mb_substr($name, 0, self::ACTOR_LENGTH, 'UTF-8');
    }

    /**
     * The answer every write gives: the list payload for the chip the page is on (`?chip=`, normalised by `payload()`),
     * plus what the action adds.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function answer(Request $request, array $extra = []): array
    {
        $chip = $request->getQueryParams()['chip'] ?? null;

        return $this->list->payload(is_string($chip) ? $chip : PrintJobsRepository::DEFAULT_CHIP) + $extra;
    }
}
