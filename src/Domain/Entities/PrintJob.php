<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\PrintJobsRepository;
use Domain\Enums\PrintJobStatus;
use Domain\Services\PrinterHealth;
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
     * failed weeks after it was queued, and `/admin/print-jobs` shows a failure for a week after it FAILED
     * (PrintJobsRepository::findSince). Null on every row that was failed before this column existed — the migration
     * that failed them recorded no time, and a guess written here would be a fiction the window then displays.
     */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'failed_at', nullable: true)]
    private ?DateTimeImmutable $failedAt = null;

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
     * Whether Try again can work on this job: it has failed, and it is young enough for the queue to hand it out.
     * `nextFor()` refuses a job created more than PrinterHealth::STRANDED_AFTER_SECONDS ago and `strandedFor()` re-fails
     * it on the next poll, so re-queueing an older one either does nothing or, if nothing polls, leaves it pending for
     * ever. The bound is `nextFor()`'s own, `createdAt >= now - STRANDED_AFTER_SECONDS`.
     *
     * The status is compared as its VALUE: `getStatus()` returns a string, and a string never equals an enum case, so
     * comparing against `PrintJobStatus::failed` itself would be false for every job and show up only as a missing button.
     * A row with no `created_at` (the column is nullable) is not retryable, since its age cannot be shown to be in bounds.
     */
    public function isRetryable(DateTimeImmutable $now): bool
    {
        return $this->getStatus() === PrintJobStatus::failed->value
            && $this->hasCreatedAt()
            && $this->createdAt >= $now->modify('-' . PrinterHealth::STRANDED_AFTER_SECONDS . ' seconds');
    }
}
