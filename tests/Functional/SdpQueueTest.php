<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Sdp;
use Application\Services\LogThrottle;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintJobsRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\PrintJobRetry;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * `POST /printers/sdp` (spec 2026-10-29-printer-liveness 1.4): the poll stamp, the queue order, the in-flight window
 * and the failure branch. Every assertion is against a printer and jobs this test seeds itself, under names no real
 * printer has; the install's own queue is live data.
 */
final class SdpQueueTest extends DatabaseTestCase
{
    private bool $hadKey;
    private mixed $originalKey;
    private TestHandler $logs;
    private string $throttleDir;
    private Sdp $action;
    private string $timezone;

    protected function setUp(): void
    {
        parent::setUp();

        // A developer's app/.env may carry a key, which would turn every request below into a refusal.
        $this->hadKey = array_key_exists('PRINTER_ENDPOINT_KEY', $_ENV);
        $this->originalKey = $_ENV['PRINTER_ENDPOINT_KEY'] ?? null;
        unset($_ENV['PRINTER_ENDPOINT_KEY']);

        $this->timezone = date_default_timezone_get();

        $this->logs = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($this->logs);

        $this->throttleDir = sys_get_temp_dir() . '/sop-throttle-test-' . bin2hex(random_bytes(6));
        $this->action = new Sdp(
            $this->container->get(PrintJobsRepository::class),
            $this->container->get(PrintersRepository::class),
            $logger,
            new LogThrottle($this->throttleDir),
        );
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        if ($this->hadKey) {
            $_ENV['PRINTER_ENDPOINT_KEY'] = $this->originalKey;
        } else {
            unset($_ENV['PRINTER_ENDPOINT_KEY']);
        }
        @unlink($this->throttleDir . '/printer-log-throttle.log');
        @rmdir($this->throttleDir);

        parent::tearDown();
    }

    private function printer(): Printer
    {
        $printer = new Printer();
        $printer->setName('label-' . bin2hex(random_bytes(4)));
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        // Printer::setHasReceiptPrinter() assigns a dynamic property, not isReceiptPrinter, so no setter can initialise
        // it, and a flush reads every column and would throw on the uninitialised one.
        (new ReflectionProperty(Printer::class, 'isReceiptPrinter'))->setValue($printer, false);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    private function now(string $modify = 'now'): DateTimeImmutable
    {
        return new DateTimeImmutable($modify, new DateTimeZone('Europe/Athens'));
    }

    private function job(
        Printer|string $printer,
        string $marker,
        string $createdAt = '-1 hour',
        int $attempts = 0,
        ?string $lastAttempted = null,
        PrintJobStatus $status = PrintJobStatus::pending,
    ): PrintJob {
        $job = new PrintJob();
        $job->setPrinter($printer instanceof Printer ? $printer->getName() : $printer);
        $job->setXml('<epos-print>' . $marker . '</epos-print>');
        $job->setStatus($status);
        $job->setCreatedAt($this->now($createdAt));
        $job->setAttempts($attempts);
        $job->setLastAttemptedAt($lastAttempted === null ? null : $this->now($lastAttempted));
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    private function reload(object $entity): object
    {
        $id = $entity->getId();
        $this->em->clear();

        return $this->em->find($entity::class, $id);
    }

    private function poll(Printer|string $printer): ResponseInterface
    {
        return ($this->action)(
            (new ServerRequestFactory())->createServerRequest('POST', '/printers/sdp')
                ->withParsedBody(['ConnectionType' => 'GetRequest', 'ID' => $printer instanceof Printer ? $printer->getName() : $printer]),
            new Response(),
            [],
        );
    }

    private function pollBody(array $body, array $query = []): ResponseInterface
    {
        return ($this->action)(
            (new ServerRequestFactory())->createServerRequest('POST', '/printers/sdp')
                ->withQueryParams($query)
                ->withParsedBody($body),
            new Response(),
            [],
        );
    }

    /** The marker of the job in a hand-out, or null when the answer was empty. */
    private function handedOut(ResponseInterface $response): ?string
    {
        $body = (string) $response->getBody();
        if ($body === '') {
            return null;
        }
        $this->assertSame(1, preg_match('~<epos-print>(.*)</epos-print>~', $body, $m), 'a hand-out carries the job xml');

        return $m[1];
    }

    private function handedOutId(ResponseInterface $response): int
    {
        $this->assertSame(1, preg_match('~<printjobid>(\d+)</printjobid>~', (string) $response->getBody(), $m));

        return (int) $m[1];
    }

    /** What the device posts back once it has tried to print `$jobId`. */
    private function respond(int|string $jobId, bool $success, string $attributes = ''): ResponseInterface
    {
        $inner = '<?xml version="1.0" encoding="utf-8"?><ePOSPrint><Parameter><devid>local_printer</devid><timeout>10000</timeout>'
            . '<printjobid>' . $jobId . '</printjobid></Parameter><PrintResponse>'
            . '<response success="' . ($success ? 'true' : 'false') . '"' . $attributes . '/></PrintResponse></ePOSPrint>';
        $file = '<?xml version="1.0" encoding="utf-8"?><PrintResponseInfo Version="2.00">' . substr($inner, strpos($inner, '<ePOSPrint>')) . '</PrintResponseInfo>';

        return $this->pollBody(['ConnectionType' => 'SetResponse', 'ResponseFile' => $file]);
    }

    private function warnings(): array
    {
        return array_values(array_filter(
            $this->logs->getRecords(),
            static fn ($r) => $r->level->value >= Logger::WARNING && !str_contains($r->message, 'unauthenticated'),
        ));
    }

    public function test_a_poll_stamps_the_printer_even_with_no_job_waiting(): void
    {
        $printer = $this->printer();
        $this->assertNull($printer->getLastPollAt());
        $before = $this->now('-5 seconds');

        $response = $this->poll($printer);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody(), 'nothing is waiting');
        $printer = $this->reload($printer);
        $this->assertNotNull($printer->getLastPollAt());
        $this->assertGreaterThanOrEqual($before, $printer->getLastPollAt());
        $this->assertLessThanOrEqual($this->now('+5 seconds'), $printer->getLastPollAt());
        $this->assertSame(1, $printer->getPollCount());
    }

    public function test_the_first_poll_sets_poll_counting_since_and_later_polls_only_count(): void
    {
        $printer = $this->printer();
        $this->assertNull($printer->getPollCountingSince());

        $this->poll($printer);
        $printer = $this->reload($printer);
        $first = $printer->getPollCountingSince();
        $this->assertNotNull($first);
        $this->assertSame(1, $printer->getPollCount());

        // Not a sleep that would show up as flakiness: the stamp is rewound into the past, so a handler that moved it
        // on the second poll would leave a visibly different value.
        $rewound = $this->now('-3 days');
        $printer->setPollCountingSince($rewound);
        $this->em->flush();

        $this->poll($printer);
        $this->poll($printer);

        $printer = $this->reload($printer);
        $this->assertSame(3, $printer->getPollCount());
        $this->assertEquals($rewound->getTimestamp(), $printer->getPollCountingSince()->getTimestamp(), 'set once, never moved');
        $this->assertGreaterThan($rewound, $printer->getLastPollAt(), 'while the last poll does move');
    }

    public function test_jobs_are_handed_out_oldest_first(): void
    {
        $printer = $this->printer();
        // Inserted newest first, so ids run opposite to created_at, and the middle one is inserted second, so neither
        // "lowest id" nor "highest id" nor "whatever the heap returns" is the oldest.
        $this->job($printer, 'newest', '-10 minutes');
        $this->job($printer, 'oldest', '-3 hours');
        $this->job($printer, 'middle', '-1 hour');

        $order = [];
        foreach (['oldest', 'middle', 'newest'] as $_) {
            $response = $this->poll($printer);
            $order[] = $this->handedOut($response);
            $this->respond($this->handedOutId($response), true);
        }

        $this->assertSame(['oldest', 'middle', 'newest'], $order);
        $this->assertNull($this->handedOut($this->poll($printer)), 'all three are completed');
    }

    public function test_equal_created_at_falls_back_to_id_order(): void
    {
        $printer = $this->printer();
        $at = '-1 hour';
        $stamp = $this->now($at);
        foreach (['first', 'second'] as $marker) {
            $job = new PrintJob();
            $job->setPrinter($printer->getName());
            $job->setXml('<epos-print>' . $marker . '</epos-print>');
            $job->setStatus(PrintJobStatus::pending);
            $job->setCreatedAt($stamp);
            $this->em->persist($job);
            $this->em->flush();
        }

        $this->assertSame('first', $this->handedOut($this->poll($printer)));
    }

    public function test_a_job_in_flight_is_withheld_then_handed_out_again(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'bill');

        $this->assertSame('bill', $this->handedOut($this->poll($printer)));
        $this->assertSame(1, $this->reload($job)->getAttempts());

        // The next poll a moment later: the device's answer has not arrived, and the same bill must not go out again.
        $this->assertNull($this->handedOut($this->poll($printer)), 'withheld while in flight');
        $this->assertSame(1, $this->reload($job)->getAttempts(), 'a withheld poll is not a hand-out');

        // The window passes with no answer: it is handed out again.
        $job = $this->reload($job);
        $job->setLastAttemptedAt($this->now('-' . (PrintJobRetry::IN_FLIGHT_SECONDS + 1) . ' seconds'));
        $this->em->flush();

        $this->assertSame('bill', $this->handedOut($this->poll($printer)));
        $this->assertSame(2, $this->reload($job)->getAttempts());
    }

    public function test_the_in_flight_window_edges(): void
    {
        $printer = $this->printer();
        $inside = $this->job($printer, 'inside', '-2 hours', 1, '-' . (PrintJobRetry::IN_FLIGHT_SECONDS - 5) . ' seconds');
        $outside = $this->job($printer, 'outside', '-1 hour', 1, '-' . (PrintJobRetry::IN_FLIGHT_SECONDS + 5) . ' seconds');

        // The older job is still in flight, so the younger one goes first rather than the queue stopping.
        $this->assertSame('outside', $this->handedOut($this->poll($printer)));
        $this->assertSame(1, $this->reload($inside)->getAttempts());
    }

    public function test_attempts_count_hand_outs_only(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'bill');

        for ($try = 1; $try <= PrintJobRetry::MAX_ATTEMPTS - 1; $try++) {
            $this->assertSame('bill', $this->handedOut($this->poll($printer)), 'hand-out ' . $try);
            $this->respond($job->getId(), false, ' code="EPTR_COVER_OPEN"');

            $fresh = $this->reload($job);
            $this->assertSame($try, $fresh->getAttempts(), 'a false SetResponse does not increment');
            $this->assertSame('pending', $fresh->getStatus(), 'still has tries left');
            $fresh->setLastAttemptedAt($this->now('-2 minutes'));
            $this->em->flush();
        }

        // The fifth hand-out followed by a failure uses the last try.
        $this->assertSame('bill', $this->handedOut($this->poll($printer)));
        $this->respond($job->getId(), false, ' code="EPTR_COVER_OPEN"');
        $fresh = $this->reload($job);
        $this->assertSame(PrintJobRetry::MAX_ATTEMPTS, $fresh->getAttempts());
        $this->assertSame('failed', $fresh->getStatus());
    }

    public function test_a_job_at_the_ceiling_is_failed_and_skipped(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'dead', '-1 hour', PrintJobRetry::MAX_ATTEMPTS, '-5 minutes');

        $this->assertNull($this->handedOut($this->poll($printer)));

        $job = $this->reload($job);
        $this->assertSame('failed', $job->getStatus());
        $this->assertSame(PrintJobRetry::MAX_ATTEMPTS, $job->getAttempts(), 'giving up is not a hand-out');
        $this->assertNotNull($job->getError(), 'a failed job says why');

        // And it stays failed and unserved.
        $this->assertNull($this->handedOut($this->poll($printer)));
        $this->assertSame('failed', $this->reload($job)->getStatus());
    }

    public function test_the_last_hand_out_is_not_failed_while_its_answer_may_still_arrive(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'last', '-1 hour', PrintJobRetry::MAX_ATTEMPTS, '-5 seconds');

        $this->assertNull($this->handedOut($this->poll($printer)));
        $this->assertSame('pending', $this->reload($job)->getStatus(), 'in flight, so not yet given up on');

        // The late success is honoured.
        $this->respond($job->getId(), true);
        $this->assertSame('completed', $this->reload($job)->getStatus());
    }

    public function test_one_failing_job_does_not_block_the_one_behind_it(): void
    {
        $printer = $this->printer();
        $dead = $this->job($printer, 'dead', '-2 hours', PrintJobRetry::MAX_ATTEMPTS, '-5 minutes');
        $this->job($printer, 'behind', '-1 hour');

        $this->assertSame('behind', $this->handedOut($this->poll($printer)), 'on the very poll that fails the head');
        $this->assertSame('failed', $this->reload($dead)->getStatus());
    }

    public function test_a_failed_job_is_never_handed_out(): void
    {
        $printer = $this->printer();
        $this->job($printer, 'failed', '-1 hour', 1, '-1 hour', PrintJobStatus::failed);
        $this->job($printer, 'done', '-1 hour', 1, '-1 hour', PrintJobStatus::completed);

        $this->assertNull($this->handedOut($this->poll($printer)));
    }

    public function test_jobs_are_served_only_to_the_printer_they_are_for(): void
    {
        $mine = $this->printer();
        $other = $this->printer();
        $this->job($other, 'theirs');

        $this->assertNull($this->handedOut($this->poll($mine)));
        $this->assertSame('theirs', $this->handedOut($this->poll($other)));
    }

    public function test_a_false_set_response_records_the_devices_error(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'bill');
        $this->poll($printer);

        $this->respond($job->getId(), false, ' code="EPTR_COVER_OPEN" status="251658262"');

        $job = $this->reload($job);
        $this->assertSame('EPTR_COVER_OPEN', $job->getError());
        $this->assertSame('pending', $job->getStatus());
    }

    public function test_a_long_device_error_is_truncated_not_thrown(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'bill');
        $this->poll($printer);

        $this->respond($job->getId(), false, ' code="' . str_repeat('é', 400) . '"');

        $this->assertSame(str_repeat('é', 255), $this->reload($job)->getError());
    }

    public function test_a_false_set_response_with_no_detail_still_records_that_it_failed(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'bill');
        $this->poll($printer);

        $this->respond($job->getId(), false);

        $this->assertNotEmpty($this->reload($job)->getError());
    }

    public function test_a_true_set_response_completes_the_job(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'bill');
        $this->poll($printer);

        $response = $this->respond($job->getId(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
        $this->assertSame('completed', $this->reload($job)->getStatus());
    }

    public function test_a_late_failure_does_not_touch_a_job_that_is_already_completed(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'bill', '-1 hour', 1, '-1 hour', PrintJobStatus::completed);

        $this->respond($job->getId(), false, ' code="EPTR_COVER_OPEN"');

        $job = $this->reload($job);
        $this->assertSame('completed', $job->getStatus());
        $this->assertNull($job->getError());
    }

    public function test_an_unknown_printjobid_is_a_logged_no_op_not_a_500(): void
    {
        $printer = $this->printer();
        $job = $this->job($printer, 'bill');
        $max = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM print_jobs');

        foreach ([(string) ($max + 1000000), '0', '', 'abc', '12abc', '-3', '99999999999999999999', '2147483648'] as $id) {
            $response = $this->respond($id, true);
            $this->assertSame(200, $response->getStatusCode(), 'id ' . var_export($id, true));
            $this->assertSame('', (string) $response->getBody());
        }

        $this->assertSame('pending', $this->reload($job)->getStatus(), 'no other job was touched');
        $this->assertNotEmpty($this->warnings(), 'and the no-op is logged');
    }

    public function test_an_unreadable_set_response_is_a_logged_no_op_not_a_500(): void
    {
        $bodies = [
            [],
            ['ConnectionType' => 'SetResponse'],
            ['ConnectionType' => 'SetResponse', 'ResponseFile' => ['x']],
            ['ConnectionType' => 'SetResponse', 'ResponseFile' => ''],
            ['ConnectionType' => 'SetResponse', 'ResponseFile' => '<PrintResponseInfo><unclosed'],
            ['ConnectionType' => 'SetResponse', 'ResponseFile' => '<PrintResponseInfo/>'],
            ['ConnectionType' => 'SetResponse', 'ResponseFile' => '<PrintResponseInfo><ePOSPrint><Parameter><printjobid>1</printjobid></Parameter></ePOSPrint></PrintResponseInfo>'],
        ];

        foreach ($bodies as $i => $body) {
            $response = $this->pollBody($body);
            $this->assertSame(200, $response->getStatusCode(), 'body ' . $i);
            $this->assertSame('', (string) $response->getBody(), 'body ' . $i);
        }
    }

    public function test_a_hostile_id_is_never_a_printer_and_never_a_queue(): void
    {
        $printer = $this->printer();
        $this->job($printer, 'bill');

        // libpq truncates a bound parameter at a NUL, so "<name>\0junk" would otherwise match the printer called
        // <name> and drain its queue.
        foreach ([$printer->getName() . "\0junk", $printer->getName() . "\xff", ["x"], 5, null, ''] as $id) {
            $response = $this->pollBody(['ConnectionType' => 'GetRequest', 'ID' => $id]);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('', (string) $response->getBody(), 'for ' . json_encode($id, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $response = $this->pollBody(['ConnectionType' => 'GetRequest']);
        $this->assertSame('', (string) $response->getBody());

        $printer = $this->reload($printer);
        $this->assertNull($printer->getLastPollAt(), 'nothing was stamped');
        $this->assertSame(0, $printer->getPollCount());
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne(
            "SELECT attempts FROM print_jobs WHERE printer = ?",
            [$printer->getName()],
        ), 'and nothing was handed out');
    }

    public function test_a_printer_name_with_no_printer_row_still_gets_its_jobs(): void
    {
        // The queue is keyed on the printer's name as text, and was served this way before there was a printers row to
        // stamp. Only the stamp needs a row.
        $name = 'label-orphan-' . bin2hex(random_bytes(4));
        $this->job($name, 'bill');

        $this->assertSame('bill', $this->handedOut($this->poll($name)));
    }

    public function test_a_request_with_no_body_is_answered_normally(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/printers/sdp');

        $response = ($this->action)($request, new Response(), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    /** @return iterable<string, array{string}> */
    public static function zones(): iterable
    {
        // One behind Athens and one ahead of it: a cutoff built in the wrong zone errs in opposite directions.
        yield 'UTC' => ['UTC'];
        yield 'America/Los_Angeles' => ['America/Los_Angeles'];
        yield 'Asia/Tokyo' => ['Asia/Tokyo'];
    }

    #[DataProvider('zones')]
    public function test_the_in_flight_window_holds_under_a_utc_php_default(string $zone): void
    {
        $printer = $this->printer();
        $withheld = $this->job($printer, 'withheld', '-3 hours', 1, '-30 seconds');
        $due = $this->job($printer, 'due', '-2 hours', 1, '-90 seconds');

        $previous = date_default_timezone_get();
        date_default_timezone_set($zone);
        try {
            // 30 s ago is inside the window and 90 s ago is outside it, whatever zone the process thinks it is in. A
            // window shifted by the zone difference withholds the second (behind Athens) or hands out the first (ahead).
            $this->assertSame('due', $this->handedOut($this->poll($printer)));
            $this->assertNull($this->handedOut($this->poll($printer)), 'only the job in flight is left, and it is withheld');
        } finally {
            date_default_timezone_set($previous);
        }

        $this->assertSame(1, $this->reload($withheld)->getAttempts());
        $this->assertSame(2, $this->reload($due)->getAttempts());
    }

    /** @return iterable<string, array{string}> */
    public static function nowZones(): iterable
    {
        yield 'UTC' => ['UTC'];
        yield 'Asia/Tokyo' => ['Asia/Tokyo'];
        yield 'Europe/Athens' => ['Europe/Athens'];
    }

    /**
     * The repository takes `$now` from a caller, so the comparison must be between instants whatever zone that value
     * carries: the action happens to build it in Athens, which would hide a cutoff bound as a naive wall-clock string.
     */
    #[DataProvider('nowZones')]
    public function test_next_for_compares_instants_whatever_zone_now_carries(string $zone): void
    {
        $printer = $this->printer();
        $this->job($printer, 'withheld', '-3 hours', 1, '-30 seconds');
        $this->job($printer, 'due', '-2 hours', 1, '-90 seconds');
        $repository = $this->container->get(PrintJobsRepository::class);

        $job = $repository->nextFor($printer->getName(), new DateTimeImmutable('now', new DateTimeZone($zone)));

        $this->assertNotNull($job);
        $this->assertStringContainsString('due', $job->getXml());
    }

    public function test_next_for_never_returns_a_job_with_no_attempts_left(): void
    {
        // The action fails such a job before asking for the next one, so only the query itself can prove it also
        // refuses one (a second device racing the first can leave one behind).
        $printer = $this->printer();
        $this->job($printer, 'spent', '-2 hours', PrintJobRetry::MAX_ATTEMPTS, '-10 minutes');
        $repository = $this->container->get(PrintJobsRepository::class);

        $this->assertNull($repository->nextFor($printer->getName(), $this->now()));
    }

    public function test_the_guard_refuses_with_a_key_set_and_allows_without(): void
    {
        $printer = $this->printer();
        $this->job($printer, 'bill');

        // No key configured: the request is served exactly as before, and the endpoint says it is unauthenticated.
        $this->assertSame('bill', $this->handedOut($this->poll($printer)));
        $this->assertCount(1, array_filter(
            $this->logs->getRecords(),
            static fn ($r) => str_contains($r->message, 'unauthenticated'),
        ));

        $_ENV['PRINTER_ENDPOINT_KEY'] = 's3cret';
        $before = $this->reload($printer)->getPollCount();
        foreach ([[], ['k' => 'wrong'], ['k' => ['s3cret']]] as $query) {
            $response = $this->pollBody(['ConnectionType' => 'GetRequest', 'ID' => $printer->getName()], $query);
            $this->assertSame(403, $response->getStatusCode(), json_encode($query));
            $this->assertSame('', (string) $response->getBody());
        }
        $refusedResponse = $this->respond(1, true);
        $this->assertSame(403, $refusedResponse->getStatusCode(), 'SetResponse is guarded too');
        $this->assertSame($before, $this->reload($printer)->getPollCount(), 'a refused poll stamps nothing');

        // The right key is served.
        $this->reload($printer);
        $job = $this->em->getRepository(PrintJob::class)->findOneBy(['printer' => $printer->getName()]);
        $job->setLastAttemptedAt($this->now('-5 minutes'));
        $this->em->flush();
        $response = $this->pollBody(['ConnectionType' => 'GetRequest', 'ID' => $printer->getName()], ['k' => 's3cret']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bill', $this->handedOut($response));
    }

    public function test_the_unauthenticated_warning_is_once_per_hour_under_its_own_key(): void
    {
        $printer = $this->printer();

        $this->poll($printer);
        $this->poll($printer);
        $this->poll($printer);

        $lines = array_filter($this->logs->getRecords(), static fn ($r) => str_contains($r->message, 'unauthenticated'));
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('sdp', array_values($lines)[0]->message);
    }

    public function test_a_refusal_log_cannot_be_flooded_by_varying_the_request(): void
    {
        $_ENV['PRINTER_ENDPOINT_KEY'] = 's3cret';

        for ($i = 0; $i < 30; $i++) {
            $this->pollBody(['ConnectionType' => 'GetRequest', 'ID' => 'x' . $i], ['k' => 'guess' . $i]);
        }

        $this->assertCount(1, $this->warnings());
    }

    public function test_the_unknown_job_log_cannot_be_flooded_by_varying_the_id(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->respond('9' . str_repeat('0', 12) . $i, true);
        }

        $this->assertCount(1, $this->warnings());
    }
}
