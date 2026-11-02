<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use Domain\Services\PrintJobRetention;
use Domain\Services\PrintJobRetry;
use DomainException;
use Tests\Support\DatabaseTestCase;

/**
 * The print-queue page's foundation (spec 2026-11-02-print-queue-page 1.2, 1.3, 1.6, 1.7): the `cancelled` transition,
 * the in-flight predicate, and the retention prune. Everything runs inside DatabaseTestCase's rolled-back transaction;
 * the install's own jobs (37 failed, 1 pending at the time of writing) are read by nothing here and survive every prune
 * by rule, and the printers are `label-` names no real printer has.
 */
final class PrintJobLifecycleTest extends DatabaseTestCase
{
    private ?DateTimeImmutable $frozen = null;

    /**
     * One instant per test. The retention boundary is "older than exactly 7 days", and a fixture built from a clock that
     * has ticked since the `$now` handed to prune() would sit a few microseconds on the safe side of the line it claims
     * to be on, so no `<` against `<=` mistake could ever show.
     */
    private function now(): DateTimeImmutable
    {
        return $this->frozen ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Athens'));
    }

    private function at(string $modify): DateTimeImmutable
    {
        return $this->now()->modify($modify);
    }

    private function printer(): Printer
    {
        $printer = new Printer();
        $printer->setName('label-' . bin2hex(random_bytes(4)));
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsReceiptPrinter(false);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    /** A persisted job; the caller adds whatever makes it the row under test and flushes. */
    private function job(
        Printer $printer,
        PrintJobStatus $status = PrintJobStatus::pending,
        string $createdAt = '-1 hour',
        int $attempts = 0,
        ?string $lastAttemptedAt = null,
        ?string $error = null,
    ): PrintJob {
        $job = new PrintJob();
        $job->setPrinter($printer->getName());
        $job->setXml('<epos-print/>');
        $job->setStatus($status);
        $job->setCreatedAt($this->at($createdAt));
        $job->setAttempts($attempts);
        $job->setLastAttemptedAt($lastAttemptedAt === null ? null : $this->at($lastAttemptedAt));
        $job->setError($error);
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /** Re-read the row from the database, not from the identity map. */
    private function reload(PrintJob $job): PrintJob
    {
        $id = $job->getId();
        $this->em->clear();
        $fresh = $this->em->find(PrintJob::class, $id);
        $this->assertNotNull($fresh);

        return $fresh;
    }

    /** @param list<PrintJob> $jobs @return list<int> the ids that still exist */
    private function surviving(array $jobs): array
    {
        $ids = array_map(static fn (PrintJob $j) => $j->getId(), $jobs);
        $found = $this->em->getConnection()->fetchFirstColumn(
            'SELECT id FROM print_jobs WHERE id IN (' . implode(',', $ids) . ') ORDER BY id'
        );

        return array_map('intval', $found);
    }

    public function test_cancel_sets_status_at_and_by_together_and_only_once(): void
    {
        $printer = $this->printer();
        $at = $this->at('-5 minutes');

        // Both states the page offers Cancel for.
        foreach ([PrintJobStatus::pending, PrintJobStatus::failed] as $from) {
            $job = $this->job($printer, $from);
            $this->assertNull($job->getCancelledAt());
            $this->assertNull($job->getCancelledBy());

            $job->cancel('alice', $at);
            $this->em->flush();

            $job = $this->reload($job);
            $this->assertSame('cancelled', $job->getStatus());
            $this->assertSame('alice', $job->getCancelledBy());
            $this->assertEquals($at->getTimestamp(), $job->getCancelledAt()->getTimestamp());
        }

        // A second cancel would rewrite who cancelled it and when.
        try {
            $job->cancel('bob', $this->now());
            $this->fail('cancelling a cancelled job must throw');
        } catch (DomainException) {
            $this->assertSame('alice', $job->getCancelledBy());
            $this->assertEquals($at->getTimestamp(), $job->getCancelledAt()->getTimestamp());
        }

        // The paper exists: a completed job cannot be cancelled either, and nothing is stamped.
        $done = $this->job($printer, PrintJobStatus::completed);
        try {
            $done->cancel('bob', $this->now());
            $this->fail('cancelling a completed job must throw');
        } catch (DomainException) {
            $this->assertSame('completed', $done->getStatus());
            $this->assertNull($done->getCancelledAt());
            $this->assertNull($done->getCancelledBy());
        }
    }

    public function test_cancel_keeps_xml_error_and_attempts(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, PrintJobStatus::pending, '-2 hours', 3, '-90 minutes', 'paper out');
        $job->markFailed($this->at('-80 minutes'));
        $this->em->flush();

        $job->cancel('alice', $this->now());
        $this->em->flush();

        $job = $this->reload($job);
        $this->assertSame('cancelled', $job->getStatus());
        $this->assertSame('<epos-print/>', $job->getXml());
        $this->assertSame('paper out', $job->getError());
        $this->assertSame(3, $job->getAttempts());
        $this->assertNotNull($job->getLastAttemptedAt());
        $this->assertNotNull($job->getFailedAt());
    }

    public function test_a_late_device_success_still_wins_and_keeps_the_cancellation(): void
    {
        // Sdp writes `completed` through the plain setter on any SetResponse success=true (spec 1.6): cancel() must not
        // stand in its way, and the cancellation stays on the row as the history of the race.
        $printer = $this->printer();
        $job = $this->job($printer);
        $cancelledAt = $this->at('-30 seconds');
        $job->cancel('alice', $cancelledAt);
        $this->em->flush();

        $job->setStatus(PrintJobStatus::completed);
        $this->em->flush();

        $job = $this->reload($job);
        $this->assertSame('completed', $job->getStatus());
        $this->assertSame('alice', $job->getCancelledBy());
        $this->assertEquals($cancelledAt->getTimestamp(), $job->getCancelledAt()->getTimestamp());
    }

    public function test_the_new_columns_round_trip_and_default_to_null(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer);
        $job = $this->reload($job);
        $this->assertNull($job->getTitle());
        $this->assertNull($job->getCreatedBy());

        $job->setTitle('Κουζίνα · Τραπέζι 7 · γύρος 2');
        $job->setCreatedBy('alice');
        $this->em->flush();

        $job = $this->reload($job);
        $this->assertSame('Κουζίνα · Τραπέζι 7 · γύρος 2', $job->getTitle());
        $this->assertSame('alice', $job->getCreatedBy());
    }

    public function test_in_flight_is_pending_with_a_recent_handout(): void
    {
        $printer = $this->printer();
        $now = $this->now();
        $line = PrintJobRetry::IN_FLIGHT_SECONDS;

        // Both sides of the line, and the line itself: the queue withholds a job unless its hand-out is OLDER than the
        // cutoff, so a hand-out exactly 60 s old is still in flight.
        $this->assertTrue($this->inFlightAt($printer, $now, $line - 1), 'one second inside the line');
        $this->assertTrue($this->inFlightAt($printer, $now, $line), 'exactly on the line is still withheld');
        $this->assertFalse($this->inFlightAt($printer, $now, $line + 1), 'one second past the line');

        // Not pending: a recent hand-out does not make a failed, completed or cancelled job in flight.
        foreach ([PrintJobStatus::failed, PrintJobStatus::completed, PrintJobStatus::cancelled] as $status) {
            $job = $this->job($printer, $status, '-1 hour', 1, '-5 seconds');
            $this->assertFalse($job->isInFlight($now), $status->value . ' is never in flight');
        }

        // Never handed out: pending with a fresh last_attempted_at but no attempts is not in flight.
        $this->assertFalse($this->job($printer, PrintJobStatus::pending, '-1 hour', 0, '-5 seconds')->isInFlight($now));
        // And a pending job with attempts but no recorded hand-out time is not either.
        $this->assertFalse($this->job($printer, PrintJobStatus::pending, '-1 hour', 2, null)->isInFlight($now));
    }

    private function inFlightAt(Printer $printer, DateTimeImmutable $now, int $secondsAgo): bool
    {
        $job = $this->job($printer, PrintJobStatus::pending, '-1 hour', 1);
        $job->setLastAttemptedAt($now->modify('-' . $secondsAgo . ' seconds'));

        return $job->isInFlight($now);
    }

    public function test_prune_deletes_only_old_completed_and_cancelled(): void
    {
        $printer = $this->printer();
        $retention = $this->container->get(PrintJobRetention::class);
        $now = $this->now();
        // Clear anything the install itself has aged out, so the count below is only this test's rows.
        $retention->prune($now);

        $survive = [];
        $go = [];

        // pending and failed survive any age, including with an old cancellation stamp left on them (cancel, then put
        // back in the queue / failed again: both are reachable from the legacy form and from Retry).
        $survive['pending, 30 days old'] = $this->job($printer, PrintJobStatus::pending, '-30 days', 1, '-30 days');
        $failed = $this->job($printer, PrintJobStatus::pending, '-30 days', 1, '-30 days');
        $failed->markFailed($this->at('-30 days'));
        $survive['failed, 30 days old'] = $failed;
        $requeued = $this->job($printer, PrintJobStatus::pending, '-30 days');
        $requeued->cancel('alice', $this->at('-30 days'));
        $requeued->requeue();
        $survive['pending carrying an old cancellation'] = $requeued;
        $failedAgain = $this->job($printer, PrintJobStatus::pending, '-30 days');
        $failedAgain->cancel('alice', $this->at('-30 days'));
        $failedAgain->markFailed($this->at('-30 days'));
        $survive['failed carrying an old cancellation'] = $failedAgain;

        // completed: an hour inside the line survives, an hour past it goes, and exactly 7 days is not "older than 7
        // days". The rows an hour either side are what pin the 7 itself: at 6 or 8 days the row would sit ON the line.
        $survive['completed 6 days 23 hours'] = $this->job($printer, PrintJobStatus::completed, '-6 days -23 hours');
        $go['completed 7 days 1 hour'] = $this->job($printer, PrintJobStatus::completed, '-7 days -1 hour');
        $survive['completed exactly 7 days'] = $this->job($printer, PrintJobStatus::completed, '-7 days');

        // cancelled: the same line, by cancelled_at.
        foreach (['-6 days -23 hours' => 'cancelled 6 days 23 hours', '-7 days' => 'cancelled exactly 7 days'] as $when => $label) {
            $job = $this->job($printer);
            $job->cancel('alice', $this->at($when));
            $survive[$label] = $job;
        }
        $job = $this->job($printer);
        $job->cancel('alice', $this->at('-7 days -1 hour'));
        $go['cancelled 7 days 1 hour'] = $job;

        // The two age columns differ, and each fixture sits on opposite sides of the line for the two answers. Completed
        // ages from its last hand-out (created long ago, printed recently: survives; created recently, last hand-out
        // long ago: goes); cancelled ages from cancelled_at and ignores both of those.
        $survive['completed created 10 d ago, printed 2 d ago'] = $this->job($printer, PrintJobStatus::completed, '-10 days', 1, '-2 days');
        $go['completed created 2 d ago, last handed out 10 d ago'] = $this->job($printer, PrintJobStatus::completed, '-2 days', 1, '-10 days');
        $job = $this->job($printer, PrintJobStatus::pending, '-10 days', 1, '-10 days');
        $job->cancel('alice', $this->at('-1 day'));
        $survive['cancelled 1 d ago, created and handed out 10 d ago'] = $job;
        $job = $this->job($printer, PrintJobStatus::pending, '-1 day', 1, '-1 day');
        $job->cancel('alice', $this->at('-10 days'));
        $go['cancelled 10 d ago, created and handed out 1 d ago'] = $job;

        // A cancelled job the device then printed is `completed` and ages as completed, whatever its cancellation says.
        $hybrid = $this->job($printer, PrintJobStatus::pending, '-1 day', 1, '-1 day');
        $hybrid->cancel('alice', $this->at('-10 days'));
        $hybrid->setStatus(PrintJobStatus::completed);
        $survive['printed after being cancelled'] = $hybrid;

        $this->em->flush();

        $deleted = $retention->prune($now);

        $this->assertSame(count($go), $deleted, 'prune returns the rows it deleted');
        $alive = $this->surviving(array_merge(array_values($survive), array_values($go)));
        foreach ($survive as $label => $job) {
            $this->assertContains($job->getId(), $alive, "must survive: $label");
        }
        foreach ($go as $label => $job) {
            $this->assertNotContains($job->getId(), $alive, "must be deleted: $label");
        }
    }

    public function test_prune_ages_completed_from_last_attempt_not_creation(): void
    {
        $printer = $this->printer();
        $retention = $this->container->get(PrintJobRetention::class);
        $retention->prune($this->now());

        $job = $this->job($printer, PrintJobStatus::completed, '-10 days', 1, '-2 days');

        $this->assertSame(0, $retention->prune($this->now()));
        $this->assertSame([$job->getId()], $this->surviving([$job]));
    }

    public function test_prune_joins_the_callers_transaction(): void
    {
        // The retention rides inside a write's transaction: if that write rolls back, so does the prune.
        $printer = $this->printer();
        $retention = $this->container->get(PrintJobRetention::class);
        $retention->prune($this->now());
        $old = $this->job($printer, PrintJobStatus::completed, '-9 days');

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $this->assertSame(1, $retention->prune($this->now()));
        $connection->rollBack();

        $this->assertSame([$old->getId()], $this->surviving([$old]));
    }

    public function test_nothing_in_production_cancels_a_job_without_stamping_it(): void
    {
        // Same tripwire as PrintJobFailureStampTest, for the cancelled case: setStatus(cancelled) sets no cancelled_at,
        // and the prune would never delete such a row.
        $offenders = [];
        $source = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'));
        foreach ($source as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if (preg_match(
                '/setStatus\(\s*\\\\?(?:Domain\\\\Enums\\\\)?PrintJobStatus::cancelled/',
                (string) file_get_contents($file->getPathname())
            ) === 1) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'use PrintJob::cancel($by, $now), which sets cancelled_at and cancelled_by too');
    }
}
