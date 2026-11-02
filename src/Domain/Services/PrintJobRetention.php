<?php

declare(strict_types=1);

namespace Domain\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Domain\Enums\PrintJobStatus;

/**
 * How long a finished print job is kept (spec 2026-11-02-print-queue-page 1.7): `completed` and `cancelled` rows go
 * after RETENTION_DAYS, and `pending` and `failed` rows are never pruned - a failure is evidence and a pending row is
 * the jam, and both leave only by being cancelled and then waiting out the same seven days.
 *
 * The age is a different column for each status because the two stories differ. A cancelled row has `cancelled_at`.
 * A completed row has no `completed_at`, and a job that waited days before it printed should get its seven days from the
 * print, not from the order, so it ages from `COALESCE(last_attempted_at, created_at)` - the last hand-out, which is
 * what confirmed it. A cancelled row that the device printed anyway is `completed` (Sdp, deliberately) and ages that way.
 *
 * Callers prune inside the transaction of a write - a job creation or a queue-page action - and NEVER from the
 * SDP/status device endpoints, which are the unauthenticated hot path. `prune()` takes the EntityManager's connection,
 * so it joins whatever transaction its caller is in rather than opening one of its own.
 */
final class PrintJobRetention
{
    public const RETENTION_DAYS = 7;

    public function __construct(private EntityManager $em)
    {
    }

    /**
     * Delete the finished rows older than the retention window, and say how many went.
     *
     * One raw DELETE, no entity loads: this runs on every job creation, and loading a week of printed jobs (each
     * carrying an XML document) to remove them would put that cost on the path that prints a bill. Any PrintJob the
     * caller's unit of work holds for a deleted row is stale afterwards, which is the caller's to know - the queue page
     * rebuilds its response from the database.
     *
     * Both comparisons are against a bound timestamptz instant, so the boundary is the same whatever zone PHP or the
     * session runs in. A row exactly at the cutoff is kept (`<`, not `<=`).
     */
    public function prune(DateTimeImmutable $now): int
    {
        return (int) $this->em->getConnection()->executeStatement(
            'DELETE FROM print_jobs
              WHERE (status = :completed AND COALESCE(last_attempted_at, created_at) < :cutoff)
                 OR (status = :cancelled AND cancelled_at < :cutoff)',
            [
                'completed' => PrintJobStatus::completed->value,
                'cancelled' => PrintJobStatus::cancelled->value,
                'cutoff' => $now->modify('-' . self::RETENTION_DAYS . ' days'),
            ],
            [
                'completed' => Types::STRING,
                'cancelled' => Types::STRING,
                'cutoff' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );
    }
}
