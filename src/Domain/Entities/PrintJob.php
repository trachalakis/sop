<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\PrintJobsRepository;
use Domain\Enums\PrintJobStatus;
use Domain\Services\PrinterHealth;
use Domain\Services\PrintJobRetry;
use DomainException;
use DateTimeImmutable;

#[ORM\Entity(repositoryClass: PrintJobsRepository::class)]
#[ORM\Table(name: 'print_jobs')]
class PrintJob
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'string', name: 'printer')]
    private string $printer;

    #[ORM\Column(type: 'string', enumType: PrintJobStatus::class, name: 'status')]
    private PrintJobStatus $status;

    #[ORM\Column(type: 'string', name: 'xml')]
    private string $xml;

    // Retry bookkeeping (spec 2026-10-29-printer-liveness 1.2), adapted from the ECR jobs.

    /** Incremented each time the job is handed to a device. */
    #[ORM\Column(type: 'integer', name: 'attempts', options: ['default' => 0])]
    private int $attempts = 0;

    /** When the job was last handed out. */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'last_attempted_at', nullable: true)]
    private ?DateTimeImmutable $lastAttemptedAt = null;

    /** The device's own failure text. */
    #[ORM\Column(type: 'string', length: 255, name: 'error', nullable: true)]
    private ?string $error = null;

    /**
     * When this job became `failed`, which is NOT when it was created: a job that sat pending through a long outage is
     * failed weeks after it was queued, and the GraphQL `printJobs` reader (PrintJobsRepository::findSince, which has no
     * consumer left) windows a failure from when it FAILED. The queue page's chips window by their own rules
     * (PrintJobsRepository::findForChip). Null on every row that was failed before this column existed — the migration
     * that failed them recorded no time, and a guess written here would be a fiction the window then displays.
     */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'failed_at', nullable: true)]
    private ?DateTimeImmutable $failedAt = null;

    // The print-queue page (spec 2026-11-02-print-queue-page 1.3). All four are nullable: every row that exists before
    // the migration, and every job a stale client or the iOS app still creates, has none of them.

    /** The human line the queue page shows for this job ("Κουζίνα · Τραπέζι 7 · γύρος 2"), written by the client. */
    #[ORM\Column(type: 'string', length: 255, name: 'title', nullable: true)]
    private ?string $title = null;

    /** Who created the job, taken from the session user server-side and never from a request body. */
    #[ORM\Column(type: 'string', length: 64, name: 'created_by', nullable: true)]
    private ?string $createdBy = null;

    /**
     * When this job was cancelled. Kept even if the device then prints it and `Sdp` flips the status to `completed`:
     * a cancelled-then-printed job is a race the owner needs to be able to see (spec 1.6), so nothing clears this.
     */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'cancelled_at', nullable: true)]
    private ?DateTimeImmutable $cancelledAt = null;

    /** Who cancelled it. */
    #[ORM\Column(type: 'string', length: 64, name: 'cancelled_by', nullable: true)]
    private ?string $cancelledBy = null;

    public function getId()
    {
        return $this->id;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Whether this job knows when it was created. `print_jobs.created_at` is NULLABLE in the database although this
     * property is typed non-nullable, and Doctrine hydrates a NULL into a typed property by leaving it uninitialised
     * rather than by throwing - so `getCreatedAt()` on such a row is an Error, and a caller that cannot afford one
     * asks this first. None exist today; `/admin/print-jobs` now lists every pending job ever, which turns one such
     * row from an hour of 500s into a permanent one.
     */
    public function hasCreatedAt(): bool
    {
        return isset($this->createdAt);
    }

    public function getPrinter(): string
    {
        return $this->printer;
    }
    
    public function getStatus(): string
    {
        return $this->status->value;
    }

    public function getXml(): string
    {
        return $this->xml;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function setPrinter(string $printer): void
    {
        $this->printer = $printer;
    }

    public function setStatus(PrintJobStatus $status): void
    {
        $this->status = $status;
    }

    public function setXml(string $xml): void
    {
        $this->xml = $xml;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function setAttempts(int $attempts): void
    {
        $this->attempts = $attempts;
    }

    public function getLastAttemptedAt(): ?DateTimeImmutable
    {
        return $this->lastAttemptedAt;
    }

    public function setLastAttemptedAt(?DateTimeImmutable $lastAttemptedAt): void
    {
        $this->lastAttemptedAt = $lastAttemptedAt;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): void
    {
        $this->error = $error;
    }

    public function getFailedAt(): ?DateTimeImmutable
    {
        return $this->failedAt;
    }

    /**
     * Fail this job at `$at`: the ONE transition that may set `status = failed`, so `failed_at` cannot be forgotten by
     * a caller that only remembers the status. Passing the failed case to the plain `setStatus()` is therefore
     * something no production code does, and PrintJobFailureStampTest reads the source to keep it that way.
     *
     * The clock is the caller's, not this entity's: the rest of this programme keeps "now" out of the entities and
     * builds it in Europe/Athens at the edge (CLAUDE.md), and a test needs to fail a job at a time it chooses.
     */
    public function markFailed(DateTimeImmutable $at): void
    {
        $this->status = PrintJobStatus::failed;
        $this->failedAt = $at;
    }

    /**
     * Put this job back in the queue: the inverse of `markFailed()`, so the status and everything the retry ceiling
     * rests on move together. A job re-pended with `attempts` still at the ceiling is failed again by the next poll
     * (PrintJobsRepository::exhaustedFor), and one that keeps its `last_attempted_at` is withheld as "in flight"; the
     * failure text and time belong to a failure that no longer stands.
     */
    public function requeue(): void
    {
        $this->status = PrintJobStatus::pending;
        $this->attempts = 0;
        $this->lastAttemptedAt = null;
        $this->error = null;
        $this->failedAt = null;
    }

    /**
     * Whether Try again can work on this job: it has failed, and it is young enough for the queue to hand it out
     * (`isYoungEnoughToQueue()`). Re-queueing an older one either does nothing or, if nothing polls, leaves it pending
     * for ever, because `nextFor()` refuses it and `strandedFor()` re-fails it on the next poll.
     *
     * The status is compared as its VALUE: `getStatus()` returns a string, and a string never equals an enum case, so
     * comparing against `PrintJobStatus::failed` itself would be false for every job and show up only as a missing button.
     */
    public function isRetryable(DateTimeImmutable $now): bool
    {
        return $this->getStatus() === PrintJobStatus::failed->value && $this->isYoungEnoughToQueue($now);
    }

    /**
     * Whether the queue would still hand this job to a device, as far as its AGE goes: it was created no more than
     * PrinterHealth::STRANDED_AFTER_SECONDS ago. `nextFor()` refuses an older job and `strandedFor()` fails it on the
     * next poll, so anything that puts a job (back) in the queue - Retry, and Move onto another printer - must ask this
     * first, or it launders a five-month-old bill onto a healthy printer. The bound is `nextFor()`'s own,
     * `createdAt >= now - STRANDED_AFTER_SECONDS`, and it ignores the status: the caller brings that rule.
     *
     * A row with no `created_at` (the column is nullable) is not young enough, since its age cannot be shown to be in bounds.
     */
    public function isYoungEnoughToQueue(DateTimeImmutable $now): bool
    {
        return $this->hasCreatedAt()
            && $this->createdAt >= $now->modify('-' . PrinterHealth::STRANDED_AFTER_SECONDS . ' seconds');
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): void
    {
        $this->title = $title;
    }

    public function getCreatedBy(): ?string
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?string $createdBy): void
    {
        $this->createdBy = $createdBy;
    }

    public function getCancelledAt(): ?DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function getCancelledBy(): ?string
    {
        return $this->cancelledBy;
    }

    /**
     * Cancel this job: the ONE transition that may set `status = cancelled`, as `markFailed()` is for `failed`, so
     * `cancelled_at` and `cancelled_by` cannot be forgotten by a caller that only remembered the status. The retention
     * prune ages a cancelled row from `cancelled_at`, so a cancelled row without one would never be deleted.
     *
     * A job that has already been printed or cancelled cannot be cancelled: the paper exists, or the work is done, and a
     * second cancel would overwrite who cancelled it and when. The guard is one-way. The reverse race - a device that
     * confirms a job after it was cancelled - is deliberately NOT prevented here: `Sdp` writes `completed` through the
     * plain setter on any `SetResponse success=true` and keeps this stamp, because the paper exists and "cancelled at
     * 21:47, and the device printed it at 21:47" is the diagnosis (spec 1.6).
     *
     * It touches nothing else: the XML, the device's `error` and `attempts` are the evidence of why the job was being
     * cancelled, and a cancel that erased them would leave the owner nothing to be asked about next week. It does not
     * check whether the job is in flight either - that is a rule about the clock, so the caller asks `isInFlight()`.
     *
     * @throws DomainException when the job is already `completed` or `cancelled` (a developer message, never shown)
     */
    public function cancel(string $by, DateTimeImmutable $at): void
    {
        if ($this->status === PrintJobStatus::completed || $this->status === PrintJobStatus::cancelled) {
            throw new DomainException(sprintf('A %s print job cannot be cancelled.', $this->status->value));
        }

        $this->status = PrintJobStatus::cancelled;
        $this->cancelledAt = $at;
        $this->cancelledBy = $by;
    }

    /**
     * Whether a device may be printing this job right now: it is `pending`, it has been handed out at least once, and
     * that hand-out was within the queue's withhold (`PrintJobRetry::IN_FLIGHT_SECONDS`). Nothing may move or cancel it
     * while this holds - the device could be mid-print, and a Move that reset `last_attempted_at` would let a second
     * printer claim what the first is printing, which is a dish cooked twice.
     *
     * The line is the queue's own: `nextFor()` and `claim()` withhold a job unless `last_attempted_at < now - 60 s`, so
     * a hand-out exactly 60 s old is still withheld and is still in flight here. The three conditions are all needed:
     * a `failed` or `completed` job with a recent hand-out is not in flight, and a pending job with no hand-out has
     * nothing in flight however fresh it is.
     */
    public function isInFlight(DateTimeImmutable $now): bool
    {
        return $this->status === PrintJobStatus::pending
            && $this->attempts > 0
            && $this->lastAttemptedAt !== null
            && $this->lastAttemptedAt >= $now->modify('-' . PrintJobRetry::IN_FLIGHT_SECONDS . ' seconds');
    }
}
