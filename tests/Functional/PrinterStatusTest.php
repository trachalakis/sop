<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\PrinterStatus;
use Application\Services\LogThrottle;
use DateTimeImmutable;
use Domain\Entities\Printer;
use Domain\Enums\PrinterType;
use Domain\Repositories\PrintersRepository;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * `POST /printers/status` (spec 2026-10-29-printer-liveness 1.3). Nobody has ever seen a real SetStatus payload, so the
 * XML below is the shape the commented-out code in the handler expected, and several tests are about what the handler
 * does when that guess is wrong. Everything asserted is against printers this test seeds itself.
 */
final class PrinterStatusTest extends DatabaseTestCase
{
    private bool $hadKey;
    private mixed $originalKey;
    private TestHandler $logs;
    private string $throttleDir;
    private PrinterStatus $action;

    protected function setUp(): void
    {
        parent::setUp();

        // A developer's app/.env may carry a key, which would make every request below a refusal that has nothing to do
        // with the code under test.
        $this->hadKey = array_key_exists('PRINTER_ENDPOINT_KEY', $_ENV);
        $this->originalKey = $_ENV['PRINTER_ENDPOINT_KEY'] ?? null;
        unset($_ENV['PRINTER_ENDPOINT_KEY']);

        $this->logs = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($this->logs);

        // Its own throttle directory, so the real one in the temp dir neither hides a log line here nor is touched.
        $this->throttleDir = sys_get_temp_dir() . '/sop-throttle-test-' . bin2hex(random_bytes(6));
        $this->action = new PrinterStatus(
            $this->container->get(PrintersRepository::class),
            $logger,
            new LogThrottle($this->throttleDir),
        );
    }

    protected function tearDown(): void
    {
        if ($this->hadKey) {
            $_ENV['PRINTER_ENDPOINT_KEY'] = $this->originalKey;
        } else {
            unset($_ENV['PRINTER_ENDPOINT_KEY']);
        }
        @unlink($this->throttleDir . '/throttle.json');
        @rmdir($this->throttleDir);

        parent::tearDown();
    }

    private function printer(string $label): Printer
    {
        $printer = new Printer();
        $printer->setName($label . '-' . bin2hex(random_bytes(4)));
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        (new ReflectionProperty(Printer::class, 'isReceiptPrinter'))->setValue($printer, false);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    private function reload(Printer $printer): Printer
    {
        $id = $printer->getId();
        $this->em->clear();

        return $this->em->find(Printer::class, $id);
    }

    /** @param list<array{string|null, string|null}> $entries [severity, message]; a null severity omits the attribute */
    private function xml(array $entries): string
    {
        $out = '<?xml version="1.0" encoding="utf-8"?><servicestatuses>';
        foreach ($entries as $i => [$severity, $message]) {
            $out .= '<servicestatus servicename="svc' . $i . '"'
                . ($severity === null ? '' : ' severity="' . htmlspecialchars($severity, ENT_QUOTES) . '"')
                . ($message === null ? '' : ' message="' . htmlspecialchars($message, ENT_QUOTES) . '"')
                . '/>';
        }

        return $out . '</servicestatuses>';
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, array $query = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/printers/status')
            ->withQueryParams($query)
            ->withParsedBody($body);

        return ($this->action)($request, new Response(), []);
    }

    /** @param list<array{string|null, string|null}> $entries */
    private function report(Printer $printer, array $entries): ResponseInterface
    {
        return $this->post([
            'ConnectionType' => 'SetStatus',
            'ID' => $printer->getName(),
            'Status' => $this->xml($entries),
        ]);
    }

    private function assertAnsweredNormally(ResponseInterface $response): void
    {
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    /** @return list<array> */
    private function warnings(): array
    {
        return array_values(array_filter(
            $this->logs->getRecords(),
            static fn ($r) => $r->level->value >= Logger::WARNING,
        ));
    }

    public function test_a_status_report_stamps_last_seen_and_the_worst_severity(): void
    {
        // The worst entry is in the middle, first and last in turn, so "worst" cannot pass as "first" or "last". The
        // messages differ so the stored text can only come from the worst entry.
        $orders = [
            'middle' => [['INFO', 'fine'], ['ERROR', 'Paper out'], ['WARNING', 'Paper low']],
            'first' => [['ERROR', 'Paper out'], ['WARNING', 'Paper low'], ['INFO', 'fine']],
            'last' => [['WARNING', 'Paper low'], ['INFO', 'fine'], ['ERROR', 'Paper out']],
        ];

        foreach ($orders as $label => $entries) {
            $printer = $this->printer($label);
            $this->assertNull($printer->getLastSeenAt());
            $before = new DateTimeImmutable('-5 seconds');

            $this->assertAnsweredNormally($this->report($printer, $entries));

            $printer = $this->reload($printer);
            $this->assertSame('ERROR', $printer->getLastStatus(), $label);
            $this->assertSame('Paper out', $printer->getLastError(), $label);
            $this->assertNotNull($printer->getLastSeenAt(), $label);
            $this->assertGreaterThanOrEqual($before, $printer->getLastSeenAt(), $label);
            $this->assertLessThanOrEqual(new DateTimeImmutable('+5 seconds'), $printer->getLastSeenAt(), $label);
        }
    }

    public function test_a_warning_alone_is_recorded_with_its_text(): void
    {
        $printer = $this->printer('warn');
        $this->report($printer, [['INFO', 'fine'], ['WARNING', 'Paper low']]);

        $printer = $this->reload($printer);
        $this->assertSame('WARNING', $printer->getLastStatus());
        $this->assertSame('Paper low', $printer->getLastError());
    }

    public function test_an_all_info_report_clears_a_previous_error(): void
    {
        $printer = $this->printer('recovers');
        $printer->setLastStatus('ERROR');
        $printer->setLastError('Paper out');
        $this->em->flush();

        $this->report($printer, [['INFO', 'ready'], ['INFO', 'ready']]);

        $printer = $this->reload($printer);
        $this->assertSame('INFO', $printer->getLastStatus());
        $this->assertNull($printer->getLastError());
    }

    public function test_an_empty_severity_is_a_fault_not_an_all_clear(): void
    {
        // severity="" makes worstSeverity() return the empty string, which is falsy. A handler testing !$worst would
        // read it as all-clear and wipe a stored fault on a payload that is reporting one.
        $printer = $this->printer('blank');
        $printer->setLastStatus('ERROR');
        $printer->setLastError('Paper out');
        $this->em->flush();

        $this->report($printer, [['', 'Cover open']]);

        $printer = $this->reload($printer);
        $this->assertSame('', $printer->getLastStatus());
        $this->assertSame('Cover open', $printer->getLastError());
    }

    public function test_an_unrecognised_severity_outranks_error_and_is_stored_verbatim(): void
    {
        foreach ([
            [['ERROR', 'Paper out'], ['FATAL', 'Head failure']],
            [['FATAL', 'Head failure'], ['ERROR', 'Paper out']],
        ] as $i => $entries) {
            $printer = $this->printer('fatal' . $i);
            $this->report($printer, $entries);

            $printer = $this->reload($printer);
            $this->assertSame('FATAL', $printer->getLastStatus());
            $this->assertSame('Head failure', $printer->getLastError());
        }
    }

    public function test_a_missing_severity_attribute_is_recorded_as_unknown_not_as_all_clear(): void
    {
        $printer = $this->printer('nosev');
        $printer->setLastStatus('ERROR');
        $printer->setLastError('Paper out');
        $this->em->flush();

        $this->report($printer, [['INFO', 'ready'], [null, 'Something odd']]);

        $printer = $this->reload($printer);
        $this->assertSame('UNKNOWN', $printer->getLastStatus());
        $this->assertSame('Something odd', $printer->getLastError());
    }

    public function test_a_severity_longer_than_its_column_is_truncated_not_rejected(): void
    {
        // last_status is varchar(32) and the unrecognised value is stored verbatim, so an absurd one must not throw.
        $printer = $this->printer('longsev');
        $this->assertAnsweredNormally($this->report($printer, [[str_repeat('S', 100), 'x']]));

        $this->assertSame(str_repeat('S', 32), $this->reload($printer)->getLastStatus());
    }

    public function test_a_long_error_text_is_truncated_not_rejected(): void
    {
        $printer = $this->printer('longmsg');
        $text = str_repeat('é', 400);

        $this->assertAnsweredNormally($this->report($printer, [['ERROR', $text]]));

        $stored = $this->reload($printer)->getLastError();
        $this->assertSame(255, mb_strlen($stored));
        $this->assertSame(mb_substr($text, 0, 255), $stored);
    }

    public function test_an_error_without_a_message_falls_back_to_the_service_name(): void
    {
        $printer = $this->printer('nomsg');
        $this->report($printer, [['ERROR', null]]);

        $this->assertSame('svc0', $this->reload($printer)->getLastError());
    }

    public function test_the_entries_are_found_wherever_they_sit_in_the_document(): void
    {
        // The wrapper element is a guess too: the handler must not depend on the entries being direct children.
        $printer = $this->printer('nested');
        $this->post([
            'ConnectionType' => 'SetStatus',
            'ID' => $printer->getName(),
            'Status' => '<a><b><servicestatus servicename="x" severity="ERROR" message="Deep"/></b></a>',
        ]);

        $printer = $this->reload($printer);
        $this->assertSame('ERROR', $printer->getLastStatus());
        $this->assertSame('Deep', $printer->getLastError());
    }

    public function test_a_report_with_no_entries_stamps_the_contact_but_leaves_the_fault_alone_and_logs_the_body(): void
    {
        // Parseable, resolvable, and nothing in it we recognise: that is a wrong guess about the shape, not a recovery.
        $printer = $this->printer('empty');
        $printer->setLastStatus('ERROR');
        $printer->setLastError('Paper out');
        $this->em->flush();

        $body = '<status><printer paper="empty"/></status>';
        $this->assertAnsweredNormally($this->post([
            'ConnectionType' => 'SetStatus',
            'ID' => $printer->getName(),
            'Status' => $body,
        ]));

        $printer = $this->reload($printer);
        $this->assertNotNull($printer->getLastSeenAt());
        $this->assertSame('ERROR', $printer->getLastStatus());
        $this->assertSame('Paper out', $printer->getLastError());
        $this->assertCount(1, $this->warnings());
        $this->assertStringContainsString('paper=\"empty\"', $this->warnings()[0]->context['body']);
    }

    public function test_an_unknown_or_missing_id_is_answered_normally_and_logged_once(): void
    {
        $bystander = $this->printer('bystander');
        $status = $this->xml([['ERROR', 'Paper out']]);

        // No ID at all: logged once, whole body included, and the second identical report is not logged again.
        $noId = ['ConnectionType' => 'SetStatus', 'Status' => $status, 'Mystery' => 'extra-field'];
        $this->assertAnsweredNormally($this->post($noId));
        $this->assertCount(1, $this->warnings());
        $context = $this->warnings()[0]->context;
        $this->assertStringContainsString('Paper out', $context['body']);
        $this->assertStringContainsString('extra-field', $context['body']);
        $this->assertAnsweredNormally($this->post($noId));
        $this->assertCount(1, $this->warnings(), 'a second report with no ID inside the hour is not logged again');

        // A name that matches nothing: logged once for that name, and a different unknown name is its own printer.
        $ghost = ['ConnectionType' => 'SetStatus', 'ID' => 'no-such-printer', 'Status' => $status];
        $this->assertAnsweredNormally($this->post($ghost));
        $this->assertCount(2, $this->warnings());
        $this->assertStringContainsString('no-such-printer', $this->warnings()[1]->context['body']);
        $this->assertAnsweredNormally($this->post($ghost));
        $this->assertCount(2, $this->warnings());

        $this->assertAnsweredNormally($this->post(['ID' => 'another-ghost'] + $ghost));
        $this->assertCount(3, $this->warnings());

        // And none of it landed on a printer that merely exists.
        $bystander = $this->reload($bystander);
        $this->assertNull($bystander->getLastSeenAt());
        $this->assertNull($bystander->getLastStatus());
    }

    public function test_the_log_comes_back_after_the_hour(): void
    {
        // The limiter is once per hour, not once ever: the same key is allowed again after the window.
        $throttle = new LogThrottle($this->throttleDir);
        $this->assertTrue($throttle->allow('k', 3600, 1000.0));
        $this->assertFalse($throttle->allow('k', 3600, 1000.0 + 3599));
        $this->assertTrue($throttle->allow('k', 3600, 1000.0 + 3601));
        $this->assertTrue($throttle->allow('other', 3600, 1000.0 + 3601));
    }

    public function test_an_unparseable_status_body_is_answered_normally(): void
    {
        $printer = $this->printer('garbled');
        $printer->setLastStatus('ERROR');
        $printer->setLastError('Paper out');
        $this->em->flush();

        foreach (['not xml at all', '<servicestatus severity="ERROR"', ''] as $status) {
            $this->assertAnsweredNormally($this->post([
                'ConnectionType' => 'SetStatus',
                'ID' => $printer->getName(),
                'Status' => $status,
            ]));
        }

        // It still proves the device is talking to us, but it says nothing about the fault, so the fault is untouched.
        $printer = $this->reload($printer);
        $this->assertNotNull($printer->getLastSeenAt());
        $this->assertSame('ERROR', $printer->getLastStatus());
        $this->assertSame('Paper out', $printer->getLastError());
        $this->assertCount(1, $this->warnings(), 'the unseen shape is captured once for this printer');
        $this->assertStringContainsString('not xml at all', $this->warnings()[0]->context['body']);
    }

    public function test_a_missing_or_array_status_is_answered_normally(): void
    {
        $printer = $this->printer('nostatus');

        $this->assertAnsweredNormally($this->post(['ConnectionType' => 'SetStatus', 'ID' => $printer->getName()]));
        $this->assertAnsweredNormally($this->post([
            'ConnectionType' => 'SetStatus', 'ID' => $printer->getName(), 'Status' => ['x'],
        ]));
        $this->assertNotNull($this->reload($printer)->getLastSeenAt());
    }

    public function test_an_array_valued_id_is_answered_normally(): void
    {
        $printer = $this->printer('arrayid');

        // `ID[]=x` makes ID an array, and a string cast on one is a fatal.
        $this->assertAnsweredNormally($this->post([
            'ConnectionType' => 'SetStatus', 'ID' => ['x'], 'Status' => $this->xml([['ERROR', 'Paper out']]),
        ]));

        $this->assertCount(1, $this->warnings());
        $this->assertNull($this->reload($printer)->getLastSeenAt());
    }

    public function test_an_id_the_database_cannot_hold_is_answered_normally(): void
    {
        // Postgres rejects a NUL byte and invalid UTF-8 in a text parameter with an exception; a device must not be
        // able to turn that into a 500, and the report is exactly the kind of thing worth capturing.
        foreach (["abc\0def", "caf\xE9"] as $id) {
            $this->assertAnsweredNormally($this->post([
                'ConnectionType' => 'SetStatus', 'ID' => $id, 'Status' => $this->xml([['ERROR', 'x']]),
            ]));
        }
        $this->assertNotEmpty($this->warnings());
    }

    public function test_an_id_with_a_nul_byte_does_not_resolve_to_the_name_before_it(): void
    {
        // libpq reads a text parameter as a C string, so "Bar\0junk" reaches Postgres as "Bar" and would stamp Bar.
        $printer = $this->printer('Bar');

        $this->assertAnsweredNormally($this->post([
            'ConnectionType' => 'SetStatus',
            'ID' => $printer->getName() . "\0junk",
            'Status' => $this->xml([['ERROR', 'Paper out']]),
        ]));

        $printer = $this->reload($printer);
        $this->assertNull($printer->getLastSeenAt());
        $this->assertNull($printer->getLastStatus());
        $this->assertCount(1, $this->warnings());
    }

    public function test_a_request_that_is_not_a_status_report_changes_nothing(): void
    {
        $printer = $this->printer('other');

        $this->assertAnsweredNormally($this->post(['ConnectionType' => 'GetRequest', 'ID' => $printer->getName()]));
        $this->assertAnsweredNormally($this->post([]));

        $this->assertNull($this->reload($printer)->getLastSeenAt());
        $this->assertCount(0, $this->warnings());
    }

    public function test_the_guard_refuses_with_a_key_set_and_allows_without(): void
    {
        $printer = $this->printer('guarded');
        $entries = [['ERROR', 'Paper out']];

        // Key unset: the deployed state, and it must keep working.
        $this->assertAnsweredNormally($this->report($printer, $entries));
        $this->assertSame('ERROR', $this->reload($printer)->getLastStatus());

        $_ENV['PRINTER_ENDPOINT_KEY'] = 'sekret123';
        $printer = $this->printer('guarded2');

        // Key set and absent, or wrong: refused with 403, and nothing is written.
        $refused = $this->post([
            'ConnectionType' => 'SetStatus', 'ID' => $printer->getName(), 'Status' => $this->xml($entries),
        ]);
        $this->assertSame(403, $refused->getStatusCode());
        $wrong = $this->post([
            'ConnectionType' => 'SetStatus', 'ID' => $printer->getName(), 'Status' => $this->xml($entries),
        ], ['k' => 'nope']);
        $this->assertSame(403, $wrong->getStatusCode());
        $printer = $this->reload($printer);
        $this->assertNull($printer->getLastSeenAt());
        $this->assertNull($printer->getLastStatus());
        $this->assertCount(1, $this->warnings(), 'refusals are logged, once per hour rather than once per poll');

        // Key set and right: through.
        $allowed = $this->post([
            'ConnectionType' => 'SetStatus', 'ID' => $printer->getName(), 'Status' => $this->xml($entries),
        ], ['k' => 'sekret123']);
        $this->assertAnsweredNormally($allowed);
        $this->assertSame('ERROR', $this->reload($printer)->getLastStatus());
    }
}
