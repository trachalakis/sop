<?php

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;
use Domain\Services\PrinterHealth;
use PHPUnit\Framework\TestCase;

/**
 * `requeue()` is the inverse of `markFailed()`, and `isRetryable()` is the rule for when the owner's Try again may be
 * offered (spec 2026-10-30-printers-page 1.7): a failure the queue can still serve, which is one younger than
 * PrinterHealth::STRANDED_AFTER_SECONDS, because `nextFor()` refuses anything older and `strandedFor()` re-fails it on
 * the next poll.
 *
 * `getStatus()` returns a STRING while `setStatus()` takes the enum, so an `isRetryable()` that compared the status to
 * the enum case would be false for every job and the only symptom would be a button that never appears. The 47-hour
 * test is the one that asserts something IS retryable, which is what catches that.
 */
final class PrintJobRequeueTest extends TestCase
{
    private const NOW = '2026-10-30 12:00:00+02:00';

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    /** A job created `$hoursOld` hours before NOW, in the given status. */
    private function job(PrintJobStatus $status, int $hoursOld): PrintJob
    {
        $job = new PrintJob();
        $job->setCreatedAt($this->now()->modify('-' . $hoursOld . ' hours'));
        if ($status === PrintJobStatus::failed) {
            $job->markFailed($this->now());
        } else {
            $job->setStatus($status);
        }

        return $job;
    }

    public function test_requeue_resets_attempts_last_attempted_at_error_and_failed_at(): void
    {
        $job = new PrintJob();
        $job->setCreatedAt($this->now()->modify('-1 hour'));
        $job->setAttempts(5);
        $job->setLastAttemptedAt($this->now()->modify('-10 minutes'));
        $job->setError('device offline');
        $job->markFailed($this->now());

        $job->requeue();

        $this->assertSame('pending', $job->getStatus());
        $this->assertSame(0, $job->getAttempts(), 'or exhaustedFor() fails it again on the next poll');
        $this->assertNull($job->getLastAttemptedAt(), 'or it is still "in flight" and withheld for a minute');
        $this->assertNull($job->getError());
        $this->assertNull($job->getFailedAt(), 'or the pending job carries a failure time and /admin/print-jobs shows it as failed');
    }

    public function test_a_failure_within_the_stranding_bound_is_retryable(): void
    {
        $this->assertTrue($this->job(PrintJobStatus::failed, 47)->isRetryable($this->now()));
    }

    public function test_a_job_exactly_at_the_stranding_bound_is_still_retryable(): void
    {
        // nextFor() asks `createdAt >= now - bound`, so the boundary instant is handed out, not stranded.
        $job = new PrintJob();
        $job->setCreatedAt($this->now()->modify('-' . PrinterHealth::STRANDED_AFTER_SECONDS . ' seconds'));
        $job->markFailed($this->now());

        $this->assertTrue($job->isRetryable($this->now()));
    }

    public function test_a_failure_older_than_the_stranding_bound_is_not(): void
    {
        $this->assertFalse($this->job(PrintJobStatus::failed, 49)->isRetryable($this->now()));
    }

    public function test_a_pending_job_is_not_retryable(): void
    {
        $this->assertFalse($this->job(PrintJobStatus::pending, 1)->isRetryable($this->now()));
    }

    public function test_a_completed_job_is_not_retryable(): void
    {
        $this->assertFalse($this->job(PrintJobStatus::completed, 1)->isRetryable($this->now()));
    }

    public function test_a_failed_job_with_no_created_at_is_not_retryable_rather_than_an_error(): void
    {
        // print_jobs.created_at is nullable, and Doctrine hydrates a NULL into the typed property by leaving it
        // uninitialised, so reading it throws. A row whose age cannot be shown to be in bounds is not offered a retry.
        $job = new PrintJob();
        $job->markFailed($this->now());

        $this->assertFalse($job->isRetryable($this->now()));
    }
}
