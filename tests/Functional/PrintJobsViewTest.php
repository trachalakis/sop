<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\GraphQl\Types\AdminQueryType;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use Domain\Services\PrinterHealth;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Tests\Support\DatabaseTestCase;

/**
 * What the owner can reach (spec 2026-10-29-printer-liveness 1.5): which print jobs `/admin/print-jobs` lists, and the
 * liveness facts the GraphQL types publish. Every query goes through the real `AdminQueryType`, so the age the resolver
 * passes to `findSince()` is part of what is tested. The install's own printers and jobs are live data and appear in
 * those answers; every assertion looks only at rows this test seeds under a `label-` name no real printer has.
 */
final class PrintJobsViewTest extends DatabaseTestCase
{
    /**
     * Always active. There is no fixture for an inactive printer because the resolver filters to active rows, so
     * `health = inactive` is not reachable through GraphQL at all; PrinterHealthTest covers that state directly.
     */
    private function printer(): Printer
    {
        $printer = new Printer();
        $printer->setName('label-' . bin2hex(random_bytes(4)));
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        // A flush reads every column and would throw on an uninitialised one. setIsReceiptPrinter() is the setter that replaced setHasReceiptPrinter() (which assigned a dynamic
        // property and left the typed one uninitialised, so a flush sent NULL into is_receipt_printer NOT NULL).
        $printer->setIsReceiptPrinter(false);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    private function at(string $modify): DateTimeImmutable
    {
        return new DateTimeImmutable($modify, new DateTimeZone('Europe/Athens'));
    }

    /**
     * `$failedAt` is deliberately separate from `$createdAt`, and separately omittable, because the three classes of
     * failed row differ in exactly that: a device failure is failed minutes after it was created, a job that sat
     * through an outage is failed weeks after, and the rows the first migration stranded have no failure time at all.
     * A fixture that stamped them all from `$createdAt` could not tell the three apart.
     */
    private function job(
        string $printer,
        PrintJobStatus $status,
        string $createdAt,
        int $attempts = 0,
        ?string $error = null,
        ?string $failedAt = null,
    ): PrintJob {
        $job = new PrintJob();
        $job->setPrinter($printer);
        $job->setXml('<epos-print/>');
        $job->setStatus($status);
        $job->setCreatedAt($this->at($createdAt));
        $job->setAttempts($attempts);
        $job->setError($error);
        if ($failedAt !== null) {
            $job->markFailed($this->at($failedAt));
        }
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    private function gql(string $query): array
    {
        $this->em->clear();
        $result = GraphQL::executeQuery(new Schema(['query' => new AdminQueryType()]), $query, null, $this->container)->toArray();
        $this->assertArrayNotHasKey('errors', $result, json_encode($result));

        return $result['data'];
    }

    /** @return list<array<string, mixed>> the published print jobs of one test printer */
    private function publishedJobs(string $printer, string $fields = 'id'): array
    {
        return array_values(array_filter(
            $this->gql('{ printJobs { printer ' . $fields . ' } }')['printJobs'],
            fn(array $row) => $row['printer'] === $printer,
        ));
    }

    /**
     * One job per rule boundary, so a rule that is dropped, widened or narrowed changes the answer. Five months and
     * eight days are far outside every window; 23 and 25 hours straddle the day; 6 and 8 days straddle the week. The
     * failed rows here were failed when they were created, which is the device-failure shape; the rows whose failure
     * came long after their creation, and the rows with no failure time at all, are seeded by their own tests below.
     *
     * @return array<string, int> label => job id
     */
    private function seedAges(string $printer): array
    {
        $ids = [];
        foreach ([
            'pending 5 months' => [PrintJobStatus::pending, '-5 months'],
            'pending 1 hour' => [PrintJobStatus::pending, '-1 hour'],
            'failed 2 hours' => [PrintJobStatus::failed, '-2 hours', '-2 hours'],
            'failed 6 days' => [PrintJobStatus::failed, '-6 days', '-6 days'],
            'failed 8 days' => [PrintJobStatus::failed, '-8 days', '-8 days'],
            'completed 23 hours' => [PrintJobStatus::completed, '-23 hours'],
            'completed 25 hours' => [PrintJobStatus::completed, '-25 hours'],
            'completed 5 months' => [PrintJobStatus::completed, '-5 months'],
        ] as $label => [$status, $age]) {
            $ids[$label] = $this->job($printer, $status, $age, 0, null, $status === PrintJobStatus::failed ? $age : null)->getId();
        }

        return $ids;
    }

    /** @return list<string> the labels, in the order seedAges() made them, of the seeded jobs the page lists */
    private function listedLabels(string $printer, array $ids): array
    {
        $listed = array_column($this->publishedJobs($printer), 'id');

        return array_keys(array_filter($ids, fn(int $id) => in_array((string) $id, $listed, true)));
    }

    public function test_a_pending_job_of_any_age_is_visible(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $ids = $this->seedAges($printer);

        $listed = $this->listedLabels($printer, $ids);

        $this->assertContains('pending 5 months', $listed, 'an unbounded pending row is the jam');
        $this->assertContains('pending 1 hour', $listed);
    }

    public function test_a_failed_job_within_seven_days_is_visible(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $ids = $this->seedAges($printer);

        $listed = $this->listedLabels($printer, $ids);

        // Six days old is outside the 24 hours and not pending, so only the failed rule can show it.
        $this->assertContains('failed 6 days', $listed);
        $this->assertContains('failed 2 hours', $listed);
    }

    public function test_a_failed_job_older_than_seven_days_is_not(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $ids = $this->seedAges($printer);

        $this->assertNotContains('failed 8 days', $this->listedLabels($printer, $ids), 'failed is bounded, or the page opens on old strandings forever');
    }

    /**
     * The window counts from the FAILURE, not from the creation, and this is the row that proves it: a job queued five
     * months ago that sat pending through the whole outage and was failed a minute ago. Under a window keyed on
     * `created_at` it matched none of the three clauses - not the day, not pending any more, not the week - so it
     * disappeared from the page at the exact moment it stopped being recoverable, and its content exists nowhere else.
     */
    public function test_a_job_failed_now_is_listed_however_old_it_is(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $old = $this->job($printer, PrintJobStatus::failed, '-5 months', 5, 'gave up', '-1 minute')->getId();

        $this->assertSame([(string) $old], array_column($this->publishedJobs($printer), 'id'));
    }

    /** And the other side of it: the window still closes, counted from the failure. */
    public function test_a_job_failed_eight_days_ago_is_not_listed_however_recently_it_was_created(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $this->job($printer, PrintJobStatus::failed, '-8 days 1 hour', 5, 'gave up', '-8 days');

        $this->assertSame([], $this->publishedJobs($printer));
    }

    /**
     * The 37 rows the first migration failed. Nothing recorded when they were failed, so `failed_at` is NULL on every
     * one of them and no value was backfilled - writing `created_at` into a column meaning "when this failed" to get a
     * display outcome would be a fiction the page then shows as a fact. NULL fails the `>=` naturally, so they stay
     * off the page, which is the outcome spec 1.5 argues for: the owner has their content from the migration output,
     * and listing them would be the permanent noise that hid the jam in the first place.
     */
    public function test_a_failed_job_with_no_failure_time_is_not_listed_whatever_its_age(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        // Outside the 24-hour clause too, because that one ignores status: the 37 are between five months and three
        // weeks old, and a row young enough to be caught by the day is listed for being young, not for having failed.
        foreach (['-5 months', '-8 days', '-25 hours'] as $age) {
            $job = $this->job($printer, PrintJobStatus::failed, $age, 5, 'stranded: queued before printer health was recorded');
            $this->assertNull($job->getFailedAt());
        }

        $this->assertSame([], $this->publishedJobs($printer), 'a failure with no date is not a recent failure');
    }

    /**
     * m3: the ordering carried no assertion, so flipping it to ASC left the whole file green - and the argument for
     * the page having no LIMIT rests on it, because under DESC a LIMIT would discard the OLDEST rows, which are the
     * stranded ones, the only rows here nobody can see anywhere else.
     */
    public function test_the_page_lists_the_newest_first(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $middle = $this->job($printer, PrintJobStatus::pending, '-2 hours')->getId();
        $oldest = $this->job($printer, PrintJobStatus::pending, '-5 months')->getId();
        $newest = $this->job($printer, PrintJobStatus::pending, '-1 minute')->getId();

        // Inserted middle, oldest, newest, so neither insertion order nor id order is the answer.
        $this->assertSame(
            [(string) $newest, (string) $middle, (string) $oldest],
            array_column($this->publishedJobs($printer), 'id'),
        );
    }

    public function test_a_completed_job_older_than_a_day_is_not(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $ids = $this->seedAges($printer);

        $listed = $this->listedLabels($printer, $ids);

        $this->assertNotContains('completed 25 hours', $listed);
        $this->assertNotContains('completed 5 months', $listed);
        // The window is the last 24 hours, not the last hour: a completed job from 23 hours ago is still listed.
        $this->assertContains('completed 23 hours', $listed);
    }

    public function test_the_page_lists_exactly_the_rule_and_nothing_else(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $ids = $this->seedAges($printer);

        $this->assertSame(
            ['pending 5 months', 'pending 1 hour', 'failed 2 hours', 'failed 6 days', 'completed 23 hours'],
            $this->listedLabels($printer, $ids),
        );
    }

    /**
     * The measurement spec 1.1 and 3 mandate - set FRESHNESS_SECONDS to 3x the slowest printer's mean poll interval -
     * divides these two numbers, and they were published on no API at all, so the deliverable measurement of this
     * sub-project needed psql.
     */
    public function test_the_graphql_printer_type_publishes_the_poll_count_and_when_counting_started(): void
    {
        $counted = $this->printer();
        $counted->setPollCount(41);
        $counted->setPollCountingSince($this->at('-1 day'));
        $never = $this->printer();
        $this->em->flush();

        $rows = [];
        foreach ($this->gql('{ printers { name pollCount pollCountingSince } }')['printers'] as $row) {
            $rows[$row['name']] = $row;
        }

        $this->assertSame(41, $rows[$counted->getName()]['pollCount']);
        $this->assertNotNull($rows[$counted->getName()]['pollCountingSince']);
        // A printer no device has ever contacted: zero and null, which is the finding, not an error.
        $this->assertSame(0, $rows[$never->getName()]['pollCount']);
        $this->assertNull($rows[$never->getName()]['pollCountingSince']);
    }

    public function test_the_graphql_printer_type_publishes_health(): void
    {
        $fresh = $this->printer();
        $polled = $this->printer();
        $polled->setLastPollAt($this->at('-30 seconds'));
        $reported = $this->printer();
        $reported->setLastSeenAt($this->at('-30 seconds'));
        $reported->setLastStatus('ERROR');
        $reported->setLastError('Paper out');
        $stale = $this->printer();
        $stale->setLastPollAt($this->at('-1 hour'));
        $this->em->flush();

        $rows = [];
        foreach ($this->gql('{ printers { name lastPollAt lastSeenAt lastStatus lastError health } }')['printers'] as $row) {
            $rows[$row['name']] = $row;
        }

        $this->assertSame(PrinterHealth::NEVER_SEEN, $rows[$fresh->getName()]['health'], 'an active printer that never contacted us is the absence of information');
        $this->assertSame(
            [null, null, null, null],
            [$rows[$fresh->getName()]['lastPollAt'], $rows[$fresh->getName()]['lastSeenAt'], $rows[$fresh->getName()]['lastStatus'], $rows[$fresh->getName()]['lastError']],
        );
        $this->assertSame(PrinterHealth::SEEN, $rows[$polled->getName()]['health']);
        $this->assertNotNull($rows[$polled->getName()]['lastPollAt']);
        $this->assertNull($rows[$polled->getName()]['lastSeenAt']);
        $this->assertSame(PrinterHealth::SEEN, $rows[$reported->getName()]['health'], 'a status report counts as contact as much as a poll');
        $this->assertNotNull($rows[$reported->getName()]['lastSeenAt']);
        $this->assertSame('ERROR', $rows[$reported->getName()]['lastStatus']);
        $this->assertSame('Paper out', $rows[$reported->getName()]['lastError']);
        $this->assertSame(PrinterHealth::NOT_SEEN, $rows[$stale->getName()]['health']);
    }

    public function test_a_pending_job_past_the_threshold_is_published_as_stranded(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $young = $this->job($printer, PrintJobStatus::pending, '-47 hours')->getId();
        $old = $this->job($printer, PrintJobStatus::pending, '-49 hours', 2, 'No answer from the device')->getId();
        // Failed a minute ago although it was created 49 hours ago - the shape of a job that sat through an outage.
        // Without a failure time it would not be listed at all, which is the point of the column.
        $failed = $this->job($printer, PrintJobStatus::failed, '-49 hours', 5, 'Gave up', '-1 minute')->getId();

        $rows = [];
        foreach ($this->publishedJobs($printer, 'id attempts error isStranded') as $row) {
            $rows[$row['id']] = $row;
        }

        $this->assertFalse($rows[(string) $young]['isStranded'], '47 hours is inside the 48 hour threshold');
        $this->assertTrue($rows[(string) $old]['isStranded'], '49 hours is past it');
        $this->assertFalse($rows[(string) $failed]['isStranded'], 'only a pending job can be stranded');
        $this->assertSame([0, null], [$rows[(string) $young]['attempts'], $rows[(string) $young]['error']]);
        $this->assertSame([2, 'No answer from the device'], [$rows[(string) $old]['attempts'], $rows[(string) $old]['error']]);
        $this->assertSame([5, 'Gave up'], [$rows[(string) $failed]['attempts'], $rows[(string) $failed]['error']]);
    }

    /**
     * m12: `created_at` is NULLABLE in the database although the entity types it non-nullable, and the page now
     * publishes every pending job ever, so one such row would be a PERMANENT 500 on `/admin/print-jobs` rather than an
     * hour of one. None exist; this is what it costs for there never to be one. Inserted by raw SQL because no setter
     * can produce the state.
     */
    public function test_a_job_with_no_created_at_does_not_break_the_page(): void
    {
        $printer = 'label-' . bin2hex(random_bytes(4));
        $this->em->getConnection()->executeStatement(
            "INSERT INTO print_jobs (created_at, printer, status, xml) VALUES (NULL, ?, 'pending', '<epos-print/>')",
            [$printer],
        );

        $rows = $this->publishedJobs($printer, 'createdAt status isStranded');

        $this->assertCount(1, $rows, 'the row is listed, not hidden');
        $this->assertNull($rows[0]['createdAt']);
        $this->assertFalse($rows[0]['isStranded'], 'a job whose age is unknown is not claimed to be stranded');
    }

    public function test_the_legacy_page_asks_for_the_new_fields_and_not_for_the_xml(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/src/templates/admin/print_jobs.twig');
        $this->assertSame(1, preg_match('/printJobs\s*\{([^}]*)\}/', $template, $match), 'the page carries one inline printJobs query');

        $fields = preg_split('/[\s,]+/', trim($match[1]));
        // The page re-sends this every 1.5 seconds and never shows the payload; the widened list would be every pending
        // job ever, so a requested xml would be the whole backlog of print payloads forty times a minute.
        $this->assertNotContains('xml', $fields);
        foreach (['id', 'createdAt', 'printer', 'status', 'attempts', 'error', 'isStranded'] as $field) {
            $this->assertContains($field, $fields);
        }
    }

    /**
     * The subtitle said "της τελευταίας ώρας" while the query asked for the last hour, and widening the query made that
     * sentence false. This pins the falsehood rather than the replacement: any rewording stays green, and only
     * reintroducing the hour claim fails. Asserting the exact new wording instead would break on a copy edit that
     * changed nothing a reader of this page cares about.
     */
    public function test_the_subtitle_no_longer_claims_the_list_is_only_the_last_hour(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/src/templates/admin/print_jobs.twig');
        $this->assertSame(1, preg_match('/<small class="text-muted">([^<]*)<\/small>/', $template, $match));

        $this->assertStringNotContainsString('ώρας', $match[1], 'the list is no longer the last hour');
    }

    /**
     * The status cell's badges are Vue conditions inside a Twig verbatim block, and there is no JS harness for that, so
     * this reads the source. The conditions are what matter, not the wording: a failed row with no badge is a blank
     * status cell, which is the reason this template was touched at all, and a stranded row that also matches the plain
     * pending badge renders two.
     */
    public function test_the_status_cell_has_a_badge_for_every_state_and_never_two_for_one_row(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/src/templates/admin/print_jobs.twig');
        $this->assertGreaterThan(0, preg_match_all('/<span\s+v-if="([^"]*)"\s+class="badge[^"]*"/', $template, $matches), 'no status badges found');
        $conditions = array_map(fn(string $c) => preg_replace('/\s+/', ' ', trim($c)), $matches[1]);

        $this->assertContains("printJob.status == 'completed'", $conditions);
        $this->assertContains("printJob.status == 'failed'", $conditions, 'a failed row would show a blank status cell');
        $this->assertContains("printJob.status == 'pending' && !printJob.isStranded", $conditions, 'the plain pending badge must exclude a stranded row');
        $this->assertContains("printJob.status == 'pending' && printJob.isStranded", $conditions);
        $this->assertCount(4, $conditions, 'a fifth badge has no test saying when it shows');
    }

    public function test_an_empty_list_says_so_once_loaded(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/src/templates/admin/print_jobs.twig');

        // Guarded by `loaded` so the line does not flash before the first answer; without any such row the table is bare.
        $this->assertSame(1, preg_match('/<tr\s+v-if="([^"]*)"/', $template, $match), 'no empty-state row');
        $this->assertSame('loaded && printJobs.length === 0', preg_replace('/\s+/', ' ', trim($match[1])));
        $this->assertStringContainsString('this.loaded = true', $template);
    }
}
