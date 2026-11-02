<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Printers\DeletePrinter;
use Application\Actions\Admin\Api\Printers\DiscardJobs;
use Application\Actions\Admin\Api\Printers\RetryJobs as RetryPrinterJobs;
use Application\Actions\Admin\Api\PrintQueue\CancelJob;
use Application\Actions\Admin\Api\PrintQueue\ClearPrinted;
use Application\Actions\Admin\Api\PrintQueue\ListJobs;
use Application\Actions\Admin\Api\PrintQueue\MoveJob;
use Application\Actions\Admin\Api\PrintQueue\PrintAgain;
use Application\Actions\Admin\Api\PrintQueue\QueueSupport;
use Application\Actions\Admin\Api\PrintQueue\RetryAllFailed;
use Application\Actions\Admin\Api\PrintQueue\RetryJob;
use Application\Actions\Sdp;
use Application\Services\LogThrottle;
use DateTimeImmutable;
use DateTimeZone;
use DI\Container;
use DI\ContainerBuilder;
use Doctrine\ORM\EntityManager;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Entities\User;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintJobsRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\PrinterHealth;
use Domain\Services\PrintJobRetention;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\ApiTestCase;
use Tests\Support\QueryLog;

/**
 * The queue page's write API: `POST /admin/api/print-jobs/{id}/retry|cancel|move|print-again`, `retry-all` and
 * `clear-printed` (spec 2026-11-02-print-queue-page 1.6, 1.7, claims 2, 3, 4, 4b, 4c, 10), and the Printers page's
 * Discard, which is now a cancel.
 *
 * **Every claim is read back off the `print_jobs` row**, raw, never off the response the action chose to send, and
 * every claim about a row that must NOT have moved compares the whole raw row before and after - cancelled columns
 * included.
 *
 * **The populations are made not to coincide.** "Stranded" (old by AGE) and "the printer is offline" are different
 * facts, and a fixture where they travel together cannot tell a rule on one from a rule on the other. So the stranded
 * jobs below sit under a printer that is HEALTHY (`PrinterHealth::SEEN`, asserted in the fixture), and the retryable ones
 * under a printer that has NEVER been seen. Likewise "in flight" is built on both sides of the 60-second line, a
 * failed job with a fresh hand-out stamp is not in flight, and a job created long ago but printed an hour ago is kept
 * by retention where one created and printed long ago is not.
 *
 * Retry-all and Clear-printed act on the whole TABLE, which holds the owner's live rows (37 failed, 1 pending): every
 * count is therefore a difference from a baseline read before seeding, and everything runs inside DatabaseTestCase's
 * rolled-back transaction, printers as `label-<8 hex>`.
 *
 * **A container of its own.** The actions read the signed-in user from the 'SessionUser' entry, which PHP-DI resolves
 * once and caches, so each test builds a container that shares its EntityManager and signs in before first use.
 */
final class PrintQueueWriteApiTest extends ApiTestCase
{
    private const WHO = 'Queue Tester';

    private Container $own;
    private bool $hadKey;
    private mixed $originalKey;
    private string $throttleDir;

    protected function setUp(): void
    {
        parent::setUp();
        // A developer's app/.env may carry a key, which would turn the device polls below into refusals.
        $this->hadKey = array_key_exists('PRINTER_ENDPOINT_KEY', $_ENV);
        $this->originalKey = $_ENV['PRINTER_ENDPOINT_KEY'] ?? null;
        unset($_ENV['PRINTER_ENDPOINT_KEY']);
        $this->throttleDir = sys_get_temp_dir() . '/sop-throttle-test-' . bin2hex(random_bytes(6));
        $this->signIn(self::WHO);
    }

    protected function tearDown(): void
    {
        if ($this->hadKey) {
            $_ENV['PRINTER_ENDPOINT_KEY'] = $this->originalKey;
        } else {
            unset($_ENV['PRINTER_ENDPOINT_KEY']);
        }
        @unlink($this->throttleDir . '/printer-log-throttle.log');
        @rmdir($this->throttleDir);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- fixtures

    private function signIn(string $fullName): User
    {
        $user = StaffEntitiesTest::makeUser($this->em, $fullName, 'queue-' . bin2hex(random_bytes(4)) . '@example.test');
        $_SESSION['user'] = $user;

        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../app/settings.php')($builder);
        (require __DIR__ . '/../../app/dependencies.php')($builder);
        $this->own = $builder->build();
        $this->own->set(EntityManager::class, $this->em);

        return $user;
    }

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

    /** A printer that polled seconds ago: `seen`, so a job stranded under it is stranded by AGE and by nothing else. */
    private function healthyPrinter(): Printer
    {
        $printer = $this->printer(true, '-10 seconds');
        $this->assertSame(PrinterHealth::SEEN, PrinterHealth::of($printer, $this->now()), 'fixture: the printer is healthy');

        return $printer;
    }

    /** A printer nothing has ever heard from: a job under it that is YOUNG is retryable all the same. */
    private function silentPrinter(): Printer
    {
        $printer = $this->printer();
        $this->assertSame(PrinterHealth::NEVER_SEEN, PrinterHealth::of($printer, $this->now()), 'fixture: the printer never polled');

        return $printer;
    }

    /**
     * A job on a printer NAME. `failed` goes through `markFailed()`; `cancelled` is a pending job cancelled at
     * `$cancelledAt`; `$failedAt = 'never'` leaves the stamp NULL like the 37 backlog rows.
     */
    private function job(
        string $printerName,
        PrintJobStatus $status,
        string $createdAt = '-1 hour',
        ?string $lastAttempted = null,
        int $attempts = 0,
        ?string $error = null,
        ?string $title = null,
        string $cancelledAt = 'now',
        ?string $failedAt = null,
    ): PrintJob {
        $job = new PrintJob();
        $job->setPrinter($printerName);
        $job->setXml('<epos-print>' . bin2hex(random_bytes(6)) . '</epos-print>');
        $job->setCreatedAt($this->now($createdAt));
        $job->setAttempts($attempts);
        $job->setLastAttemptedAt($lastAttempted === null ? null : $this->now($lastAttempted));
        $job->setError($error);
        $job->setTitle($title);
        if ($status === PrintJobStatus::failed) {
            $job->markFailed($this->now($createdAt));
        } elseif ($status === PrintJobStatus::cancelled) {
            $job->setStatus(PrintJobStatus::pending);
            $job->cancel('someone', $this->now($cancelledAt));
        } else {
            $job->setStatus($status);
        }
        $this->em->persist($job);
        $this->em->flush();
        if ($status === PrintJobStatus::failed && $failedAt === 'never') {
            $this->em->getConnection()->executeStatement('UPDATE print_jobs SET failed_at = NULL WHERE id = ?', [$job->getId()]);
        }

        return $job;
    }

    /** A job the device was handed `$handedOut` ago and has not answered: pending, one attempt. */
    private function handedOut(string $printerName, string $handedOut): PrintJob
    {
        return $this->job($printerName, PrintJobStatus::pending, '-2 hours', $handedOut, 1);
    }

    // ---------------------------------------------------------------- raw reads

    private function row(int $id): array|false
    {
        return $this->em->getConnection()->fetchAssociative(
            'SELECT id, created_at, printer, status, xml, attempts, last_attempted_at, error, failed_at, title, created_by,
                    cancelled_at, cancelled_by
               FROM print_jobs WHERE id = ?',
            [$id]
        );
    }

    /** @param int[] $ids @return array<int, array|false> */
    private function rows(array $ids): array
    {
        return array_map(fn ($id) => $this->row($id), $ids);
    }

    private function tally(string $where = 'TRUE', array $params = []): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM print_jobs WHERE ' . $where, $params);
    }

    private function ids(PrintJob ...$jobs): array
    {
        return array_map(fn (PrintJob $j) => $j->getId(), $jobs);
    }

    // ---------------------------------------------------------------- the endpoints

    /**
     * POST to a write action; `$id` null for the two fixed sub-paths.
     *
     * @return array{0: int, 1: array}
     */
    private function act(string $class, string $verb, ?int $id, ?array $body = [], string $query = ''): array
    {
        $path = '/admin/api/print-jobs' . ($id === null ? '/' . $verb : '/' . $id . '/' . $verb) . $query;
        $request = (new ServerRequestFactory())->createServerRequest('POST', $path);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $response = $this->own->get($class)($request, new Response(), $id === null ? [] : ['id' => (string) $id]);

        return [$response->getStatusCode(), $this->json($response)];
    }

    private function retry(PrintJob $job): array
    {
        return $this->act(RetryJob::class, 'retry', $job->getId());
    }

    private function cancel(PrintJob $job, string $query = ''): array
    {
        return $this->act(CancelJob::class, 'cancel', $job->getId(), [], $query);
    }

    private function move(PrintJob $job, mixed $printer): array
    {
        return $this->act(MoveJob::class, 'move', $job->getId(), ['printer' => $printer instanceof Printer ? $printer->getId() : $printer]);
    }

    /** Clear printed, as the dialog posts it: `before` is the instant the confirmation was drawn at (default: after everything seeded). */
    private function clear(mixed $before = 'default'): array
    {
        $body = $before === 'default' ? ['before' => $this->now('+1 minute')->format(DATE_ATOM)] : ($before === null ? [] : ['before' => $before]);

        return $this->act(ClearPrinted::class, 'clear-printed', null, $body);
    }

    private function again(PrintJob $job): array
    {
        return $this->act(PrintAgain::class, 'print-again', $job->getId());
    }

    private function assertConflict(array $result, string $state, string $why): void
    {
        [$status, $body] = $result;
        $this->assertSame(409, $status, $why);
        $this->assertSame('conflict', $body['error']['code'], $why);
        $this->assertSame($state, $body['error']['fields']['status'], "$why: the state is named");
    }

    // ---------------------------------------------------------------- Retry (claim 2)

    public function test_retry_is_offered_only_where_it_can_work(): void
    {
        $healthy = $this->healthyPrinter();
        $silent = $this->silentPrinter();
        // Young under a printer nobody has heard from: retryable. Old under a printer that is fine: not.
        $young = $this->job($silent->getName(), PrintJobStatus::failed, '-47 hours', '-47 hours', 5, 'device said no');
        $stranded = $this->job($healthy->getName(), PrintJobStatus::failed, '-49 hours', '-49 hours', 5, 'device said no');
        $strandedBefore = $this->row($stranded->getId());

        [$status, $body] = $this->retry($young);

        $this->assertSame(200, $status);
        $row = $this->row($young->getId());
        $this->assertSame('pending', $row['status']);
        $this->assertSame(0, (int) $row['attempts'], 'attempts are reset');
        $this->assertNull($row['last_attempted_at']);
        $this->assertNull($row['error']);
        $this->assertNull($row['failed_at']);
        $this->assertSame($young->getXml(), $row['xml']);
        $this->assertSame('pending', $body['job']['status']);
        $this->assertSame($young->getId(), $body['job']['id']);

        $this->assertConflict($this->retry($stranded), 'stranded', 'a stranded failure');
        $this->assertSame($strandedBefore, $this->row($stranded->getId()), 'a refused retry changes nothing, down to every column');
    }

    public function test_retry_draws_the_line_at_the_stranding_bound(): void
    {
        $printer = $this->healthyPrinter();
        $inside = $this->job($printer->getName(), PrintJobStatus::failed, '-47 hours -40 minutes');
        $outside = $this->job($printer->getName(), PrintJobStatus::failed, '-48 hours -20 minutes');

        $this->assertSame(200, $this->retry($inside)[0]);
        $this->assertSame(409, $this->retry($outside)[0]);
        $this->assertSame('pending', $this->row($inside->getId())['status']);
        $this->assertSame('failed', $this->row($outside->getId())['status']);
    }

    public function test_retry_requeues_nothing_that_is_not_failed(): void
    {
        $printer = $this->healthyPrinter();
        $inFlight = $this->handedOut($printer->getName(), '-10 seconds');
        $waiting = $this->job($printer->getName(), PrintJobStatus::pending, '-1 hour', '-5 minutes', 2, 'earlier');
        $done = $this->job($printer->getName(), PrintJobStatus::completed, '-1 hour', '-1 hour', 1);
        $cancelled = $this->job($printer->getName(), PrintJobStatus::cancelled);
        $expected = ['printing', 'pending', 'completed', 'cancelled'];

        foreach ([$inFlight, $waiting, $done, $cancelled] as $i => $job) {
            $before = $this->row($job->getId());
            $this->assertConflict($this->retry($job), $expected[$i], "retry on a {$expected[$i]} job");
            $this->assertSame($before, $this->row($job->getId()), "the {$expected[$i]} job is untouched");
        }
    }

    public function test_an_action_on_an_unknown_job_is_not_found_and_writes_nothing(): void
    {
        $before = $this->tally();

        foreach ([[RetryJob::class, 'retry'], [CancelJob::class, 'cancel'], [PrintAgain::class, 'print-again']] as [$class, $verb]) {
            foreach ([999999999, 0] as $id) {
                [$status, $body] = $this->act($class, $verb, $id);
                $this->assertSame(404, $status, "$verb $id");
                $this->assertSame('not_found', $body['error']['code']);
            }
            // One past int4: a 404, not a PostgreSQL 22003.
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/x')->withParsedBody([]);
            $response = $this->own->get($class)($request, new Response(), ['id' => '99999999999999999999']);
            $this->assertSame(404, $response->getStatusCode(), "$verb past int4");
        }
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/x')->withParsedBody(['printer' => 1]);
        $this->assertSame(404, $this->own->get(MoveJob::class)($request, new Response(), ['id' => '999999999'])->getStatusCode());
        $this->assertSame($before, $this->tally());
    }

    // ---------------------------------------------------------------- in flight (claim 4b)

    public function test_nothing_moves_or_cancels_a_job_in_flight(): void
    {
        $printer = $this->healthyPrinter();
        $target = $this->printer();

        // Both sides of the 60 s line, for each verb (a success consumes its row).
        foreach (['cancel' => fn ($j) => $this->cancel($j), 'move' => fn ($j) => $this->move($j, $target)] as $verb => $do) {
            $inside = $this->handedOut($printer->getName(), '-50 seconds');
            $past = $this->handedOut($printer->getName(), '-70 seconds');
            $insideBefore = $this->row($inside->getId());

            $this->assertConflict($do($inside), 'printing', "$verb inside the withhold");
            $this->assertSame($insideBefore, $this->row($inside->getId()), "$verb refused: the row is byte-identical");

            $this->assertSame(200, $do($past)[0], "$verb past the withhold");
            $this->assertSame($verb === 'cancel' ? 'cancelled' : 'pending', $this->row($past->getId())['status']);
        }
    }

    public function test_in_flight_is_a_pending_only_state(): void
    {
        $printer = $this->healthyPrinter();
        // A FAILED job with a hand-out stamp five seconds old: nothing is printing it, so it cancels and moves.
        $failedRecently = $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour', '-5 seconds', 5, 'x');
        $failedToo = $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour', '-5 seconds', 5, 'x');
        // And a pending job nobody has handed out (no stamp) however fresh.
        $fresh = $this->job($printer->getName(), PrintJobStatus::pending, '-1 second');
        $target = $this->printer();

        $this->assertSame(200, $this->cancel($failedRecently)[0]);
        $this->assertSame(200, $this->move($failedToo, $target)[0]);
        $this->assertSame(200, $this->cancel($fresh)[0]);
    }

    public function test_the_withhold_is_judged_on_the_database_row_not_on_what_the_unit_of_work_holds(): void
    {
        $printer = $this->healthyPrinter();
        $target = $this->printer();
        // Held in the identity map as a pending job nobody has been handed...
        $cancelling = $this->job($printer->getName(), PrintJobStatus::pending, '-2 hours');
        $moving = $this->job($printer->getName(), PrintJobStatus::pending, '-2 hours');
        // ...and then a device claims both, as `claim()` does: a raw UPDATE the entities know nothing about.
        $this->em->getConnection()->executeStatement(
            'UPDATE print_jobs SET attempts = 1, last_attempted_at = ? WHERE id IN (?, ?)',
            [$this->now('-5 seconds')->format('Y-m-d H:i:sP'), $cancelling->getId(), $moving->getId()]
        );
        $before = $this->rows([$cancelling->getId(), $moving->getId()]);

        $this->assertConflict($this->cancel($cancelling), 'printing', 'cancel sees the claim');
        $this->assertConflict($this->move($moving, $target), 'printing', 'move sees the claim');
        $this->assertSame($before, $this->rows([$cancelling->getId(), $moving->getId()]));
    }

    public function test_retry_all_judges_the_database_row_and_leaves_a_job_the_device_just_completed(): void
    {
        $printer = $this->healthyPrinter();
        $job = $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour', '-1 hour', 5, 'x');
        // The device's late success lands after the entity was loaded.
        $this->em->getConnection()->executeStatement("UPDATE print_jobs SET status = 'completed', error = NULL WHERE id = ?", [$job->getId()]);
        $before = $this->row($job->getId());

        [, $body] = $this->act(RetryAllFailed::class, 'retry-all', null);

        $this->assertSame($before, $this->row($job->getId()), 'a printed job is not re-pended into a second print');
        $this->assertSame('completed', $this->row($job->getId())['status']);
        $this->assertArrayHasKey('retried', $body);
    }

    public function test_the_job_rows_are_read_under_a_lock(): void
    {
        // The row lock is what serialises a write against the device's claim(). A second connection cannot see this
        // test's uncommitted rows, so the one thing that can be pinned is that the SELECT asks for it. The logging
        // EntityManager shares the test's PDO handle, which is already inside the test transaction; the connection is
        // told so, because Doctrine refuses a pessimistic lock outside one.
        $log = new QueryLog($this->em);
        $logging = $log->em();
        (new ReflectionProperty($logging->getConnection(), 'transactionNestingLevel'))->setValue($logging->getConnection(), 1);
        $support = new QueueSupport(
            $logging->getRepository(PrintJob::class),
            $logging,
            new PrintJobRetention($logging),
            $this->own->get(ListJobs::class),
        );
        $job = $this->job($this->healthyPrinter()->getName(), PrintJobStatus::failed);

        $this->assertNotNull($support->lockedJob($job->getId()));
        $this->assertNotEmpty($support->lockedFailed());

        $locking = array_values(array_filter($log->selects(), fn ($sql) => str_contains($sql, 'FOR UPDATE')));
        $this->assertCount(2, $locking, "both reads lock:\n" . $log->dump());
    }

    // ---------------------------------------------------------------- Cancel (claim 3)

    public function test_cancel_never_deletes_and_records_who(): void
    {
        $printer = $this->healthyPrinter();
        $pending = $this->job($printer->getName(), PrintJobStatus::pending, '-3 days', '-2 days', 2, 'jammed', 'Κουζίνα · Τραπέζι 7');
        $failed = $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour', '-1 hour', 5, 'device said no');
        $total = $this->tally();

        foreach ([$pending, $failed] as $job) {
            $before = $this->row($job->getId());
            $asked = $this->now();

            [$status, $body] = $this->cancel($job);

            $this->assertSame(200, $status);
            $answered = $this->now();
            $after = $this->row($job->getId());
            $this->assertNotFalse($after, 'cancel never deletes');
            $this->assertSame('cancelled', $after['status']);
            $this->assertSame(self::WHO, $after['cancelled_by'], 'the session user is recorded');
            $at = new DateTimeImmutable($after['cancelled_at']);
            $this->assertGreaterThanOrEqual($asked->getTimestamp(), $at->getTimestamp());
            $this->assertLessThanOrEqual($answered->getTimestamp(), $at->getTimestamp());
            foreach (['xml', 'error', 'attempts', 'printer', 'created_at', 'last_attempted_at', 'failed_at', 'title'] as $kept) {
                $this->assertSame($before[$kept], $after[$kept], "$kept is the evidence and is kept");
            }
            $this->assertSame('cancelled', $body['job']['status']);
            $this->assertSame(self::WHO, $body['job']['cancelledBy']);
        }
        $this->assertSame($total, $this->tally(), 'no row was deleted');
    }

    public function test_cancelled_by_is_read_from_the_session_at_call_time_not_from_a_cached_container_entry(): void
    {
        // Same ordering as a token request: the container's 'SessionUser' is resolved while nobody is in $_SESSION, PHP-DI
        // caches that NULL, and the user arrives afterwards. The actor must still be the user.
        unset($_SESSION['user']);
        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../app/settings.php')($builder);
        (require __DIR__ . '/../../app/dependencies.php')($builder);
        $this->own = $builder->build();
        $this->own->set(EntityManager::class, $this->em);
        $this->assertNull($this->own->get('SessionUser'));
        $this->own->get(QueueSupport::class);

        $_SESSION['user'] = StaffEntitiesTest::makeUser($this->em, 'Late Canceller', 'queue-' . bin2hex(random_bytes(4)) . '@example.test');
        $this->assertNull($this->own->get('SessionUser'), 'the cached entry is stale');
        $job = $this->job($this->healthyPrinter()->getName(), PrintJobStatus::failed);

        $this->cancel($job);

        $this->assertSame('Late Canceller', $this->row($job->getId())['cancelled_by']);
    }

    public function test_the_conflict_names_a_failed_job_by_the_chips_word(): void
    {
        $failed = $this->job($this->healthyPrinter()->getName(), PrintJobStatus::failed);

        $refusal = $this->own->get(QueueSupport::class)->wrongState($failed, $this->now());
        $body = json_decode((string) $refusal->respond(new Response())->getBody(), true);

        $this->assertSame('Η ενέργεια δεν είναι δυνατή: η εργασία είναι «Απέτυχε»', $body['error']['message']);
    }

    public function test_cancelled_by_is_the_full_name_cut_to_its_column(): void
    {
        $this->signIn(str_repeat('Ω', 70));
        $job = $this->job($this->healthyPrinter()->getName(), PrintJobStatus::failed);

        $this->cancel($job);

        $this->assertSame(str_repeat('Ω', 64), $this->row($job->getId())['cancelled_by'], 'cut by characters, not bytes');
    }

    public function test_the_backlog_rows_cancel_cleanly(): void
    {
        // The install's 37: months old, five attempts, a device error, and `failed_at` NULL because nothing recorded it.
        $printer = $this->healthyPrinter();
        $job = $this->job($printer->getName(), PrintJobStatus::failed, '-150 days', '-150 days', 5, 'gave up', failedAt: 'never');
        $this->assertNull($this->row($job->getId())['failed_at']);
        $failedBefore = $this->tally("status = 'failed'");
        $cancelledBefore = $this->tally("status = 'cancelled'");

        [$status, $body] = $this->cancel($job, '?chip=cancelled');

        $this->assertSame(200, $status);
        $row = $this->row($job->getId());
        $this->assertSame('cancelled', $row['status']);
        $this->assertSame('gave up', $row['error']);
        $this->assertNull($row['failed_at'], 'the NULL is kept: nothing recorded when it failed');
        $this->assertSame($failedBefore - 1, $body['counts']['failed']);
        $this->assertSame($cancelledBefore + 1, $body['counts']['cancelled']);
        $this->assertContains($job->getId(), array_column($body['jobs'], 'id'), 'it is on the Cancelled chip now');
    }

    public function test_an_action_on_a_stale_row_answers_conflict(): void
    {
        $printer = $this->healthyPrinter();
        $done = $this->job($printer->getName(), PrintJobStatus::completed, '-1 hour', '-1 hour', 1);
        $cancelled = $this->job($printer->getName(), PrintJobStatus::cancelled);
        $target = $this->printer();
        $doneBefore = $this->row($done->getId());
        $cancelledBefore = $this->row($cancelled->getId());

        // A tab that still showed these as cancellable: the device printed one, someone else cancelled the other.
        $result = $this->cancel($done);
        $this->assertConflict($result, 'completed', 'cancel on a printed job');
        $this->assertStringContainsString('Εκτυπώθηκε', $result[1]['error']['message'], 'the state is named in words too');
        $result = $this->cancel($cancelled);
        $this->assertConflict($result, 'cancelled', 'a second cancel');
        $this->assertStringContainsString('Ακυρώθηκε', $result[1]['error']['message']);
        $this->assertConflict($this->move($done, $target), 'completed', 'move a printed job');
        $this->assertConflict($this->move($cancelled, $target), 'cancelled', 'move a cancelled job');

        $this->assertSame($doneBefore, $this->row($done->getId()));
        $this->assertSame($cancelledBefore, $this->row($cancelled->getId()), 'who cancelled it, and when, is not overwritten');
    }

    // ---------------------------------------------------------------- Move (claims 2, 4)

    public function test_move_requeues_onto_the_target_in_one_transaction(): void
    {
        $from = $this->silentPrinter();
        $target = $this->printer();
        $failed = $this->job($from->getName(), PrintJobStatus::failed, '-5 hours', '-5 hours', 5, 'cover open', 'Μπαρ · Τραπέζι 3');
        $waiting = $this->job($from->getName(), PrintJobStatus::pending, '-5 hours', '-5 minutes', 2, 'earlier try');
        $before = $this->rows([$failed->getId(), $waiting->getId()]);

        foreach ([$failed, $waiting] as $i => $job) {
            [$status, $body] = $this->move($job, $target);

            $this->assertSame(200, $status);
            $after = $this->row($job->getId());
            $this->assertSame($target->getName(), $after['printer'], 'addressed to the target by NAME');
            $this->assertSame('pending', $after['status']);
            $this->assertSame(0, (int) $after['attempts']);
            $this->assertNull($after['last_attempted_at']);
            $this->assertNull($after['error']);
            $this->assertNull($after['failed_at']);
            foreach (['xml', 'created_at', 'title', 'created_by'] as $kept) {
                $this->assertSame($before[$i][$kept], $after[$kept], "$kept travels with the job");
            }
            $this->assertSame($target->getName(), $body['job']['printer']);
        }
    }

    public function test_a_moved_job_is_one_the_target_is_handed(): void
    {
        $from = $this->silentPrinter();
        $target = $this->printer();
        $job = $this->job($from->getName(), PrintJobStatus::failed, '-3 hours', '-3 hours', 5, 'x');

        $this->move($job, $target);
        $this->em->clear();

        $next = $this->own->get(PrintJobsRepository::class)->nextFor($target->getName(), $this->now());
        $this->assertNotNull($next, 'the move did something: the target\'s next poll is handed this job');
        $this->assertSame($job->getId(), $next->getId());
        $this->assertNull($this->own->get(PrintJobsRepository::class)->nextFor($from->getName(), $this->now()), 'and the old printer is not');
    }

    public function test_move_refuses_a_stranded_job_even_to_a_healthy_printer(): void
    {
        // Stranded by AGE; both printers are healthy, so nothing but the job's age can be what refuses it.
        $from = $this->healthyPrinter();
        $target = $this->healthyPrinter();
        $failed = $this->job($from->getName(), PrintJobStatus::failed, '-49 hours', '-49 hours', 5, 'x');
        $pending = $this->job($from->getName(), PrintJobStatus::pending, '-49 hours');
        $backlog = $this->job($from->getName(), PrintJobStatus::failed, '-150 days', '-150 days', 5, 'x', failedAt: 'never');
        $inside = $this->job($from->getName(), PrintJobStatus::failed, '-47 hours -40 minutes');
        $outside = $this->job($from->getName(), PrintJobStatus::failed, '-48 hours -20 minutes');

        foreach ([$failed, $pending, $backlog, $outside] as $job) {
            $before = $this->row($job->getId());
            $this->assertConflict($this->move($job, $target), 'stranded', 'a stranded job');
            $this->assertSame($before, $this->row($job->getId()), 'a refused move changes nothing');
        }
        $this->assertSame(200, $this->move($inside, $target)[0], 'twenty minutes inside the bound still moves');
        $this->assertSame($target->getName(), $this->row($inside->getId())['printer']);
    }

    public function test_move_refuses_an_unusable_target_and_changes_nothing(): void
    {
        $from = $this->silentPrinter();
        $own = $from;
        $parked = $this->printer(false);
        $stale = $this->printer();
        $job = $this->job($from->getName(), PrintJobStatus::failed, '-2 hours', '-2 hours', 5, 'x');
        $before = $this->row($job->getId());

        [$status, $body] = $this->move($job, $parked);
        $this->assertSame(422, $status, 'a parked printer');
        $this->assertSame('validation', $body['error']['code']);
        $this->assertArrayHasKey('printer', $body['error']['fields']);

        [$status, $body] = $this->move($job, $own);
        $this->assertSame(422, $status, 'the job\'s own printer');
        $this->assertArrayHasKey('printer', $body['error']['fields']);

        [$status, $body] = $this->move($job, 999999999);
        $this->assertSame(404, $status, 'a printer that does not exist');
        $this->assertSame('not_found', $body['error']['code']);

        foreach ([null, 0, 'abc', '', [], -3] as $garbage) {
            $this->assertSame(422, $this->move($job, $garbage)[0], var_export($garbage, true));
        }
        $this->assertSame(400, $this->act(MoveJob::class, 'move', $job->getId(), null)[0], 'no JSON body');
        $this->assertSame(422, $this->act(MoveJob::class, 'move', $job->getId(), [])[0], 'a body with no printer');

        // The target is read again inside the transaction: parked in the database since the entity was loaded.
        $this->em->getConnection()->executeStatement('UPDATE printers SET is_active = FALSE WHERE id = ?', [$stale->getId()]);
        $this->assertSame(422, $this->move($job, $stale)[0], 'the move sees the printer as the database has it');

        $this->assertSame($before, $this->row($job->getId()), 'seven refusals, no change');
    }

    public function test_the_move_target_is_the_printer_with_that_id(): void
    {
        $from = $this->silentPrinter();
        $first = $this->printer();
        $second = $this->printer();
        $job = $this->job($from->getName(), PrintJobStatus::failed, '-2 hours', '-2 hours', 5, 'x');

        // A numeric string, as a client may send it.
        $this->assertSame(200, $this->move($job, (string) $second->getId())[0]);

        $this->assertSame($second->getName(), $this->row($job->getId())['printer']);
        $this->assertNotSame($first->getName(), $this->row($job->getId())['printer']);
    }

    public function test_a_job_whose_printer_has_gone_can_still_be_moved(): void
    {
        // The job holds a NAME and no foreign key: "differs from its own printer" is a comparison of names, and a name
        // no printer has differs from every printer.
        $target = $this->printer();
        $job = $this->job('label-' . bin2hex(random_bytes(4)), PrintJobStatus::failed, '-2 hours', '-2 hours', 5, 'x');

        $this->assertSame(200, $this->move($job, $target)[0]);
        $this->assertSame($target->getName(), $this->row($job->getId())['printer']);
    }

    // ---------------------------------------------------------------- the late device success (claim 4c)

    public function test_a_late_device_success_beats_a_cancel(): void
    {
        $printer = $this->healthyPrinter();
        // Handed out two minutes ago and never answered: past the withhold, so the owner can cancel it.
        $job = $this->handedOut($printer->getName(), '-2 minutes');
        [$status] = $this->cancel($job);
        $this->assertSame(200, $status);
        $cancelled = $this->row($job->getId());
        $this->assertSame('cancelled', $cancelled['status']);

        $logs = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($logs);
        $sdp = new Sdp(
            $this->container->get(PrintJobsRepository::class),
            $this->container->get(PrintersRepository::class),
            $logger,
            new LogThrottle($this->throttleDir),
        );
        $poll = fn (array $body): ResponseInterface => $sdp(
            (new ServerRequestFactory())->createServerRequest('POST', '/printers/sdp')->withParsedBody($body),
            new Response(),
            []
        );

        // Today's behaviour, unedited: the queue does not hand a cancelled job out...
        $this->assertSame('', (string) $poll(['ConnectionType' => 'GetRequest', 'ID' => $printer->getName()])->getBody());

        // ...but the paper may already exist, and the device's success wins.
        $file = '<?xml version="1.0" encoding="utf-8"?><PrintResponseInfo Version="2.00"><ePOSPrint><Parameter><devid>local_printer</devid>'
            . '<printjobid>' . $job->getId() . '</printjobid></Parameter><PrintResponse><response success="true"/></PrintResponse></ePOSPrint></PrintResponseInfo>';
        $this->assertSame(200, $poll(['ConnectionType' => 'SetResponse', 'ResponseFile' => $file, 'ID' => $printer->getName()])->getStatusCode());

        $after = $this->row($job->getId());
        $this->assertSame('completed', $after['status'], 'the device printed it');
        $this->assertSame($cancelled['cancelled_at'], $after['cancelled_at'], 'and the cancel is still on record');
        $this->assertSame(self::WHO, $after['cancelled_by']);
        $this->assertNull($after['error']);
        $this->assertSame($cancelled['xml'], $after['xml']);
    }

    // ---------------------------------------------------------------- Print again

    public function test_print_again_is_a_new_row(): void
    {
        $printer = $this->healthyPrinter();
        $done = $this->job($printer->getName(), PrintJobStatus::completed, '-2 hours', '-2 hours', 1, null, 'Κουζίνα · Τραπέζι 7');
        $cancelled = $this->job($printer->getName(), PrintJobStatus::cancelled, '-3 hours', null, 0, 'was jammed', 'Μπαρ · Τραπέζι 2');
        $this->em->getConnection()->executeStatement("UPDATE print_jobs SET created_by = 'Someone Else' WHERE id IN (?, ?)", [$done->getId(), $cancelled->getId()]);
        $total = $this->tally();

        foreach ([$done, $cancelled] as $original) {
            $originalBefore = $this->row($original->getId());
            $asked = $this->now();

            [$status, $body] = $this->again($original);

            $this->assertSame(201, $status);
            $new = $this->row($body['job']['id']);
            $this->assertNotFalse($new);
            $this->assertNotSame($original->getId(), $new['id']);
            $this->assertSame($original->getId(), $body['fromJobId']);
            $this->assertSame($printer->getName(), $new['printer']);
            $this->assertSame($originalBefore['xml'], $new['xml']);
            $this->assertSame($originalBefore['title'], $new['title']);
            $this->assertSame('pending', $new['status']);
            $this->assertSame(0, (int) $new['attempts']);
            $this->assertNull($new['last_attempted_at']);
            $this->assertNull($new['error']);
            $this->assertNull($new['failed_at']);
            $this->assertNull($new['cancelled_at']);
            $this->assertNull($new['cancelled_by']);
            $this->assertSame(self::WHO, $new['created_by'], 'the session user, not the original\'s creator');
            $this->assertGreaterThanOrEqual($asked->getTimestamp(), (new DateTimeImmutable($new['created_at']))->getTimestamp(), 'created now');
            $this->assertSame($originalBefore, $this->row($original->getId()), 'history is not rewritten');
        }
        $this->assertSame($total + 2, $this->tally(), 'exactly one new row each');
    }

    public function test_print_again_is_only_for_finished_jobs(): void
    {
        $printer = $this->healthyPrinter();
        $total = null;
        foreach ([
            'pending' => $this->job($printer->getName(), PrintJobStatus::pending),
            'failed' => $this->job($printer->getName(), PrintJobStatus::failed),
            'printing' => $this->handedOut($printer->getName(), '-5 seconds'),
        ] as $state => $job) {
            $total ??= $this->tally();
            $this->assertConflict($this->again($job), $state, "print again on a $state job");
            $this->assertSame($total, $this->tally(), 'no row was created');
        }
    }

    // ---------------------------------------------------------------- Retry all

    public function test_retry_all_retries_the_retryable_and_counts_the_stranded(): void
    {
        $healthy = $this->healthyPrinter();
        $silent = $this->silentPrinter();
        $liveRetryable = $this->tally("status = 'failed' AND created_at >= ?", [$this->now('-48 hours')->format('Y-m-d H:i:sP')]);
        $liveStranded = $this->tally("status = 'failed'") - $liveRetryable;

        $retryable = [
            $this->job($silent->getName(), PrintJobStatus::failed, '-1 hour', '-1 hour', 5, 'x'),
            $this->job($silent->getName(), PrintJobStatus::failed, '-47 hours -40 minutes', '-47 hours', 5, 'x'),
        ];
        $stranded = [
            $this->job($healthy->getName(), PrintJobStatus::failed, '-49 hours', '-49 hours', 5, 'x'),
            $this->job($healthy->getName(), PrintJobStatus::failed, '-150 days', '-150 days', 5, 'x', failedAt: 'never'),
        ];
        // Everything that is not failed, in every shape the queue holds: none of it may move.
        $others = [
            $this->handedOut($healthy->getName(), '-10 seconds'),
            $this->job($healthy->getName(), PrintJobStatus::pending, '-1 hour'),
            $this->job($healthy->getName(), PrintJobStatus::pending, '-200 days', '-5 minutes', 3, 'jam'),
            $this->job($healthy->getName(), PrintJobStatus::completed, '-1 hour', '-1 hour', 1),
            $this->job($healthy->getName(), PrintJobStatus::cancelled, '-2 hours'),
        ];
        $strandedBefore = $this->rows($this->ids(...$stranded));
        $othersBefore = $this->rows($this->ids(...$others));

        [$status, $body] = $this->act(RetryAllFailed::class, 'retry-all', null);

        $this->assertSame(200, $status);
        $this->assertSame($liveRetryable + 2, $body['retried']);
        $this->assertSame($liveStranded + 2, $body['skippedStranded']);
        foreach ($retryable as $job) {
            $row = $this->row($job->getId());
            $this->assertSame('pending', $row['status']);
            $this->assertSame(0, (int) $row['attempts']);
            $this->assertNull($row['error']);
            $this->assertNull($row['last_attempted_at']);
            $this->assertNull($row['failed_at']);
        }
        $this->assertSame($strandedBefore, $this->rows($this->ids(...$stranded)), 'the stranded are untouched, down to every column');
        $this->assertSame($othersBefore, $this->rows($this->ids(...$others)), 'nothing that was not failed moved');
        $this->assertSame(0, $this->tally("status = 'failed' AND created_at >= ?", [$this->now('-48 hours')->format('Y-m-d H:i:sP')]));
        $this->assertSame($liveStranded + 2, $body['counts']['failed'], 'the payload agrees with the table');
    }

    // ---------------------------------------------------------------- Clear printed (claim 10)

    public function test_clear_printed_deletes_all_completed_and_names_the_count(): void
    {
        $printer = $this->healthyPrinter();
        $completedBefore = $this->tally("status = 'completed'");
        $printedChipBefore = $this->tally("status = 'completed' AND COALESCE(last_attempted_at, created_at) >= ?", [$this->now('-24 hours')->format('Y-m-d H:i:sP')]);

        $completed = [
            $this->job($printer->getName(), PrintJobStatus::completed, '-1 hour', '-1 hour', 1),
            // Outside the 24 h Printed chip but inside retention: the table-wide count includes it.
            $this->job($printer->getName(), PrintJobStatus::completed, '-3 days', '-3 days', 1),
            $this->job($printer->getName(), PrintJobStatus::completed, '-6 days', '-6 days', 1),
            // Past retention: the clear takes it, and the count names it (the prune only follows).
            $this->job($printer->getName(), PrintJobStatus::completed, '-9 days', '-8 days', 1),
        ];
        // A cancelled job the device printed anyway is `completed`, so it goes with the rest.
        $hybrid = $this->job($printer->getName(), PrintJobStatus::cancelled, '-2 hours');
        $this->em->getConnection()->executeStatement("UPDATE print_jobs SET status = 'completed' WHERE id = ?", [$hybrid->getId()]);
        $completed[] = $hybrid;
        $kept = [
            $this->job($printer->getName(), PrintJobStatus::pending, '-200 days'),
            $this->job($printer->getName(), PrintJobStatus::failed, '-200 days', '-200 days', 5, 'x'),
            $this->job($printer->getName(), PrintJobStatus::cancelled, '-1 day', cancelledAt: '-1 day'),
            $this->handedOut($printer->getName(), '-5 seconds'),
        ];
        $keptBefore = $this->rows($this->ids(...$kept));

        [$status, $body] = $this->clear();

        $this->assertSame(200, $status);
        $this->assertSame($completedBefore + 5, $body['deleted'], 'the whole table, not the chip');
        $this->assertGreaterThan($printedChipBefore + 2, $body['deleted'], 'fixture: more than the Printed chip lists');
        $this->assertSame(0, $this->tally("status = 'completed'"));
        foreach ($completed as $job) {
            $this->assertFalse($this->row($job->getId()));
        }
        $this->assertSame($keptBefore, $this->rows($this->ids(...$kept)), 'only completed rows go');
        $this->assertSame(0, $body['counts']['printed']);
    }

    public function test_the_dialogs_number_is_what_clear_printed_deletes(): void
    {
        $printer = $this->healthyPrinter();
        foreach (['-1 hour', '-3 days', '-6 days', '-9 days'] as $age) {
            $this->job($printer->getName(), PrintJobStatus::completed, $age, $age, 1);
        }
        $this->job($printer->getName(), PrintJobStatus::failed, '-2 days', '-2 days', 5, 'x');

        // What the page holds when it draws the dialog: the payload, and its serverNow.
        $payload = $this->own->get(ListJobs::class)->payload('printed');
        $named = $payload['counts']['completedInTable'];
        $this->assertGreaterThan($payload['counts']['printed'], $named, 'fixture: the table holds more than the Printed chip lists');
        $this->assertSame($this->tally("status = 'completed'"), $named, 'the figure is the whole table, any age');

        [$status, $body] = $this->clear($payload['serverNow']);

        $this->assertSame(200, $status);
        $this->assertSame($named, $body['deleted'], 'the number the owner confirmed is the number that died');
        $this->assertSame(0, $this->tally("status = 'completed'"));
        $this->assertSame(0, $body['counts']['completedInTable']);
    }

    public function test_a_job_that_completes_after_the_dialog_was_drawn_is_not_deleted(): void
    {
        $printer = $this->healthyPrinter();
        $before = $this->now('-1 hour');
        $stamp = $before->format('Y-m-d H:i:s.uP');
        $confirmed = $this->job($printer->getName(), PrintJobStatus::completed, '-3 hours', '-2 hours', 1);
        $atTheLine = $this->job($printer->getName(), PrintJobStatus::completed, '-3 hours', '-1 hour', 1);
        $after = $this->job($printer->getName(), PrintJobStatus::completed, '-3 hours', '-30 minutes', 1);
        $afterCreatedOnly = $this->job($printer->getName(), PrintJobStatus::completed, '-10 minutes');
        // Make the line exact for the middle row: its clock IS `before`, and the bound is inclusive.
        $this->em->getConnection()->executeStatement('UPDATE print_jobs SET last_attempted_at = ? WHERE id = ?', [$stamp, $atTheLine->getId()]);
        $survivors = $this->ids($after, $afterCreatedOnly);
        $survivorsBefore = $this->rows($survivors);
        $baseline = $this->tally("status = 'completed' AND COALESCE(last_attempted_at, created_at) <= ?", [$stamp]);

        [, $body] = $this->clear($before->format(DATE_ATOM));

        // DATE_ATOM drops the microseconds, so a row at exactly the stamp may sit a fraction past the posted instant: the
        // line row is the only one allowed to go either way, and the bound itself is pinned by the other three.
        $this->assertContains($body['deleted'], [$baseline, $baseline - 1], 'only the rows at or before the instant the dialog named');
        $this->assertFalse($this->row($confirmed->getId()));
        $this->assertSame($survivorsBefore, $this->rows($survivors), 'completed after the dialog was drawn: not confirmed, not deleted');
    }

    public function test_clear_printed_needs_the_instant_it_was_confirmed_at(): void
    {
        $printer = $this->healthyPrinter();
        $done = $this->job($printer->getName(), PrintJobStatus::completed, '-1 hour', '-1 hour', 1);
        $before = $this->tally("status = 'completed'");

        foreach ([null, '', 'yesterday', '2026-11-02', '2026-11-02T10:00:00', 1762070000, ['x'], true] as $bad) {
            [$status, $body] = $this->clear($bad);
            $this->assertSame(422, $status, var_export($bad, true));
            $this->assertSame('validation', $body['error']['code']);
            $this->assertArrayHasKey('before', $body['error']['fields']);
        }
        $this->assertSame(400, $this->act(ClearPrinted::class, 'clear-printed', null, null)[0], 'no JSON body');
        $this->assertSame($before, $this->tally("status = 'completed'"), 'a bound-less clear never ran');
        $this->assertNotFalse($this->row($done->getId()));
        // With fractional seconds (RFC 3339 extended) is a valid instant too.
        $this->assertSame(200, $this->clear($this->now('+1 minute')->format('Y-m-d\TH:i:s.vP'))[0]);
    }

    // ---------------------------------------------------------------- retention rides on every write

    /**
     * A table of finished rows around the seven-day line, plus pending and failed rows of any age. The first two are the
     * ones a prune takes; the rest it must spare. Returns [gone, kept].
     *
     * @return array{0: PrintJob[], 1: PrintJob[]}
     */
    private function retentionFixture(): array
    {
        $name = $this->healthyPrinter()->getName();
        $gone = [
            $this->job($name, PrintJobStatus::completed, '-9 days', '-8 days', 1),
            $this->job($name, PrintJobStatus::cancelled, '-9 days', cancelledAt: '-8 days'),
        ];
        $kept = [
            // Created long ago but printed yesterday: its seven days run from the print.
            $this->job($name, PrintJobStatus::completed, '-9 days', '-1 day', 1),
            $this->job($name, PrintJobStatus::cancelled, '-9 days', cancelledAt: '-6 days'),
            $this->job($name, PrintJobStatus::pending, '-200 days'),
            $this->job($name, PrintJobStatus::failed, '-200 days', '-200 days', 5, 'x'),
        ];

        return [$gone, $kept];
    }

    public function test_every_write_prunes_in_its_own_transaction(): void
    {
        $actions = [
            'retry' => function () {
                $job = $this->job($this->silentPrinter()->getName(), PrintJobStatus::failed, '-1 hour', '-1 hour', 5, 'x');

                return fn () => $this->retry($job);
            },
            'cancel' => function () {
                $job = $this->job($this->silentPrinter()->getName(), PrintJobStatus::failed, '-1 hour', '-1 hour', 5, 'x');

                return fn () => $this->cancel($job);
            },
            'move' => function () {
                $job = $this->job($this->silentPrinter()->getName(), PrintJobStatus::failed, '-1 hour', '-1 hour', 5, 'x');
                $target = $this->printer();

                return fn () => $this->move($job, $target);
            },
            'print-again' => function () {
                $job = $this->job($this->silentPrinter()->getName(), PrintJobStatus::completed, '-1 hour', '-1 hour', 1);

                return fn () => $this->again($job);
            },
            'retry-all' => fn () => fn () => $this->act(RetryAllFailed::class, 'retry-all', null),
            'clear-printed' => fn () => fn () => $this->clear(),
        ];

        foreach ($actions as $verb => $arrange) {
            [$gone, $kept] = $this->retentionFixture();
            if ($verb === 'clear-printed') {
                // Clearing takes EVERY completed row, retention or not: the recently printed one goes with the rest, and
                // what is asserted of it here is only that the prune did not need it to.
                $gone[] = array_shift($kept);
            }
            $run = $arrange();
            $keptBefore = $this->rows($this->ids(...$kept));

            $status = $run()[0];

            $this->assertContains($status, [200, 201], $verb);
            foreach ($gone as $job) {
                $this->assertFalse($this->row($job->getId()), "$verb pruned the finished row past retention");
            }
            $this->assertSame($keptBefore, $this->rows($this->ids(...$kept)), "$verb spared everything else");
        }
    }

    public function test_a_refused_write_prunes_nothing(): void
    {
        [$gone] = $this->retentionFixture();
        $stranded = $this->job($this->healthyPrinter()->getName(), PrintJobStatus::failed, '-49 hours');

        $this->assertSame(409, $this->retry($stranded)[0]);
        $this->assertSame(409, $this->move($stranded, $this->printer())[0]);
        $this->assertSame(404, $this->act(CancelJob::class, 'cancel', 999999999)[0]);

        foreach ($gone as $job) {
            $this->assertNotFalse($this->row($job->getId()), 'a refusal is a rollback: nothing was written, nothing pruned');
        }
    }

    public function test_a_refusal_rolls_the_transaction_back_and_the_next_write_works(): void
    {
        $connection = $this->em->getConnection();
        $baseline = $connection->getTransactionNestingLevel();
        $stranded = $this->job($this->healthyPrinter()->getName(), PrintJobStatus::failed, '-49 hours');
        $next = $this->job($this->healthyPrinter()->getName(), PrintJobStatus::failed, '-1 hour');
        $target = $this->printer();

        foreach ([
            'stranded retry' => $this->retry($stranded),
            'unknown job' => $this->act(CancelJob::class, 'cancel', 999999999),
            'stranded move' => $this->move($stranded, $target),
        ] as $what => [$status]) {
            $this->assertContains($status, [404, 409], $what);
            $this->assertSame($baseline, $connection->getTransactionNestingLevel(), "$what leaves no transaction open");
        }
        $this->assertSame(200, $this->cancel($next)[0], 'and a write after the refusals still works');
        $this->assertSame($baseline, $connection->getTransactionNestingLevel(), 'a success closes its own too');
    }

    public function test_the_printers_pages_try_again_cannot_undo_a_cancel(): void
    {
        $printer = $this->healthyPrinter();
        $job = $this->job($printer->getName(), PrintJobStatus::failed, '-2 hours', '-2 hours', 5, 'x');
        $this->assertSame(200, $this->cancel($job)[0]);
        $cancelled = $this->row($job->getId());

        $response = $this->own->get(RetryPrinterJobs::class)(
            (new ServerRequestFactory())->createServerRequest('POST', '/x')->withParsedBody([]),
            new Response(),
            ['id' => (string) $printer->getId()]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->json($response)['requeued']);
        $this->assertSame($cancelled, $this->row($job->getId()), 'the cancel stands, down to every column');
    }

    /** A container whose EntityManager logs its SQL, inside the transaction this test already holds. */
    private function loggingContainer(QueryLog $log): Container
    {
        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../app/settings.php')($builder);
        (require __DIR__ . '/../../app/dependencies.php')($builder);
        $container = $builder->build();
        $logging = $log->em();
        $container->set(EntityManager::class, $logging);
        // The logging EntityManager shares the test's PDO handle, which is already inside the test transaction; tell its
        // Connection so, because Doctrine refuses a pessimistic lock outside one. Test-only, brittle against DBAL internals.
        (new ReflectionProperty($logging->getConnection(), 'transactionNestingLevel'))->setValue($logging->getConnection(), 1);

        return $container;
    }

    public function test_the_printers_pages_try_again_reads_its_rows_under_a_lock(): void
    {
        $printer = $this->healthyPrinter();
        $job = $this->job($printer->getName(), PrintJobStatus::failed, '-2 hours', '-2 hours', 5, 'x');
        $log = new QueryLog($this->em);

        $response = $this->loggingContainer($log)->get(RetryPrinterJobs::class)(
            (new ServerRequestFactory())->createServerRequest('POST', '/x')->withParsedBody([]),
            new Response(),
            ['id' => (string) $printer->getId()]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('pending', $this->row($job->getId())['status'], 'and it still retries');
        $locking = array_filter($log->selects(), fn ($sql) => str_contains($sql, 'FOR UPDATE') && str_contains($sql, 'print_jobs'));
        $this->assertNotEmpty($locking, "Try again reads the failed rows FOR UPDATE:\n" . $log->dump());
    }

    public function test_the_printers_a_job_is_aimed_at_are_read_under_a_share_lock(): void
    {
        $printer = $this->printer();
        $log = new QueryLog($this->em);
        $support = $this->loggingContainer($log)->get(QueueSupport::class);

        $this->assertNotNull($support->freshPrinter($printer->getId()));
        $this->assertNotNull($support->freshPrinterNamed($printer->getName()));
        $this->assertNull($support->freshPrinterNamed('label-' . bin2hex(random_bytes(4))));

        $shared = array_filter($log->selects(), fn ($sql) => str_contains($sql, 'FOR SHARE') && str_contains($sql, 'printers'));
        $this->assertCount(3, $shared, "a rename or a delete waits for the move:\n" . $log->dump());
    }

    public function test_a_row_exactly_at_before_is_deleted(): void
    {
        $printer = $this->healthyPrinter();
        $at = $this->now('-1 hour');
        $at = $at->setTime((int) $at->format('H'), (int) $at->format('i'), (int) $at->format('s'));
        $onTheLine = $this->job($printer->getName(), PrintJobStatus::completed, '-3 hours', '-2 hours', 1);
        $justAfter = $this->job($printer->getName(), PrintJobStatus::completed, '-3 hours', '-2 hours', 1);
        $this->em->getConnection()->executeStatement('UPDATE print_jobs SET last_attempted_at = ? WHERE id = ?', [$at->format('Y-m-d H:i:sP'), $onTheLine->getId()]);
        $this->em->getConnection()->executeStatement('UPDATE print_jobs SET last_attempted_at = ? WHERE id = ?', [$at->modify('+1 second')->format('Y-m-d H:i:sP'), $justAfter->getId()]);

        $this->clear($at->format(DATE_ATOM));

        $this->assertFalse($this->row($onTheLine->getId()), 'a row whose clock IS `before` was in the count the owner confirmed, so it dies');
        $this->assertNotFalse($this->row($justAfter->getId()), 'and one second later does not');
    }

    public function test_deleting_a_printer_waits_for_what_is_being_aimed_at_it(): void
    {
        $from = $this->silentPrinter();
        $target = $this->printer();
        $job = $this->job($from->getName(), PrintJobStatus::failed, '-2 hours', '-2 hours', 5, 'x');
        $this->assertSame(200, $this->move($job, $target)[0]);
        $id = $target->getId();

        // The sequential shape of the race: the moved job is already committed onto the printer, so the guard counts it.
        $response = $this->own->get(DeletePrinter::class)(
            (new ServerRequestFactory())->createServerRequest('DELETE', '/x'),
            new Response(),
            ['id' => (string) $id]
        );

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('1', $this->json($response)['error']['fields']['pending']);
        $this->assertNotNull($this->em->getRepository(Printer::class)->find($id));
    }

    public function test_deleting_a_printer_locks_its_row_before_it_counts(): void
    {
        $printer = $this->printer();
        $log = new QueryLog($this->em);

        $response = $this->loggingContainer($log)->get(DeletePrinter::class)(
            (new ServerRequestFactory())->createServerRequest('DELETE', '/x'),
            new Response(),
            ['id' => (string) $printer->getId()]
        );

        $this->assertSame(200, $response->getStatusCode(), 'and it still deletes');
        $sql = $log->sql;
        $lock = null;
        $count = null;
        foreach ($sql as $i => $statement) {
            if ($lock === null && str_contains($statement, 'FOR UPDATE') && str_contains($statement, 'printers')) {
                $lock = $i;
            }
            if ($count === null && str_contains($statement, 'print_jobs') && str_contains($statement, 'SUM(')) {
                $count = $i;
            }
        }
        $this->assertNotNull($lock, "the printer row is read FOR UPDATE:\n" . $log->dump());
        $this->assertNotNull($count, 'the guard counted');
        $this->assertLessThan($count, $lock, 'and the lock comes BEFORE the guard counts');
    }

    public function test_print_again_refuses_a_printer_that_is_parked_or_gone(): void
    {
        $parked = $this->printer(false);
        $gone = 'label-' . bin2hex(random_bytes(4));
        $live = $this->printer();
        $staleParked = $this->printer();
        $onParked = $this->job($parked->getName(), PrintJobStatus::completed, '-1 hour', '-1 hour', 1);
        $onGone = $this->job($gone, PrintJobStatus::cancelled);
        $onLive = $this->job($live->getName(), PrintJobStatus::completed, '-1 hour', '-1 hour', 1);
        $onStale = $this->job($staleParked->getName(), PrintJobStatus::completed, '-1 hour', '-1 hour', 1);
        // Parked in the database since the entity was loaded: the check sees the row, not the identity map.
        $this->em->getConnection()->executeStatement('UPDATE printers SET is_active = FALSE WHERE id = ?', [$staleParked->getId()]);
        $total = $this->tally();

        foreach ([$onParked, $onGone, $onStale] as $i => $job) {
            [$status, $body] = $this->again($job);
            $this->assertSame(409, $status, "case $i");
            // A state conflict like every other refusal here: the sentence IS the message a toast shows.
            $this->assertSame('conflict', $body['error']['code']);
            $this->assertStringContainsString('«', $body['error']['message'], 'it names the printer');
            $this->assertSame($body['error']['message'], $body['error']['fields']['printer']);
            $this->assertSame($total, $this->tally(), 'a refusal creates nothing');
        }
        $this->assertStringContainsString('ανενεργός', $this->again($onParked)[1]['error']['message']);
        $this->assertStringContainsString('δεν υπάρχει', $this->again($onGone)[1]['error']['message']);

        $this->assertSame(201, $this->again($onLive)[0], 'an active printer still reprints');
        $this->assertSame($total + 1, $this->tally());
    }

    // ---------------------------------------------------------------- the answer

    public function test_every_write_answers_the_refreshed_list_for_the_chip_asked(): void
    {
        $printer = $this->healthyPrinter();
        $job = $this->job($printer->getName(), PrintJobStatus::failed, '-1 hour', '-1 hour', 5, 'x');
        $other = $this->job($printer->getName(), PrintJobStatus::failed, '-2 hours', '-2 hours', 5, 'x');

        [, $body] = $this->cancel($job, '?chip=failed');
        $this->assertSame(['jobs', 'counts', 'printers', 'serverNow', 'job'], array_keys($body));
        $this->assertNotContains($job->getId(), array_column($body['jobs'], 'id'), 'gone from the chip it left');
        $this->assertContains($other->getId(), array_column($body['jobs'], 'id'));

        [, $body] = $this->cancel($other, '?chip=cancelled');
        $this->assertContains($other->getId(), array_column($body['jobs'], 'id'), 'and on the chip it joined');

        // An unknown chip is the default chip, as the read endpoint treats it - never a 422 on a write that succeeded.
        $third = $this->job($printer->getName(), PrintJobStatus::failed, '-3 hours', '-3 hours', 5, 'x');
        [$status, $body] = $this->cancel($third, '?chip=nonsense');
        $this->assertSame(200, $status);
        foreach ($body['jobs'] as $row) {
            $this->assertContains($row['status'], ['pending'], 'the default chip is Pending');
        }
        $this->assertSame($this->tally("status = 'pending'"), $body['counts']['pending']);
    }

    // ---------------------------------------------------------------- the Printers page's Discard, and deleting a printer

    public function test_a_printer_can_be_deleted_once_its_failures_are_discarded(): void
    {
        $printer = $this->printer();
        $stale = [
            $this->job($printer->getName(), PrintJobStatus::failed, '-60 days', '-60 days', 5, 'x'),
            $this->job($printer->getName(), PrintJobStatus::failed, '-90 days', '-90 days', 5, 'x'),
        ];
        $id = $printer->getId();
        $delete = function () use ($id): array {
            $response = $this->own->get(DeletePrinter::class)(
                (new ServerRequestFactory())->createServerRequest('DELETE', '/admin/api/printers/' . $id),
                new Response(),
                ['id' => (string) $id]
            );

            return [$response->getStatusCode(), $this->json($response)];
        };

        [$status, $body] = $delete();
        $this->assertSame(409, $status, 'failures hold the printer');
        $this->assertSame('2', $body['error']['fields']['failed']);

        $discard = $this->own->get(DiscardJobs::class)(
            (new ServerRequestFactory())->createServerRequest('POST', '/admin/api/printers/' . $id)->withParsedBody([]),
            new Response(),
            ['id' => (string) $id]
        );
        $queued = $this->json($discard)['queued'];
        $this->assertSame(['pending' => 0, 'failed' => 0, 'retryable' => 0], $queued, 'the Printers page figures drop to zero');

        // Cancelled rows are neither pending nor failed, so the guard needs no edit to let them through.
        $this->assertSame(200, $delete()[0], 'cancelled rows do not hold a printer');
        $this->assertNull($this->em->getRepository(Printer::class)->find($id));
        foreach ($stale as $job) {
            $this->assertSame('cancelled', $this->row($job->getId())['status'], 'the evidence outlives the printer');
        }
    }

    // ---------------------------------------------------------------- the routes

    public function test_the_six_routes_are_registered_as_posts(): void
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

        foreach ([
            '/admin/api/print-jobs/{id:[0-9]+}/retry' => RetryJob::class,
            '/admin/api/print-jobs/{id:[0-9]+}/cancel' => CancelJob::class,
            '/admin/api/print-jobs/{id:[0-9]+}/move' => MoveJob::class,
            '/admin/api/print-jobs/{id:[0-9]+}/print-again' => PrintAgain::class,
            '/admin/api/print-jobs/retry-all' => RetryAllFailed::class,
            '/admin/api/print-jobs/clear-printed' => ClearPrinted::class,
        ] as $pattern => $class) {
            $this->assertArrayHasKey('POST ' . $pattern, $routes, $pattern);
            $this->assertSame($class, $routes['POST ' . $pattern]);
        }
        $this->assertSame(
            DiscardJobs::class,
            $routes['POST /admin/api/printers/{id:[0-9]+}/discard'],
            'Discard keeps its route and its class'
        );
    }
}
