<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use Domain\Entities\Printer;
use Domain\Entities\PrintJob;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use ReflectionProperty;
use Tests\Support\DatabaseTestCase;

/**
 * The columns every later printer-liveness task writes to (spec 1.2): the six health columns on `printers` and the
 * three attempt columns on `print_jobs`. A column the entity maps wrongly would be lost on the flush that writes it,
 * so each one is round-tripped through the database: written, the identity map cleared, read back by a fresh query.
 */
final class PrinterHealthColumnsTest extends DatabaseTestCase
{
    /**
     * `Printer` types its properties and leaves them uninitialised until set, and `setHasReceiptPrinter()` assigns a
     * dynamic property rather than `isReceiptPrinter`, so no setter can initialise it. The fixture sets it by
     * reflection, because a flush reads every column and would throw on the uninitialised one.
     */
    private function printer(string $name): Printer
    {
        $printer = new Printer();
        $printer->setName($name);
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        (new ReflectionProperty(Printer::class, 'isReceiptPrinter'))->setValue($printer, false);

        return $printer;
    }

    private function reload(string $class, int $id): object
    {
        $this->em->flush();
        $this->em->clear();
        $found = $this->em->find($class, $id);
        $this->assertNotNull($found);

        return $found;
    }

    public function test_a_printer_round_trips_its_health_columns(): void
    {
        $polled = new DateTimeImmutable('2026-10-29 12:00:05+00:00');
        $seen = new DateTimeImmutable('2026-10-29 12:00:07+00:00');
        $since = new DateTimeImmutable('2026-10-28 08:30:00+00:00');

        $printer = $this->printer('health-round-trip');
        $printer->setLastPollAt($polled);
        $printer->setLastSeenAt($seen);
        $printer->setLastStatus('ERROR');
        $printer->setLastError('Paper out');
        $printer->setPollCount(41);
        $printer->setPollCountingSince($since);
        $this->em->persist($printer);

        $back = $this->reload(Printer::class, $this->flushedId($printer));

        $this->assertEquals($polled, $back->getLastPollAt());
        $this->assertEquals($seen, $back->getLastSeenAt());
        $this->assertSame('ERROR', $back->getLastStatus());
        $this->assertSame('Paper out', $back->getLastError());
        $this->assertSame(41, $back->getPollCount());
        $this->assertEquals($since, $back->getPollCountingSince());
    }

    public function test_a_printer_never_heard_from_reads_back_as_nulls_and_a_zero_count(): void
    {
        $printer = $this->printer('health-never-heard');
        $this->em->persist($printer);

        // "We have never heard from this device" is the common state: nothing was set, and nothing may throw.
        $back = $this->reload(Printer::class, $this->flushedId($printer));

        $this->assertNull($back->getLastPollAt());
        $this->assertNull($back->getLastSeenAt());
        $this->assertNull($back->getLastStatus());
        $this->assertNull($back->getLastError());
        $this->assertSame(0, $back->getPollCount());
        $this->assertNull($back->getPollCountingSince());
    }

    public function test_a_print_job_round_trips_attempts_error_and_the_failed_status(): void
    {
        $attempted = new DateTimeImmutable('2026-10-29 12:01:00+00:00');
        $failed = new DateTimeImmutable('2026-10-29 12:02:00+00:00');

        $job = new PrintJob();
        $job->setCreatedAt(new DateTimeImmutable('2026-10-29 12:00:00+00:00'));
        $job->setPrinter('health-round-trip');
        $job->setXml('<xml/>');
        $job->setAttempts(5);
        $job->setLastAttemptedAt($attempted);
        $job->setError('Paper out');
        $job->markFailed($failed);
        $this->em->persist($job);
        $this->em->flush();

        $back = $this->reload(PrintJob::class, $job->getId());

        $this->assertSame('failed', $back->getStatus());
        $this->assertSame(5, $back->getAttempts());
        $this->assertEquals($attempted, $back->getLastAttemptedAt());
        $this->assertSame('Paper out', $back->getError());
        // The column the failed window on /admin/print-jobs counts from: a job failed weeks after it was created is
        // listed for a week after it FAILED, so a lost write here would hide it at the moment it stopped being
        // recoverable.
        $this->assertEquals($failed, $back->getFailedAt());
    }

    public function test_a_failed_print_job_can_have_no_failure_time(): void
    {
        // The state of the 37 rows the first migration failed: nothing recorded when they were failed and nothing was
        // backfilled, so the column must accept NULL on a failed row rather than the entity insisting on a value.
        $job = new PrintJob();
        $job->setCreatedAt(new DateTimeImmutable('2026-05-14 12:00:00+00:00'));
        $job->setPrinter('health-round-trip');
        $job->setXml('<xml/>');
        $job->setStatus(PrintJobStatus::failed);
        $job->setError('stranded: queued before printer health was recorded');
        $this->em->persist($job);
        $this->em->flush();

        $back = $this->reload(PrintJob::class, $job->getId());

        $this->assertSame('failed', $back->getStatus());
        $this->assertNull($back->getFailedAt());
    }

    public function test_a_job_with_no_created_at_hydrates_without_throwing(): void
    {
        // print_jobs.created_at is nullable in the database although the entity types it non-nullable. Doctrine leaves
        // such a property uninitialised rather than throwing, and this is where that assumption is checked: every
        // guard built on hasCreatedAt() is worthless if hydration itself fails.
        $connection = $this->em->getConnection();
        $connection->executeStatement(
            "INSERT INTO print_jobs (created_at, printer, status, xml) VALUES (NULL, 'health-no-created-at', 'pending', '<xml/>')"
        );
        $id = (int) $connection->fetchOne("SELECT id FROM print_jobs WHERE printer = 'health-no-created-at'");

        $back = $this->reload(PrintJob::class, $id);

        $this->assertFalse($back->hasCreatedAt());
    }

    public function test_a_fresh_print_job_has_no_attempts_no_error_and_no_failure_time(): void
    {
        $job = new PrintJob();
        $job->setCreatedAt(new DateTimeImmutable('2026-10-29 12:00:00+00:00'));
        $job->setPrinter('health-round-trip');
        $job->setXml('<xml/>');
        $job->setStatus(PrintJobStatus::pending);
        $this->em->persist($job);
        $this->em->flush();

        $back = $this->reload(PrintJob::class, $job->getId());

        $this->assertSame('pending', $back->getStatus());
        $this->assertSame(0, $back->getAttempts());
        $this->assertNull($back->getLastAttemptedAt());
        $this->assertNull($back->getError());
        $this->assertNull($back->getFailedAt());
    }

    public function test_poll_counting_since_survives_a_second_poll_untouched(): void
    {
        $first = new DateTimeImmutable('2026-10-28 08:30:00+00:00');

        $printer = $this->printer('health-counting-since');
        $printer->setPollCount(1);
        $printer->setPollCountingSince($first);
        $this->em->persist($printer);
        $id = $this->flushedId($printer);

        // The measurement in spec 1.1 divides poll_count by the time since poll_counting_since. The column is set on
        // the first poll and never again, so a second poll writes the count and leaves the start of counting alone.
        $second = $this->em->find(Printer::class, $id);
        $second->setPollCount($second->getPollCount() + 1);
        $this->em->flush();

        $back = $this->reload(Printer::class, $id);

        $this->assertSame(2, $back->getPollCount());
        $this->assertEquals($first, $back->getPollCountingSince());
    }

    public function test_the_database_refuses_two_printers_with_one_name(): void
    {
        $this->em->persist($this->printer('health-duplicate'));
        $this->em->flush();

        // The queue is addressed by the printer's name, so a second printer of that name would make every job for it
        // ambiguous. A savepoint keeps the refusal from poisoning the test's own transaction.
        $connection = $this->em->getConnection();
        $connection->executeStatement('SAVEPOINT duplicate_name');
        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        try {
            $connection->executeStatement(
                "INSERT INTO printers (name, printer_address, printer_type) VALUES ('health-duplicate', 'x', 'server_direct_print')"
            );
        } finally {
            $connection->executeStatement('ROLLBACK TO SAVEPOINT duplicate_name');
        }
    }

    public function test_printer_type_can_no_longer_be_null(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('SAVEPOINT null_type');
        $this->expectException(\Doctrine\DBAL\Exception\NotNullConstraintViolationException::class);
        try {
            $connection->executeStatement(
                "INSERT INTO printers (name, printer_address, printer_type) VALUES ('health-null-type', 'x', NULL)"
            );
        } finally {
            $connection->executeStatement('ROLLBACK TO SAVEPOINT null_type');
        }
    }

    private function flushedId(Printer $printer): int
    {
        $this->em->flush();

        return $printer->getId();
    }
}
