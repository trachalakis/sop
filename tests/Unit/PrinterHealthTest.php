<?php

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrintJobStatus;
use Domain\Services\PrinterHealth;
use PHPUnit\Framework\TestCase;

/**
 * Pure unit: nothing here touches the database. `Printer`'s properties are typed and uninitialised until set, so each
 * fixture sets exactly what `PrinterHealth::of()` reads (isActive and the two timestamps) and nothing else.
 */
final class PrinterHealthTest extends TestCase
{
    private const NOW = '2026-10-29 12:00:00';

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    private function ago(int $seconds): DateTimeImmutable
    {
        return $this->now()->modify("-{$seconds} seconds");
    }

    private function printer(?DateTimeImmutable $polledAt, ?DateTimeImmutable $seenAt, bool $active = true): Printer
    {
        $printer = new Printer();
        $printer->setIsActive($active);
        $printer->setLastPollAt($polledAt);
        $printer->setLastSeenAt($seenAt);

        return $printer;
    }

    private function job(PrintJobStatus $status, DateTimeImmutable $createdAt): PrintJob
    {
        $job = new PrintJob();
        $job->setStatus($status);
        $job->setCreatedAt($createdAt);

        return $job;
    }

    public function test_a_printer_that_has_never_been_heard_from_is_never_seen(): void
    {
        $this->assertSame('neverSeen', PrinterHealth::of($this->printer(null, null), $this->now()));
    }

    public function test_a_stale_timestamp_is_not_seen_and_a_fresh_one_is_seen(): void
    {
        $window = PrinterHealth::FRESHNESS_SECONDS;

        $this->assertSame('notSeen', PrinterHealth::of($this->printer($this->ago($window + 1), null), $this->now()));
        $this->assertSame('seen', PrinterHealth::of($this->printer($this->ago($window - 1), null), $this->now()));
        // Exactly on the window is still within it.
        $this->assertSame('seen', PrinterHealth::of($this->printer($this->ago($window), null), $this->now()));
    }

    public function test_the_window_is_the_documented_provisional_180_seconds(): void
    {
        $this->assertSame(180, PrinterHealth::FRESHNESS_SECONDS);
        $this->assertSame(48 * 3600, PrinterHealth::STRANDED_AFTER_SECONDS);
    }

    public function test_either_timestamp_alone_counts_as_contact(): void
    {
        $this->assertSame('seen', PrinterHealth::of($this->printer($this->ago(10), null), $this->now()));
        $this->assertSame('seen', PrinterHealth::of($this->printer(null, $this->ago(10)), $this->now()));
    }

    public function test_the_newer_of_the_two_timestamps_decides(): void
    {
        $stale = $this->ago(PrinterHealth::FRESHNESS_SECONDS + 600);
        $fresh = $this->ago(10);

        $this->assertSame('seen', PrinterHealth::of($this->printer($stale, $fresh), $this->now()));
        $this->assertSame('seen', PrinterHealth::of($this->printer($fresh, $stale), $this->now()));
        $this->assertSame('notSeen', PrinterHealth::of($this->printer($stale, $stale->modify('-1 hour')), $this->now()));
    }

    public function test_an_inactive_printer_is_inactive_whatever_its_timestamps(): void
    {
        // A fresh poll: were inactive not checked first, this would read 'seen'. Never-heard-from, it would read
        // 'neverSeen' - so the two assertions together pin the order of the checks.
        $this->assertSame('inactive', PrinterHealth::of($this->printer($this->ago(5), $this->ago(5), false), $this->now()));
        $this->assertSame('inactive', PrinterHealth::of($this->printer(null, null, false), $this->now()));
        $this->assertSame('inactive', PrinterHealth::of($this->printer($this->ago(86400), null, false), $this->now()));
    }

    public function test_the_worst_severity_wins_in_either_order(): void
    {
        $this->assertSame('ERROR', PrinterHealth::worstSeverity(['INFO', 'ERROR']));
        $this->assertSame('ERROR', PrinterHealth::worstSeverity(['ERROR', 'INFO']));
        $this->assertSame('WARNING', PrinterHealth::worstSeverity(['INFO', 'WARNING', 'INFO']));
        $this->assertSame('ERROR', PrinterHealth::worstSeverity(['WARNING', 'ERROR', 'WARNING']));
        $this->assertSame('INFO', PrinterHealth::worstSeverity(['INFO', 'INFO']));
    }

    public function test_an_unrecognised_severity_is_worse_than_error(): void
    {
        $this->assertSame('KABOOM', PrinterHealth::worstSeverity(['ERROR', 'KABOOM']));
        $this->assertSame('KABOOM', PrinterHealth::worstSeverity(['KABOOM', 'ERROR']));
    }

    public function test_no_severities_have_no_worst(): void
    {
        $this->assertNull(PrinterHealth::worstSeverity([]));
    }

    public function test_a_pending_job_older_than_48_hours_is_stranded(): void
    {
        $this->assertFalse(PrinterHealth::isStranded($this->job(PrintJobStatus::pending, $this->ago(47 * 3600)), $this->now()));
        $this->assertTrue(PrinterHealth::isStranded($this->job(PrintJobStatus::pending, $this->ago(49 * 3600)), $this->now()));
        // The migration selects `created_at < now() - 48h`, strictly: exactly 48 hours is not yet stranded.
        $this->assertFalse(PrinterHealth::isStranded($this->job(PrintJobStatus::pending, $this->ago(48 * 3600)), $this->now()));
    }

    public function test_a_completed_or_failed_job_is_never_stranded(): void
    {
        $old = $this->ago(500 * 3600);

        $this->assertFalse(PrinterHealth::isStranded($this->job(PrintJobStatus::completed, $old), $this->now()));
        $this->assertFalse(PrinterHealth::isStranded($this->job(PrintJobStatus::failed, $old), $this->now()));
    }
}
