<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Printers\DiscardJobs;
use Application\Actions\Admin\Api\Printers\RetryJobs;
use Application\Actions\Admin\Api\Printers\TestPrinter;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use Domain\Services\ApcuCache;
use DateTimeImmutable;
use DateTimeZone;
use Slim\Factory\AppFactory;
use Tests\Support\ApiTestCase;

/**
 * The three printer-queue endpoints: `POST /admin/api/printers/{id}/test|retry|discard` (spec
 * 2026-10-30-printers-page-design 1.3, 1.7).
 *
 * **`print_jobs.printer` is a NAME with no foreign key**, and Retry and Discard are decided by a clock, so every claim
 * is read back off the table itself -- raw columns, counted rows -- never off the response the action chose to send,
 * and every claim about a job that must NOT have moved compares the whole raw row before and after.
 *
 * The live queue is 37 failures, every one months old, with `failed_at` NULL: nothing retryable, everything
 * discardable. A fixture of only recent failures cannot tell Retry's rule from "retry everything", so each test that
 * is about the rule seeds a failure on each side of the 48-hour bound, and one test reproduces the live shape.
 *
 * Every printer and job is seeded here, printers as `label-<hex>`: the install's printers and jobs are the owner's
 * live data, and DatabaseTestCase rolls back the transaction around every test. Timestamps go through entities, so
 * they carry no microseconds a `timestamptz` could not hydrate.
 */
final class PrinterTestPageTest extends ApiTestCase
{
    private const PLAIN = '<epos-print>test</epos-print>';

    // ---------------------------------------------------------------- fixtures

    private function now(string $modify = 'now'): DateTimeImmutable
    {
        return new DateTimeImmutable($modify, new DateTimeZone('Europe/Athens'));
    }

    private function label(): string
    {
        return 'label-' . bin2hex(random_bytes(4));
    }

    private function printer(?string $name = null): Printer
    {
        $printer = new Printer();
        $printer->setName($name ?? $this->label());
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter(false);
        $printer->setIsReceiptPrinter(false);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    /** A job under a printer NAME, created `$createdAt` ago; a failed one is failed at its creation, as the legacy ones were. */
    private function job(string $printer, PrintJobStatus $status, string $createdAt = '-1 hour'): PrintJob
    {
        $job = new PrintJob();
        $job->setPrinter($printer);
        $job->setXml('<epos-print>' . bin2hex(random_bytes(3)) . '</epos-print>');
        $job->setCreatedAt($this->now($createdAt));
        if ($status === PrintJobStatus::failed) {
            $job->markFailed($this->now($createdAt));
            $job->setAttempts(5);
            $job->setError('device said no');
            $job->setLastAttemptedAt($this->now($createdAt));
        } else {
            $job->setStatus($status);
        }
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    // ---------------------------------------------------------------- the endpoints

    /** @return array{0: int, 1: array} */
    private function post(string $action, string $id, ?array $body = null): array
    {
        $response = $this->call($action, 'POST', '/admin/api/printers/' . $id, $body, ['id' => $id]);

        return [$response->getStatusCode(), $this->json($response)];
    }

    private function testPage(Printer $printer, array $body): array
    {
        return $this->post(TestPrinter::class, (string) $printer->getId(), $body);
    }

    private function retry(Printer $printer): array
    {
        return $this->post(RetryJobs::class, (string) $printer->getId(), []);
    }

    private function discard(Printer $printer): array
    {
        return $this->post(DiscardJobs::class, (string) $printer->getId(), []);
    }

    // ---------------------------------------------------------------- raw reads

    private function row(int $id): array|false
    {
        return $this->em->getConnection()->fetchAssociative(
            'SELECT id, created_at, printer, status, xml, attempts, last_attempted_at, error, failed_at, cancelled_at, cancelled_by
               FROM print_jobs WHERE id = ?',
            [$id]
        );
    }

    private function jobsNamed(string $printer, ?string $status = null): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM print_jobs WHERE printer = ?' . ($status === null ? '' : ' AND status = ?'),
            $status === null ? [$printer] : [$printer, $status]
        );
    }

    private function allJobs(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM print_jobs');
    }

    private function clears(): int
    {
        return $this->container->get(ApcuCache::class)->clears;
    }

    /** Forget every managed entity, so the next action reads what a raw statement wrote. */
    private function detach(): void
    {
        $this->em->clear();
    }

    // ---------------------------------------------------------------- the test page

    public function test_a_test_page_is_queued_for_the_printer_by_id(): void
    {
        $printer = $this->printer();
        $before = $this->allJobs();

        [$status, $body] = $this->testPage($printer, ['xml' => self::PLAIN]);

        $this->assertSame(201, $status);
        $this->assertSame($before + 1, $this->allJobs(), 'exactly one job was written');
        $row = $this->row($body['jobId']);
        $this->assertNotFalse($row);
        $this->assertSame($printer->getName(), $row['printer'], 'addressed to the printer the route named');
        $this->assertSame('pending', $row['status']);
        $this->assertSame(0, (int) $row['attempts']);
        $this->assertNull($row['last_attempted_at']);
        $this->assertNull($row['error']);
        $this->assertNull($row['failed_at']);
        $this->assertSame(self::PLAIN, $row['xml']);
        $this->assertSame($printer->getId(), $body['printerId']);
    }

    public function test_a_test_page_for_a_never_polling_printer_stays_pending(): void
    {
        $printer = $this->printer();
        $this->assertNull($printer->getLastPollAt(), 'the fixture printer has never polled');

        [, $body] = $this->testPage($printer, ['xml' => self::PLAIN]);

        // It says queued, not sent: nothing here can know the device collected it, and for a printer that never
        // polls the honest answer is that it stays queued for ever.
        $this->assertSame(['pending' => 1, 'failed' => 0, 'retryable' => 0], $body['queued']);
        $this->assertSame(1, $this->jobsNamed($printer->getName(), 'pending'));
        $this->assertSame('pending', $this->row($body['jobId'])['status']);
        $this->assertArrayNotHasKey('sent', $body);
        // And the list the page redraws from agrees with the endpoint's own count.
        $listed = array_values(array_filter($body['printers'], fn ($p) => $p['id'] === $printer->getId()))[0];
        $this->assertSame($body['queued'], $listed['queued']);
    }

    public function test_a_test_page_names_the_printer_from_the_id_not_the_body(): void
    {
        $printer = $this->printer();
        $other = $this->printer();

        // Two ways a body can try to aim the job: another printer's name, and a name that libpq would truncate at
        // the NUL and so match this very printer.
        foreach ([$other->getName(), $printer->getName() . "\0junk", 'no such printer'] as $aimed) {
            [, $body] = $this->testPage($printer, ['xml' => self::PLAIN, 'printer' => $aimed, 'name' => $aimed, 'printerId' => $other->getId()]);
            $this->assertSame($printer->getName(), $this->row($body['jobId'])['printer']);
        }

        $this->assertSame(3, $this->jobsNamed($printer->getName()));
        $this->assertSame(0, $this->jobsNamed($other->getName()), 'nothing reached the printer the body named');
    }

    public function test_a_test_page_stores_the_document_exactly_and_never_parses_it(): void
    {
        $printer = $this->printer();
        // Not XML at all, with the characters an XML parser or a sanitiser would touch, and Greek.
        $document = "  <<not xml & \"quotes\" 'x' ]]> Δοκιμή \r\n\t<epos-print";

        [, $body] = $this->testPage($printer, ['xml' => $document]);

        $this->assertSame($document, $this->row($body['jobId'])['xml'], 'byte for byte');
    }

    public function test_a_test_page_is_young_enough_for_the_queue_to_hand_it_out(): void
    {
        $printer = $this->printer();

        [, $body] = $this->testPage($printer, ['xml' => self::PLAIN]);

        // The job is created on the application's clock, so the queue's own age bound (nextFor) does not refuse it.
        $next = $this->container->get(\Domain\Repositories\PrintJobsRepository::class)->nextFor($printer->getName(), $this->now());
        $this->assertNotNull($next);
        $this->assertSame($body['jobId'], $next->getId());
    }

    public function test_a_test_page_refuses_a_document_past_the_cap_and_accepts_one_at_it(): void
    {
        $printer = $this->printer();
        $before = $this->allJobs();

        [$status, $body] = $this->testPage($printer, ['xml' => str_repeat('a', TestPrinter::MAX_XML_BYTES + 1)]);
        $this->assertSame(422, $status);
        $this->assertSame('validation', $body['error']['code']);
        $this->assertArrayHasKey('xml', $body['error']['fields']);
        $this->assertSame($before, $this->allJobs(), 'a refusal writes nothing');

        [$status, $body] = $this->testPage($printer, ['xml' => str_repeat('a', TestPrinter::MAX_XML_BYTES)]);
        $this->assertSame(201, $status);
        $this->assertSame(TestPrinter::MAX_XML_BYTES, strlen($this->row($body['jobId'])['xml']));
        $this->assertSame($before + 1, $this->allJobs());

        // The cap is on bytes: this is half the cap in characters and past it in bytes.
        [$status] = $this->testPage($printer, ['xml' => str_repeat('δ', intdiv(TestPrinter::MAX_XML_BYTES, 2) + 1)]);
        $this->assertSame(422, $status, 'counted in bytes, which is what the row holds');
    }

    public function test_a_test_page_without_a_usable_document_is_refused_and_writes_nothing(): void
    {
        $printer = $this->printer();
        $before = $this->allJobs();
        $clears = $this->clears();

        foreach ([[], ['xml' => ''], ['xml' => null], ['xml' => 5], ['xml' => ['a']], ['xml' => "a\0b"], ['xml' => "\xff\xfe"]] as $bad) {
            [$status, $body] = $this->testPage($printer, $bad);
            $this->assertSame(422, $status, var_export($bad, true));
            $this->assertSame('validation', $body['error']['code']);
            $this->assertArrayHasKey('xml', $body['error']['fields']);
        }

        $this->assertSame($before, $this->allJobs());
        $this->assertSame($clears, $this->clears(), 'a refusal clears nothing');
    }

    public function test_the_three_endpoints_refuse_an_unknown_printer_and_write_nothing(): void
    {
        $printer = $this->printer();
        $this->job($printer->getName(), PrintJobStatus::failed, '-49 hours');
        $before = $this->allJobs();
        $clears = $this->clears();

        foreach ([TestPrinter::class, RetryJobs::class, DiscardJobs::class] as $action) {
            foreach (['999999999', '99999999999999999999', '0', 'abc'] as $id) {
                [$status, $body] = $this->post($action, $id, ['xml' => self::PLAIN]);
                $this->assertSame(404, $status, "$action $id");
                $this->assertSame('not_found', $body['error']['code']);
            }
        }

        $this->assertSame($before, $this->allJobs());
        $this->assertSame($clears, $this->clears());
    }

    public function test_a_test_page_without_a_json_body_is_a_bad_request(): void
    {
        $printer = $this->printer();
        $before = $this->allJobs();

        [$status, $body] = $this->post(TestPrinter::class, (string) $printer->getId(), null);

        $this->assertSame(400, $status);
        $this->assertSame('bad_request', $body['error']['code']);
        $this->assertSame($before, $this->allJobs());
    }

    public function test_a_test_page_counts_alongside_what_is_already_queued(): void
    {
        $printer = $this->printer();
        $this->job($printer->getName(), PrintJobStatus::pending);
        $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour');
        $this->job($printer->getName(), PrintJobStatus::failed, '-100 hours');
        $this->job($printer->getName(), PrintJobStatus::completed);

        [, $body] = $this->testPage($printer, ['xml' => self::PLAIN]);

        $this->assertSame(['pending' => 2, 'failed' => 2, 'retryable' => 1], $body['queued']);
    }

    // ---------------------------------------------------------------- Try again

    public function test_retry_requeues_only_retryable_failures(): void
    {
        $printer = $this->printer();
        $young = $this->job($printer->getName(), PrintJobStatus::failed, '-47 hours');
        $old = $this->job($printer->getName(), PrintJobStatus::failed, '-49 hours');
        $oldBefore = $this->row($old->getId());

        [$status] = $this->retry($printer);

        $this->assertSame(200, $status);
        $moved = $this->row($young->getId());
        $this->assertSame('pending', $moved['status']);
        $this->assertSame(0, (int) $moved['attempts']);
        $this->assertNull($moved['last_attempted_at']);
        $this->assertNull($moved['error']);
        $this->assertNull($moved['failed_at']);
        $this->assertSame($oldBefore, $this->row($old->getId()), 'the 49-hour failure is untouched, down to every column');
        $this->assertSame('failed', $this->row($old->getId())['status']);
    }

    public function test_retry_draws_the_line_at_the_stranding_bound_not_at_a_round_number(): void
    {
        $printer = $this->printer();
        // Twenty minutes either side of 48 hours: a different bound (24h, 72h) or a flipped comparison moves one
        // of them; 47h/49h alone would not catch a bound of 47.5.
        $inside = $this->job($printer->getName(), PrintJobStatus::failed, '-47 hours -40 minutes');
        $outside = $this->job($printer->getName(), PrintJobStatus::failed, '-48 hours -20 minutes');

        $this->retry($printer);

        $this->assertSame('pending', $this->row($inside->getId())['status']);
        $this->assertSame('failed', $this->row($outside->getId())['status']);
    }

    public function test_retry_reports_how_many_it_requeued(): void
    {
        $printer = $this->printer();
        foreach (['-1 hour', '-5 hours', '-30 hours'] as $age) {
            $this->job($printer->getName(), PrintJobStatus::failed, $age);
        }
        $this->job($printer->getName(), PrintJobStatus::failed, '-50 hours');
        $this->job($printer->getName(), PrintJobStatus::failed, '-90 days');

        [, $body] = $this->retry($printer);

        $this->assertSame(3, $body['requeued']);
        // Reported figures equal the table's, not just each other.
        $this->assertSame(3, $this->jobsNamed($printer->getName(), 'pending'));
        $this->assertSame(2, $this->jobsNamed($printer->getName(), 'failed'));
        $this->assertSame(['pending' => 3, 'failed' => 2, 'retryable' => 0], $body['queued']);
        $this->assertSame($printer->getId(), $body['printerId']);
    }

    public function test_a_requeued_job_is_one_the_queue_will_actually_hand_out(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer->getName(), PrintJobStatus::failed, '-3 hours');

        $this->retry($printer);
        $this->detach();

        $repository = $this->container->get(\Domain\Repositories\PrintJobsRepository::class);
        $next = $repository->nextFor($printer->getName(), $this->now());
        $this->assertNotNull($next, 'the button did something: the next poll is handed this job');
        $this->assertSame($job->getId(), $next->getId());
    }

    public function test_retry_leaves_pending_and_completed_jobs_untouched(): void
    {
        $printer = $this->printer();
        // A pending job in flight right now: requeueing it would zero last_attempted_at and the next poll would hand
        // the same bill out a second time.
        $inFlight = $this->job($printer->getName(), PrintJobStatus::pending, '-2 hours');
        $inFlight->setAttempts(2);
        $inFlight->setLastAttemptedAt($this->now('-5 seconds'));
        $inFlight->setError('earlier try failed');
        $done = $this->job($printer->getName(), PrintJobStatus::completed, '-2 hours');
        $done->setAttempts(1);
        $this->em->flush();
        $this->job($printer->getName(), PrintJobStatus::failed, '-2 hours');
        $beforeInFlight = $this->row($inFlight->getId());
        $beforeDone = $this->row($done->getId());

        [, $body] = $this->retry($printer);

        $this->assertSame(1, $body['requeued'], 'only the failure moved');
        $this->assertSame($beforeInFlight, $this->row($inFlight->getId()));
        $this->assertSame($beforeDone, $this->row($done->getId()));
    }

    public function test_retry_touches_only_this_printers_jobs(): void
    {
        $name = $this->label();
        $printer = $this->printer($name);
        $neighbour = $this->printer($name . '2');
        $other = $this->printer();
        $mine = $this->job($name, PrintJobStatus::failed, '-2 hours');
        $theirs = [
            $this->job($neighbour->getName(), PrintJobStatus::failed, '-2 hours'),
            $this->job($other->getName(), PrintJobStatus::failed, '-2 hours'),
            // A name no printer has: still not this printer's.
            $this->job($name . ' ', PrintJobStatus::failed, '-2 hours'),
        ];
        $before = array_map(fn ($j) => $this->row($j->getId()), $theirs);

        [, $body] = $this->retry($printer);

        $this->assertSame(1, $body['requeued']);
        $this->assertSame('pending', $this->row($mine->getId())['status']);
        $this->assertSame($before, array_map(fn ($j) => $this->row($j->getId()), $theirs));
    }

    public function test_retry_on_the_live_queues_shape_requeues_nothing_and_says_so(): void
    {
        $printer = $this->printer();
        $ids = [];
        // The install today: only failures, months old, `failed_at` NULL.
        foreach ([150, 120, 30, 3] as $days) {
            $job = $this->job($printer->getName(), PrintJobStatus::failed, "-$days days");
            $ids[] = $job->getId();
        }
        $this->em->getConnection()->executeStatement('UPDATE print_jobs SET failed_at = NULL WHERE printer = ?', [$printer->getName()]);
        $this->detach();
        $before = array_map(fn ($id) => $this->row($id), $ids);
        $clears = $this->clears();

        [$status, $body] = $this->retry($printer);

        $this->assertSame(200, $status);
        $this->assertSame(0, $body['requeued']);
        $this->assertSame(['pending' => 0, 'failed' => 4, 'retryable' => 0], $body['queued']);
        $this->assertSame($before, array_map(fn ($id) => $this->row($id), $ids));
        $this->assertSame($clears, $this->clears(), 'a retry that moved nothing does not empty the floor\'s cache');
    }

    public function test_retry_does_not_requeue_a_failure_whose_age_is_unknown(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour');
        $this->em->getConnection()->executeStatement('UPDATE print_jobs SET created_at = NULL WHERE id = ?', [$job->getId()]);
        $this->detach();

        [$status, $body] = $this->retry($printer);

        $this->assertSame(200, $status);
        $this->assertSame(0, $body['requeued']);
        $this->assertSame('failed', $this->row($job->getId())['status']);
    }

    // ---------------------------------------------------------------- Discard

    public function test_discard_cancels_only_the_stranded_failures_and_keeps_the_rows(): void
    {
        $printer = $this->printer();
        $fresh = $this->job($printer->getName(), PrintJobStatus::failed, '-47 hours');
        $stranded = [
            $this->job($printer->getName(), PrintJobStatus::failed, '-49 hours'),
            $this->job($printer->getName(), PrintJobStatus::failed, '-150 days'),
        ];
        $freshBefore = $this->row($fresh->getId());
        $strandedIds = array_map(fn ($j) => $j->getId(), $stranded);
        $strandedBefore = array_map(fn ($id) => $this->row($id), $strandedIds);
        $user = StaffEntitiesTest::makeUser($this->em, 'Discard Person', 'discard-' . bin2hex(random_bytes(4)) . '@example.test');
        $_SESSION['user'] = $user;

        // A container of its own: PHP-DI caches 'SessionUser' once resolved, and the shared one may hold nobody.
        $builder = new \DI\ContainerBuilder();
        (require __DIR__ . '/../../app/settings.php')($builder);
        (require __DIR__ . '/../../app/dependencies.php')($builder);
        $ownContainer = $builder->build();
        $ownContainer->set(\Doctrine\ORM\EntityManager::class, $this->em);
        $response = (new DiscardJobs(
            $ownContainer->get(\Application\Actions\Admin\Api\Printers\PrinterApiSupport::class),
            $ownContainer->get(\Application\Actions\Admin\Api\Printers\ListPrinters::class),
            $ownContainer->get(\Application\Actions\Admin\Api\PrintQueue\QueueSupport::class)
        ))(
            (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/api/printers/' . $printer->getId()),
            new \Slim\Psr7\Response(),
            ['id' => (string) $printer->getId()]
        );
        $status = $response->getStatusCode();
        $body = $this->json($response);

        $this->assertSame(200, $status);
        $this->assertSame(2, $body['discarded']);
        foreach ($strandedIds as $i => $id) {
            // Discard is a cancel under the hood: the row SURVIVES, with its evidence, and says who and when.
            $after = $this->row($id);
            $this->assertNotFalse($after, 'a stranded failure is no longer deleted');
            $this->assertSame('cancelled', $after['status']);
            $this->assertNotNull($after['cancelled_at']);
            $this->assertSame('Discard Person', $after['cancelled_by']);
            foreach (['xml', 'error', 'attempts', 'printer', 'created_at', 'last_attempted_at', 'failed_at'] as $kept) {
                $this->assertSame($strandedBefore[$i][$kept], $after[$kept], "$kept is the evidence and is kept");
            }
        }
        $this->assertSame($freshBefore, $this->row($fresh->getId()), 'a failure Try again can still recover survives');
        $this->assertSame(['pending' => 0, 'failed' => 1, 'retryable' => 1], $body['queued']);
    }

    public function test_discard_never_deletes_a_pending_or_completed_job_however_old(): void
    {
        $printer = $this->printer();
        $pending = $this->job($printer->getName(), PrintJobStatus::pending, '-1 hour');
        $stuck = $this->job($printer->getName(), PrintJobStatus::pending, '-200 days');
        $done = $this->job($printer->getName(), PrintJobStatus::completed, '-200 days');
        $recentDone = $this->job($printer->getName(), PrintJobStatus::completed, '-1 hour');
        $this->job($printer->getName(), PrintJobStatus::failed, '-60 days');
        $kept = array_map(fn ($j) => $j->getId(), [$pending, $stuck, $done, $recentDone]);
        $before = array_map(fn ($id) => $this->row($id), $kept);

        [, $body] = $this->discard($printer);

        $this->assertSame(1, $body['discarded']);
        $this->assertSame($before, array_map(fn ($id) => $this->row($id), $kept));
    }

    public function test_discard_touches_only_this_printers_jobs(): void
    {
        $name = $this->label();
        $printer = $this->printer($name);
        $neighbour = $this->printer($name . '2');
        $other = $this->printer();
        $mine = $this->job($name, PrintJobStatus::failed, '-60 days')->getId();
        $theirs = [
            $this->job($neighbour->getName(), PrintJobStatus::failed, '-60 days'),
            $this->job($other->getName(), PrintJobStatus::failed, '-60 days'),
            $this->job($name . ' ', PrintJobStatus::failed, '-60 days'),
        ];
        $before = array_map(fn ($j) => $this->row($j->getId()), $theirs);

        [, $body] = $this->discard($printer);

        $this->assertSame(1, $body['discarded']);
        $this->assertSame('cancelled', $this->row($mine)['status']);
        $this->assertSame($before, array_map(fn ($j) => $this->row($j->getId()), $theirs));
    }

    public function test_discard_clears_the_live_queues_shape(): void
    {
        $printer = $this->printer();
        $ids = [];
        foreach ([150, 120, 90, 30, 3] as $days) {
            $ids[] = $this->job($printer->getName(), PrintJobStatus::failed, "-$days days")->getId();
        }
        // The installed rows have no `failed_at`: discard must not depend on one.
        $this->em->getConnection()->executeStatement('UPDATE print_jobs SET failed_at = NULL WHERE printer = ?', [$printer->getName()]);
        $this->detach();

        [, $body] = $this->discard($printer);

        $this->assertSame(5, $body['discarded']);
        // The rows are still there - cancelled - and the Printers page's figures drop to zero because of the status.
        $this->assertSame(5, $this->jobsNamed($printer->getName()));
        $this->assertSame(5, $this->jobsNamed($printer->getName(), 'cancelled'));
        $this->assertSame(['pending' => 0, 'failed' => 0, 'retryable' => 0], $body['queued']);
        $listed = array_values(array_filter($body['printers'], fn ($p) => $p['id'] === $printer->getId()))[0];
        $this->assertSame(['pending' => 0, 'failed' => 0, 'retryable' => 0], $listed['queued'], 'the list the page redraws from agrees');
    }

    public function test_discard_cancels_a_failure_whose_age_is_unknown(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour');
        $this->em->getConnection()->executeStatement('UPDATE print_jobs SET created_at = NULL WHERE id = ?', [$job->getId()]);
        $this->detach();

        [, $body] = $this->discard($printer);

        // isRetryable() refuses a job whose age cannot be shown to be in bounds, and Discard is its complement.
        $this->assertSame(1, $body['discarded']);
        $this->assertSame('cancelled', $this->row($job->getId())['status']);
    }

    public function test_discard_with_nothing_to_discard_says_zero_and_clears_nothing(): void
    {
        $printer = $this->printer();
        $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour');
        $this->job($printer->getName(), PrintJobStatus::pending, '-100 days');
        $clears = $this->clears();

        [$status, $body] = $this->discard($printer);

        $this->assertSame(200, $status);
        $this->assertSame(0, $body['discarded']);
        $this->assertSame(2, $this->jobsNamed($printer->getName()));
        $this->assertSame($clears, $this->clears());
    }

    // ---------------------------------------------------------------- the two together

    public function test_retry_and_discard_split_every_failure_between_them_in_either_order(): void
    {
        foreach (['retry first' => [true, false], 'discard first' => [false, true]] as $label => $order) {
            $printer = $this->printer();
            $young = [
                $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour')->getId(),
                $this->job($printer->getName(), PrintJobStatus::failed, '-47 hours')->getId(),
            ];
            $old = [
                $this->job($printer->getName(), PrintJobStatus::failed, '-49 hours')->getId(),
                $this->job($printer->getName(), PrintJobStatus::failed, '-30 days')->getId(),
            ];

            foreach ($order as $isRetry) {
                $isRetry ? $this->retry($printer) : $this->discard($printer);
            }

            foreach ($young as $id) {
                $this->assertSame('pending', $this->row($id)['status'], "$label: the young failures went back in the queue");
            }
            foreach ($old as $id) {
                $this->assertSame('cancelled', $this->row($id)['status'], "$label: the old ones are cancelled, not deleted");
            }
            $this->assertSame(0, $this->jobsNamed($printer->getName(), 'failed'), "$label: no failure is left over");
        }
    }

    // ---------------------------------------------------------------- the cache

    /**
     * Every printer write clears the floor's 12-hour APCu store, and it does so through `PrinterApiSupport::flush()`
     * (flush, then clear -- the order Task 4 pinned there). `apc.enable_cli` is 0 under PHPUnit, so the collaborator's
     * counter is the only thing that can show an action reached it.
     */
    public function test_every_queue_write_clears_the_apcu_cache_once(): void
    {
        $printer = $this->printer();

        $before = $this->clears();
        $this->testPage($printer, ['xml' => self::PLAIN]);
        $this->assertSame($before + 1, $this->clears(), 'test page');

        $this->job($printer->getName(), PrintJobStatus::failed, '-2 hours');
        $before = $this->clears();
        $this->retry($printer);
        $this->assertSame($before + 1, $this->clears(), 'retry');

        $this->job($printer->getName(), PrintJobStatus::failed, '-60 days');
        $before = $this->clears();
        $this->discard($printer);
        $this->assertSame($before + 1, $this->clears(), 'discard');
    }

    // ---------------------------------------------------------------- the routes

    public function test_the_three_routes_are_registered_as_posts_on_a_numeric_id(): void
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        $routes = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $routes[$method . ' ' . $route->getPattern()] = $route->getCallable();
            }
        }

        foreach (['test' => TestPrinter::class, 'retry' => RetryJobs::class, 'discard' => DiscardJobs::class] as $verb => $class) {
            $key = 'POST /admin/api/printers/{id:[0-9]+}/' . $verb;
            $this->assertArrayHasKey($key, $routes);
            $this->assertSame($class, $routes[$key]);
        }
    }
}
