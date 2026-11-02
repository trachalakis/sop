<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\PrintQueue\GetJob;
use Application\Actions\Admin\Api\PrintQueue\ListJobs;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use Tests\Support\ApiTestCase;

/**
 * `GET /admin/api/print-jobs?chip=` and `GET /admin/api/print-jobs/{id}` (spec 2026-11-02-print-queue-page 1.5, 1.8,
 * 1.9).
 *
 * The install's own `print_jobs` rows (37 failed, 1 pending) are the owner's data. These tests read them and never
 * touch them, and never depend on their content beyond what the windows table says: every assertion about a list is
 * made over the ids THIS test seeded, and every assertion about a count is a difference from a baseline read before
 * seeding. Everything is seeded inside DatabaseTestCase's rolled-back transaction, printers as `label-<8 hex>`.
 *
 * Every instant a test asserts on is captured in a variable and never recomputed after the endpoint has run.
 */
final class PrintQueueApiTest extends ApiTestCase
{
    // ---------------------------------------------------------------- fixtures

    private function now(string $modify = 'now'): DateTimeImmutable
    {
        return new DateTimeImmutable($modify, new DateTimeZone('Europe/Athens'));
    }

    private function printer(bool $active = true, ?string $lastPollAt = null): Printer
    {
        $printer = new Printer();
        $printer->setName('label-' . bin2hex(random_bytes(4)));
        $printer->setIsActive($active);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter(false);
        $printer->setIsReceiptPrinter(false);
        $printer->setLastPollAt($lastPollAt === null ? null : $this->now($lastPollAt));
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    /**
     * A job on `$printerName` (a NAME: `print_jobs.printer` has no foreign key).
     *
     * A `failed` status is written through `markFailed()` unless `$failedAt` is the string 'never', which leaves the
     * stamp NULL exactly as the 37 backlog rows have it -- the one shape the failed window must not lose.
     */
    private function job(
        string $printerName,
        PrintJobStatus $status,
        DateTimeImmutable|string $createdAt = 'now',
        ?DateTimeImmutable $lastAttemptedAt = null,
        int $attempts = 0,
        ?string $failedAt = null,
    ): PrintJob {
        $job = new PrintJob();
        $job->setPrinter($printerName);
        $job->setXml('<epos-print>' . bin2hex(random_bytes(3)) . '</epos-print>');
        $job->setCreatedAt(is_string($createdAt) ? $this->now($createdAt) : $createdAt);
        $job->setAttempts($attempts);
        $job->setLastAttemptedAt($lastAttemptedAt);
        if ($status === PrintJobStatus::failed && $failedAt !== 'never') {
            $job->markFailed($this->now($failedAt ?? 'now'));
        } else {
            $job->setStatus($status);
        }
        if ($status === PrintJobStatus::cancelled) {
            $job->setStatus(PrintJobStatus::pending);
            $job->cancel('someone', $this->now());
        }
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    // ---------------------------------------------------------------- the endpoint

    /** The whole payload for a chip, over entities hydrated from the database. */
    private function payload(?string $chipQuery = null): array
    {
        $this->em->clear();
        $path = '/admin/api/print-jobs' . ($chipQuery === null ? '' : '?' . $chipQuery);
        $response = $this->call(ListJobs::class, 'GET', $path);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));

        return $this->json($response);
    }

    /**
     * The ids of `$mine` that a chip lists, in the order it lists them.
     *
     * @param PrintJob[] $mine
     * @return int[]
     */
    private function listed(string $chip, array $mine): array
    {
        $ids = array_map(fn (PrintJob $j) => $j->getId(), $mine);
        $listed = array_column($this->payload('chip=' . $chip)['jobs'], 'id');

        return array_values(array_filter($listed, fn ($id) => in_array($id, $ids, true)));
    }

    private function ids(PrintJob ...$jobs): array
    {
        return array_map(fn (PrintJob $j) => $j->getId(), $jobs);
    }

    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    // ---------------------------------------------------------------- the windows

    /**
     * Every chip gets a row ONLY it lists, so a window that widened or narrowed shows up as a row in the wrong place.
     * The printed window is checked an hour either side of 24 h. The failed row has no `failed_at`, like the 37.
     */
    public function test_the_chip_windows_are_the_specs_table(): void
    {
        $before = $this->payload()['counts'];
        $printer = $this->printer();
        $name = $printer->getName();

        $pending = $this->job($name, PrintJobStatus::pending, '-10 days');
        $failedBacklog = $this->job($name, PrintJobStatus::failed, '-100 days', failedAt: 'never');
        $failedRecent = $this->job($name, PrintJobStatus::failed, '-2 hours');
        // The clock is COALESCE(last_attempted_at, created_at). The two NULL rows are the fallback arm (an hour either
        // side of 24 h); the rest are attempted, and their created_at is far outside the window or the wrong side of it.
        $printedIn = $this->job($name, PrintJobStatus::completed, '-23 hours');
        $printedOut = $this->job($name, PrintJobStatus::completed, '-25 hours');
        $printedOld = $this->job($name, PrintJobStatus::completed, '-5 days');
        $retriedYesterday = $this->job($name, PrintJobStatus::completed, '-30 hours', $this->now('-1 hour'), attempts: 1);
        $attemptedIn = $this->job($name, PrintJobStatus::completed, '-3 days', $this->now('-23 hours'), attempts: 1);
        $attemptedOut = $this->job($name, PrintJobStatus::completed, '-3 days', $this->now('-25 hours'), attempts: 1);
        $cancelled = $this->job($name, PrintJobStatus::cancelled, '-6 days');
        $mine = [$pending, $failedBacklog, $failedRecent, $printedIn, $printedOut, $printedOld, $retriedYesterday, $attemptedIn, $attemptedOut, $cancelled];

        $this->assertSame($this->ids($pending), $this->listed('pending', $mine), 'pending: every pending row, any age');
        $this->assertSame(
            $this->sorted($this->ids($failedBacklog, $failedRecent)),
            $this->sorted($this->listed('failed', $mine)),
            'failed: the NULL-failed_at backlog row is in it, whatever its age'
        );
        $this->assertSame(
            $this->sorted($this->ids($printedIn, $retriedYesterday, $attemptedIn)),
            $this->sorted($this->listed('printed', $mine)),
            'printed: COALESCE(last_attempted_at, created_at) within 24 h, an hour inside and not an hour outside, on both arms; '
            . 'a job created 30 h ago and printed an hour ago is on it'
        );
        $this->assertSame($this->ids($cancelled), $this->listed('cancelled', $mine));
        $this->assertSame(
            $this->sorted($this->ids($pending, $failedBacklog, $failedRecent, $printedIn, $retriedYesterday, $attemptedIn, $cancelled)),
            $this->sorted($this->listed('all', $mine)),
            'all: the union of the four, and not a completed row past the printed window'
        );

        // The counts are the same four sets, whichever chip is being viewed (they feed one chip bar).
        $expected = [
            'pending' => $before['pending'] + 1,
            'failed' => $before['failed'] + 2,
            'printed' => $before['printed'] + 3,
            'cancelled' => $before['cancelled'] + 1,
            'all' => $before['all'] + 7,
            // Every completed row in the table, past the Printed window too: the six of mine, not the three on the chip.
            'completedInTable' => $before['completedInTable'] + 6,
        ];
        foreach (['pending', 'failed', 'printed', 'cancelled', 'all'] as $chip) {
            $this->assertSame($expected, $this->payload('chip=' . $chip)['counts'], 'counts under ?chip=' . $chip);
        }
        $this->assertSame($expected, $this->payload()['counts'], 'counts under no chip');
    }

    public function test_an_unknown_chip_is_the_default_not_an_error(): void
    {
        $printer = $this->printer();
        $pending = $this->job($printer->getName(), PrintJobStatus::pending);
        $failed = $this->job($printer->getName(), PrintJobStatus::failed);
        $mine = [$pending, $failed];

        foreach (['chip=bogus', 'chip=', 'chip[]=failed', 'chip=ALL', null] as $query) {
            $ids = array_values(array_filter(
                array_column($this->payload($query)['jobs'], 'id'),
                fn ($id) => in_array($id, $this->ids(...$mine), true)
            ));
            $this->assertSame($this->ids($pending), $ids, 'query ' . var_export($query, true) . ' opens on pending');
        }
    }

    public function test_the_list_is_newest_first_with_the_id_as_the_tie_break(): void
    {
        $printer = $this->printer();
        $name = $printer->getName();
        $tied = $this->now('-5 hours');

        // Creation order and id order DISAGREE: the lowest id is the oldest-but-one, the highest id the newest-but-one.
        $middle = $this->job($name, PrintJobStatus::pending, '-3 hours');
        $newest = $this->job($name, PrintJobStatus::pending, '-1 hour');
        $older = $this->job($name, PrintJobStatus::pending, '-4 hours');
        // Two rows created in the same instant: the higher id comes first.
        $tieLow = $this->job($name, PrintJobStatus::pending, $tied);
        $tieHigh = $this->job($name, PrintJobStatus::pending, $tied);
        $this->assertLessThan($newest->getId(), $middle->getId());
        $this->assertGreaterThan($middle->getId(), $older->getId());

        $this->assertSame(
            $this->ids($newest, $middle, $older, $tieHigh, $tieLow),
            $this->listed('pending', [$middle, $newest, $older, $tieLow, $tieHigh])
        );
    }

    // ---------------------------------------------------------------- the row

    /** Claim 1, both sides of the 60 s line, and the three conditions that make a job "in flight". */
    public function test_a_pending_job_inside_the_withhold_displays_printing(): void
    {
        $printer = $this->printer();
        $name = $printer->getName();

        $inside = $this->job($name, PrintJobStatus::pending, '-5 minutes', $this->now('-30 seconds'), attempts: 1);
        $outside = $this->job($name, PrintJobStatus::pending, '-5 minutes', $this->now('-90 seconds'), attempts: 1);
        $neverHanded = $this->job($name, PrintJobStatus::pending, '-5 minutes');
        // A failed job with a fresh hand-out is not printing: only `pending` can be.
        $failedFresh = $this->job($name, PrintJobStatus::failed, '-5 minutes', $this->now('-30 seconds'), attempts: 5);

        $rows = array_column($this->payload('chip=all')['jobs'], null, 'id');

        $this->assertSame('printing', $rows[$inside->getId()]['displayStatus']);
        $this->assertTrue($rows[$inside->getId()]['isInFlight']);
        $this->assertSame('pending', $rows[$inside->getId()]['status'], 'printing is derived, never the stored status');

        $this->assertSame('pending', $rows[$outside->getId()]['displayStatus']);
        $this->assertFalse($rows[$outside->getId()]['isInFlight']);

        $this->assertSame('pending', $rows[$neverHanded->getId()]['displayStatus']);
        $this->assertFalse($rows[$neverHanded->getId()]['isInFlight']);

        $this->assertSame('failed', $rows[$failedFresh->getId()]['displayStatus']);
        $this->assertFalse($rows[$failedFresh->getId()]['isInFlight']);
    }

    public function test_a_row_carries_exactly_the_published_fields(): void
    {
        // In UTC, so the published time is a claim about the zone conversion and not about a session that agrees.
        $this->em->getConnection()->executeStatement("SET LOCAL TIME ZONE 'UTC'");
        $printer = $this->printer();
        $created = $this->now('-3 hours');
        $job = $this->job($printer->getName(), PrintJobStatus::failed, $created, attempts: 5, failedAt: '-1 hour');
        $job->setTitle('Κουζίνα · Τραπέζι 7');
        $job->setCreatedBy('maria');
        $job->setError('out of paper');
        $this->em->flush();
        $stale = $this->job($printer->getName(), PrintJobStatus::failed, '-5 days', attempts: 5);

        $rows = array_column($this->payload('chip=failed')['jobs'], null, 'id');
        $row = $rows[$job->getId()];

        $this->assertSame(
            ['attempts', 'cancelledAt', 'cancelledBy', 'createdAt', 'createdBy', 'displayStatus', 'error', 'failedAt', 'id',
                'isInFlight', 'isRetryable', 'printer', 'status', 'title'],
            (function () use ($row) { $keys = array_keys($row); sort($keys); return $keys; })()
        );
        $this->assertSame($created->format(DATE_ATOM), $row['createdAt']);
        $this->assertSame('Κουζίνα · Τραπέζι 7', $row['title']);
        $this->assertSame('maria', $row['createdBy']);
        $this->assertSame('out of paper', $row['error']);
        $this->assertSame(5, $row['attempts']);
        $this->assertNotNull($row['failedAt']);
        $this->assertNull($row['cancelledAt']);
        $this->assertTrue($row['isRetryable'], 'a recent failure can be retried');
        $this->assertFalse($rows[$stale->getId()]['isRetryable'], 'a failure older than 48 h cannot');
    }

    public function test_the_payload_has_the_published_shape_and_a_server_clock(): void
    {
        $payload = $this->payload();

        $this->assertSame(['counts', 'jobs', 'printers', 'serverNow'], $this->sortedKeys($payload));
        $this->assertSame(['all', 'cancelled', 'completedInTable', 'failed', 'pending', 'printed'], $this->sortedKeys($payload['counts']));

        $serverNow = DateTimeImmutable::createFromFormat(DATE_ATOM, $payload['serverNow']);
        $this->assertNotFalse($serverNow);
        $this->assertLessThan(10, abs($serverNow->getTimestamp() - time()));
        $this->assertSame($this->now()->format('P'), $serverNow->format('P'), 'built in Europe/Athens');
    }

    private function sortedKeys(array $a): array
    {
        $keys = array_keys($a);
        sort($keys);

        return $keys;
    }

    // ---------------------------------------------------------------- xml

    public function test_the_list_never_carries_xml_and_the_single_read_does(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer->getName(), PrintJobStatus::pending);
        $xml = $job->getXml();

        $payload = $this->payload('chip=all');
        $this->assertNotEmpty($payload['jobs']);
        foreach ($payload['jobs'] as $row) {
            $this->assertArrayNotHasKey('xml', $row);
        }

        $this->em->clear();
        $response = $this->call(GetJob::class, 'GET', '/admin/api/print-jobs/' . $job->getId(), args: ['id' => (string) $job->getId()]);
        $this->assertSame(200, $response->getStatusCode());
        $one = $this->json($response);
        $this->assertSame($xml, $one['xml']);
        $this->assertSame($job->getId(), $one['id']);
        $this->assertSame($printer->getName(), $one['printer']);
    }

    /** Deep links outlive every window: an 8-day-old cancelled row, and a 3-day-old printed one, are on no chip. */
    public function test_a_deep_link_outside_every_window_still_loads(): void
    {
        $printer = $this->printer();
        $cancelled = $this->job($printer->getName(), PrintJobStatus::cancelled, '-8 days');
        $printed = $this->job($printer->getName(), PrintJobStatus::completed, '-3 days');
        $mine = [$cancelled, $printed];

        foreach (['pending', 'failed', 'printed', 'all'] as $chip) {
            $this->assertNotContains($printed->getId(), $this->listed($chip, $mine), $chip . ' does not list a 3-day-old printed row');
        }
        $this->assertContains($cancelled->getId(), $this->listed('cancelled', $mine), 'retention, not the window, bounds cancelled');

        foreach ([$cancelled, $printed] as $job) {
            $this->em->clear();
            $response = $this->call(GetJob::class, 'GET', '/', args: ['id' => (string) $job->getId()]);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame($job->getId(), $this->json($response)['id']);
            $this->assertSame($job->getXml(), $this->json($response)['xml']);
        }
    }

    public function test_a_missing_job_is_a_404(): void
    {
        foreach (['2147483647', '99999999999999999999', '0', 'abc'] as $id) {
            $response = $this->call(GetJob::class, 'GET', '/', args: ['id' => $id]);
            $this->assertSame(404, $response->getStatusCode(), $id);
            $this->assertSame('not_found', $this->json($response)['error']['code']);
        }
    }

    // ---------------------------------------------------------------- printers

    /** Review Focus 4: the printer is a NAME with no foreign key, and the row may outlive it. */
    public function test_a_job_whose_printer_is_gone_lists_with_no_health(): void
    {
        $present = $this->printer(lastPollAt: '-10 seconds');
        $parked = $this->printer(active: false);
        $goneName = 'label-' . bin2hex(random_bytes(4));
        $orphan = $this->job($goneName, PrintJobStatus::pending);
        $kept = $this->job($present->getName(), PrintJobStatus::pending);

        $payload = $this->payload('chip=pending');
        $rows = array_column($payload['jobs'], null, 'id');

        $this->assertSame($goneName, $rows[$orphan->getId()]['printer']);
        $this->assertSame($present->getName(), $rows[$kept->getId()]['printer']);

        $printers = array_column($payload['printers'], null, 'name');
        $this->assertArrayNotHasKey($goneName, $printers, 'no health is invented for a printer that does not exist');
        $this->assertSame(['health', 'id', 'isActive', 'lastSeenAt', 'name'], $this->sortedKeys($printers[$present->getName()]));
        $this->assertSame('seen', $printers[$present->getName()]['health']);
        $this->assertTrue($printers[$present->getName()]['isActive']);
        $this->assertSame('inactive', $printers[$parked->getName()]['health']);
        $this->assertFalse($printers[$parked->getName()]['isActive']);
    }
}
