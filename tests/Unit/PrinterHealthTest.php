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
        $this->assertSame(PrinterHealth::NEVER_SEEN, PrinterHealth::of($this->printer(null, null), $this->now()));
    }

    public function test_a_stale_timestamp_is_not_seen_and_a_fresh_one_is_seen(): void
    {
        $window = PrinterHealth::FRESHNESS_SECONDS;

        $this->assertSame(PrinterHealth::NOT_SEEN, PrinterHealth::of($this->printer($this->ago($window + 1), null), $this->now()));
        $this->assertSame(PrinterHealth::SEEN, PrinterHealth::of($this->printer($this->ago($window - 1), null), $this->now()));
        // Exactly on the window is still within it.
        $this->assertSame(PrinterHealth::SEEN, PrinterHealth::of($this->printer($this->ago($window), null), $this->now()));
    }

    public function test_the_four_states_are_spelled_once_here(): void
    {
        $this->assertSame('seen', PrinterHealth::SEEN);
        $this->assertSame('notSeen', PrinterHealth::NOT_SEEN);
        $this->assertSame('neverSeen', PrinterHealth::NEVER_SEEN);
        $this->assertSame('inactive', PrinterHealth::INACTIVE);
    }

    public function test_a_status_report_alone_that_is_stale_is_not_seen(): void
    {
        // lastPollAt null, lastSeenAt stale: a mutant reading a null poll as contact would say 'seen'.
        $stale = $this->ago(PrinterHealth::FRESHNESS_SECONDS + 1);

        $this->assertSame(PrinterHealth::NOT_SEEN, PrinterHealth::of($this->printer(null, $stale), $this->now()));
        $this->assertSame(PrinterHealth::NOT_SEEN, PrinterHealth::of($this->printer($stale, null), $this->now()));
    }

    public function test_last_contact_is_the_newer_of_the_two_timestamps(): void
    {
        $older = $this->ago(500);
        $newer = $this->ago(20);

        $this->assertNull(PrinterHealth::lastContact($this->printer(null, null)));
        $this->assertEquals($older, PrinterHealth::lastContact($this->printer($older, null)));
        $this->assertEquals($older, PrinterHealth::lastContact($this->printer(null, $older)));
        $this->assertEquals($newer, PrinterHealth::lastContact($this->printer($older, $newer)));
        $this->assertEquals($newer, PrinterHealth::lastContact($this->printer($newer, $older)));
    }

    public function test_sub_second_age_does_not_move_the_freshness_boundary(): void
    {
        $contact = $this->now();
        $printer = $this->printer($contact, null);
        $window = '+' . PrinterHealth::FRESHNESS_SECONDS . ' seconds';

        // The window, not 180: spec 1.1 and 3 both order the owner to replace FRESHNESS_SECONDS with 3x the measured
        // mean poll interval, and a test that spelled the number out would go red on the one action the deploy notes
        // demand. What is asserted is the shape of the boundary - on it is in, a fraction of a second past it is out.
        $this->assertSame(PrinterHealth::SEEN, PrinterHealth::of($printer, $contact->modify($window)));
        $this->assertSame(PrinterHealth::NOT_SEEN, PrinterHealth::of($printer, $contact->modify($window . ' +300 milliseconds')));
    }

    /**
     * Both numbers are settled, so this test is a gate rather than a tripwire.
     *
     * 180 shipped marked provisional, to be replaced by 3x a measured poll interval. The owner cannot run that
     * measurement on the production server, so 180 is now the accepted value and changing it is a decision to make
     * deliberately and record -- which is what this assertion is for.
     *
     * STRANDED_AFTER_SECONDS was never provisional: it is the same 48 hours the migration's SQL hard-codes and the age
     * bound on hand-out, and the two definitions cannot be allowed to drift.
     */
    public function test_the_window_and_the_stranding_age_are_the_documented_values(): void
    {
        $this->assertSame(180, PrinterHealth::FRESHNESS_SECONDS);
        $this->assertSame(48 * 3600, PrinterHealth::STRANDED_AFTER_SECONDS);
    }

    public function test_either_timestamp_alone_counts_as_contact(): void
    {
        $this->assertSame(PrinterHealth::SEEN, PrinterHealth::of($this->printer($this->ago(10), null), $this->now()));
        $this->assertSame(PrinterHealth::SEEN, PrinterHealth::of($this->printer(null, $this->ago(10)), $this->now()));
    }

    public function test_the_newer_of_the_two_timestamps_decides(): void
    {
        $stale = $this->ago(PrinterHealth::FRESHNESS_SECONDS + 600);
        $fresh = $this->ago(10);

        $this->assertSame(PrinterHealth::SEEN, PrinterHealth::of($this->printer($stale, $fresh), $this->now()));
        $this->assertSame(PrinterHealth::SEEN, PrinterHealth::of($this->printer($fresh, $stale), $this->now()));
        $this->assertSame(PrinterHealth::NOT_SEEN, PrinterHealth::of($this->printer($stale, $stale->modify('-1 hour')), $this->now()));
    }

    public function test_an_inactive_printer_is_inactive_whatever_its_timestamps(): void
    {
        // A fresh poll: were inactive not checked first, this would read 'seen'. Never-heard-from, it would read
        // 'neverSeen' - so the two assertions together pin the order of the checks.
        $this->assertSame(PrinterHealth::INACTIVE, PrinterHealth::of($this->printer($this->ago(5), $this->ago(5), false), $this->now()));
        $this->assertSame(PrinterHealth::INACTIVE, PrinterHealth::of($this->printer(null, null, false), $this->now()));
        $this->assertSame(PrinterHealth::INACTIVE, PrinterHealth::of($this->printer($this->ago(86400), null, false), $this->now()));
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

    public function test_a_missing_severity_is_unknown_not_nothing_to_report(): void
    {
        // An absent XML attribute arrives as null. It must not come back as null, which means "all clear".
        $this->assertSame(PrinterHealth::UNKNOWN_SEVERITY, PrinterHealth::worstSeverity(['ERROR', null]));
        $this->assertSame(PrinterHealth::UNKNOWN_SEVERITY, PrinterHealth::worstSeverity([null, 'ERROR']));
        $this->assertSame(PrinterHealth::UNKNOWN_SEVERITY, PrinterHealth::worstSeverity([null]));
        $this->assertNotNull(PrinterHealth::worstSeverity(['INFO', null]));
    }

    public function test_a_non_string_severity_is_unknown_and_never_throws(): void
    {
        $this->assertSame(PrinterHealth::UNKNOWN_SEVERITY, PrinterHealth::worstSeverity(['ERROR', ['ERROR']]));
        $this->assertSame(PrinterHealth::UNKNOWN_SEVERITY, PrinterHealth::worstSeverity([['x'], 'INFO']));
        $this->assertSame(PrinterHealth::UNKNOWN_SEVERITY, PrinterHealth::worstSeverity([7, 'ERROR']));
        $this->assertSame(PrinterHealth::UNKNOWN_SEVERITY, PrinterHealth::worstSeverity([new \stdClass(), 'ERROR']));
    }

    public function test_a_stringable_severity_is_read_as_its_text(): void
    {
        // SimpleXML attributes are objects, not strings.
        $xml = simplexml_load_string('<s severity="WARNING" other="INFO"/>');

        $this->assertSame('WARNING', PrinterHealth::worstSeverity([$xml['other'], $xml['severity']]));
        $this->assertSame('INFO', PrinterHealth::worstSeverity([$xml['other']]));
    }

    public function test_no_severities_have_no_worst(): void
    {
        $this->assertNull(PrinterHealth::worstSeverity([]));
    }

    public function test_a_pending_job_older_than_48_hours_is_stranded(): void
    {
        $this->assertFalse(PrinterHealth::isStranded($this->job(PrintJobStatus::pending, $this->ago(47 * 3600)), $this->now()));
        $this->assertTrue(PrinterHealth::isStranded($this->job(PrintJobStatus::pending, $this->ago(49 * 3600)), $this->now()));
        // One second over is stranded: this is what a window of 48h + 30 min would miss.
        $this->assertTrue(PrinterHealth::isStranded($this->job(PrintJobStatus::pending, $this->ago(48 * 3600 + 1)), $this->now()));
        // The migration selects `created_at < now() - 48h`, strictly: exactly 48 hours is not yet stranded.
        $this->assertFalse(PrinterHealth::isStranded($this->job(PrintJobStatus::pending, $this->ago(48 * 3600)), $this->now()));
    }

    public function test_a_fraction_of_a_second_past_48_hours_is_stranded_as_the_sql_has_it(): void
    {
        // SQL: created_at < now() - 48h, to the microsecond. getTimestamp() would truncate 0.3 s away.
        $created = new DateTimeImmutable('2026-10-27 12:00:00.000000');
        $job = $this->job(PrintJobStatus::pending, $created);

        $this->assertTrue(PrinterHealth::isStranded($job, new DateTimeImmutable('2026-10-29 12:00:00.300000')));
        $this->assertFalse(PrinterHealth::isStranded($job, new DateTimeImmutable('2026-10-29 12:00:00.000000')));
    }

    public function test_a_completed_or_failed_job_is_never_stranded(): void
    {
        $old = $this->ago(500 * 3600);

        $this->assertFalse(PrinterHealth::isStranded($this->job(PrintJobStatus::completed, $old), $this->now()));
        $this->assertFalse(PrinterHealth::isStranded($this->job(PrintJobStatus::failed, $old), $this->now()));
    }

    public function test_a_job_whose_age_is_unknown_is_not_stranded_and_does_not_throw(): void
    {
        // print_jobs.created_at is nullable in the database although the entity types it non-nullable, so Doctrine
        // hydrates such a row with the property uninitialised. /admin/print-jobs publishes isStranded for every
        // pending job ever, so one such row would be a permanent 500 on that page rather than an hour of one.
        $job = new PrintJob();
        $job->setStatus(PrintJobStatus::pending);

        $this->assertFalse($job->hasCreatedAt());
        $this->assertFalse(PrinterHealth::isStranded($job, $this->now()));
    }
}
