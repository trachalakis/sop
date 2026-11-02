<?php

declare(strict_types=1);

namespace Application\Serializers;

use DateTimeImmutable;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;

/**
 * A print job as the queue page shows it (spec 2026-11-02-print-queue-page 1.9).
 *
 * `toArray()` is the LIST row and carries no `xml`: a stored ticket is 25-48 KB, the list is re-read every five
 * seconds, and nothing in a row needs it. `toDetail()` is the one place the xml is added, for the single-job read the
 * drawer makes. The absence is deliberate and pinned by asserting the key is missing, not by a size.
 *
 * `displayStatus` is the stored status except for one case: a `pending` job that is in flight (`PrintJob::isInFlight()`,
 * the queue's own 60 s withhold) is `printing`. "Printing" is never stored, so it is derived here and from nothing but
 * that predicate -- a second copy of the rule would let the badge and the Cancel/Move 409 disagree.
 */
final class PrintJobSerializer
{
    /** The derived status word; not a stored `PrintJobStatus` value. */
    public const PRINTING = 'printing';

    /**
     * How a timestamp is spelled: ISO 8601 with the offset, in the zone of `$now`. The printers payload spells its
     * times without an offset, but this one is compared against `serverNow` by a browser in another zone, and an
     * offset is what makes that comparison an instant rather than a wall-clock guess.
     */
    public const TIME_FORMAT = DATE_ATOM;

    public static function time(?DateTimeImmutable $at, DateTimeImmutable $now): ?string
    {
        return $at?->setTimezone($now->getTimezone())->format(self::TIME_FORMAT);
    }

    /** @return array<string, mixed> */
    public static function toArray(PrintJob $job, DateTimeImmutable $now): array
    {
        $inFlight = $job->isInFlight($now);

        return [
            'id' => $job->getId(),
            'title' => $job->getTitle(),
            // The printer's NAME as stored; the row may name a printer that no longer exists.
            'printer' => $job->getPrinter(),
            'status' => $job->getStatus(),
            'displayStatus' => $inFlight ? self::PRINTING : $job->getStatus(),
            'attempts' => $job->getAttempts(),
            'error' => $job->getError(),
            // `created_at` is nullable in the database although the entity types it non-nullable.
            'createdAt' => $job->hasCreatedAt() ? self::time($job->getCreatedAt(), $now) : null,
            'createdBy' => $job->getCreatedBy(),
            'failedAt' => self::time($job->getFailedAt(), $now),
            'cancelledAt' => self::time($job->getCancelledAt(), $now),
            'cancelledBy' => $job->getCancelledBy(),
            'isRetryable' => $job->isRetryable($now),
            'isInFlight' => $inFlight,
        ];
    }

    /** @return array<string, mixed> the list row plus `xml`, and the last hand-out the drawer's history needs */
    public static function toDetail(PrintJob $job, DateTimeImmutable $now): array
    {
        return self::toArray($job, $now) + [
            'lastAttemptedAt' => self::time($job->getLastAttemptedAt(), $now),
            'xml' => $job->getXml(),
        ];
    }
}
