<?php

declare(strict_types=1);

namespace Application\Actions;

use Application\Services\LogThrottle;
use Application\Services\PrinterEndpointAccess;
use Application\Services\PrinterEndpointKey;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintJobsRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\PrintJobRetry;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `/printers/sdp`: how the printers themselves drain the print queue (Epson Server Direct Print). A device polls with
 * `GetRequest` and is handed one job; it prints it and reports back with `SetResponse` in a second, separate request
 * (spec 2026-10-29-printer-liveness 1.4).
 *
 * - Every `GetRequest` stamps the printer's `last_poll_at` and counts the poll, whether or not there is work: that is
 *   the liveness signal with the best coverage.
 * - Jobs go out oldest first, and handing one out counts an attempt and stamps `last_attempted_at`.
 * - A job is WITHHELD while in flight (PrintJobRetry::IN_FLIGHT_SECONDS). The hand-out and the answer are two requests,
 *   so the next poll seconds later would otherwise match the same row, and a device whose answer never arrives would
 *   print the same bill again and again. A duplicate bill is the worse failure; a job holding the head of the queue
 *   for a minute is the lesser evil.
 * - `attempts` counts hand-outs and nothing else. A `SetResponse success="false"` records the device's error and does
 *   not increment, so MAX_ATTEMPTS means that many real tries.
 * - A job out of attempts is failed, so one bad job cannot wedge the queue. A job whose last hand-out is still in
 *   flight is not failed yet: its answer may yet arrive.
 *
 * KNOWN BOUND: no lock is taken. Two polls for the same printer inside the same instant can both read the same row
 * before either writes its attempt, so one job may be handed out twice. That is at most one duplicate: the second
 * writer stamps the window, the next poll withholds it, and the attempt ceiling still ends it, so the queue cannot
 * wedge. A device is one client that polls serially, so this needs two devices configured with one printer's name.
 *
 * Every log line is throttled under a constant key. What the device sent goes into the context, never into a key (see
 * LogThrottle), so a device cannot make this endpoint write unbounded log.
 */
final class Sdp
{
    /** `print_jobs.error` is varchar(255). */
    private const ERROR_LENGTH = 255;

    /** What a logged value from the device is cut to. */
    private const LOGGED_VALUE_LENGTH = 100;

    /** `print_jobs.id` is an integer column; anything above it cannot be a job and must not reach the query. */
    private const MAX_JOB_ID = 2147483647;

    private const LOG_WINDOW_SECONDS = 3600;

    public function __construct(
        private PrintJobsRepository $printJobsRepository,
        private PrintersRepository $printersRepository,
        private Logger $logger,
        private LogThrottle $throttle,
    ) {}

    public function __invoke(Request $request, Response $response, $args)
    {
        $access = PrinterEndpointKey::check($request);

        if ($access === PrinterEndpointAccess::Refused) {
            $this->warnOnce('sdp:refused', 'printer sdp refused: missing or wrong endpoint key');

            return $response->withStatus(403);
        }

        if ($access === PrinterEndpointAccess::Unguarded && $this->throttle->allow('sdp:unauthenticated', self::LOG_WINDOW_SECONDS)) {
            $this->logger->warning('printer sdp endpoint is unauthenticated: PRINTER_ENDPOINT_KEY is not set');
        }

        $params = $request->getParsedBody();
        if (!is_array($params)) {
            $params = [];
        }

        $type = $params['ConnectionType'] ?? null;
        if ($type === 'SetResponse') {
            $this->setResponse($params['ResponseFile'] ?? null);
        } elseif ($type === 'GetRequest') {
            $xml = $this->getRequest($params['ID'] ?? null);
            if ($xml !== null) {
                $response->getBody()->write($xml);
            }
        }

        return $response;
    }

    /** The answer to a poll: one job's request XML, or null for "nothing for you". */
    private function getRequest(mixed $id): ?string
    {
        // Not a name Postgres can hold as text. A NUL byte in particular would be read by libpq as the end of the
        // string, so "Bar\0junk" would match the queue of the printer called "Bar".
        if (!is_string($id) || $id === '' || str_contains($id, "\0") || !mb_check_encoding($id, 'UTF-8')) {
            return null;
        }

        // The poll is stamped before any job is looked for: the common poll is the one with no work. An unknown name
        // has no row to stamp, but is still served, as it was before there was anything to stamp.
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Athens'));
        $printer = $this->printersRepository->findOneBy(['name' => $id]);
        if ($printer !== null) {
            $this->stamp($printer, $now);
        }

        foreach ($this->printJobsRepository->exhaustedFor($id, $now) as $exhausted) {
            $this->fail($exhausted, 'gave up after ' . PrintJobRetry::MAX_ATTEMPTS . ' hand-outs with no successful answer');
        }

        $job = $this->printJobsRepository->nextFor($id, $now);
        if ($job === null) {
            return null;
        }

        $job->setAttempts($job->getAttempts() + 1);
        $job->setLastAttemptedAt($now);
        $this->printJobsRepository->persist($job);

        return '<?xml version="1.0" encoding="utf-8"?>
                            <PrintRequestInfo Version="2.00">

                            <ePOSPrint>
                                <Parameter>
                                <devid>local_printer</devid>
                                <timeout>10000</timeout>
                                <printjobid>' . $job->getId() . '</printjobid>
                                </Parameter>
                                <PrintData>' . $job->getXml() . '</PrintData>
                            </ePOSPrint>

                            </PrintRequestInfo>';
    }

    private function stamp(Printer $printer, DateTimeImmutable $now): void
    {
        $printer->setLastPollAt($now);
        $printer->setPollCount($printer->getPollCount() + 1);
        // Set on the first poll and never moved: the poll-interval measurement is (now - this) / poll_count.
        if ($printer->getPollCountingSince() === null) {
            $printer->setPollCountingSince($now);
        }
        $this->printersRepository->persist($printer);
    }

    private function setResponse(mixed $responseFile): void
    {
        if (!is_string($responseFile) || trim($responseFile) === '') {
            $this->warnOnce('sdp:unreadable-response', 'printer sdp response not understood: ResponseFile is missing or empty');

            return;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($responseFile);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($xml === false) {
            $this->warnOnce('sdp:unreadable-response', 'printer sdp response not understood: ResponseFile is not parseable XML', [
                'body' => $this->label($responseFile),
            ]);

            return;
        }

        // xpath rather than property chains: on a document that lacks a level, `->ePOSPrint->Parameter` reads a property
        // of null. The wrapper's own name is not relied on either.
        $element = $xml->xpath('//ePOSPrint/PrintResponse/response')[0] ?? null;
        $jobId = trim((string) ($xml->xpath('//ePOSPrint/Parameter/printjobid')[0] ?? ''));
        $success = $element === null ? '' : (string) $element['success'];
        if ($success !== 'true' && $success !== 'false') {
            $this->warnOnce('sdp:unreadable-response', 'printer sdp response not understood: no success attribute', [
                'body' => $this->label($responseFile),
            ]);

            return;
        }

        $job = null;
        if (preg_match('/^[0-9]{1,10}$/', $jobId) === 1 && (int) $jobId <= self::MAX_JOB_ID) {
            $job = $this->printJobsRepository->find((int) $jobId);
        }
        if ($job === null) {
            $this->warnOnce('sdp:unknown-job', 'printer sdp response names a print job that does not exist', [
                'printjobid' => $this->label($jobId),
            ]);

            return;
        }

        if ($success === 'true') {
            $job->setStatus(PrintJobStatus::completed);
            $this->printJobsRepository->persist($job);

            return;
        }

        // A failure report only means something for a job still waiting on its answer: a late "false" must not reopen
        // or annotate a job that has since completed or been failed.
        if ($job->getStatus() !== PrintJobStatus::pending->value) {
            return;
        }

        // Records the error and does NOT count an attempt: the hand-out already did, so one real try costs one.
        $this->recordFailure($job, $this->deviceText($element));
    }

    /**
     * The device's own words for a failure: the response code (Epson sends e.g. EPTR_COVER_OPEN), else element text,
     * else the status bitfield. A failure with nothing to say still says that it failed.
     */
    private function deviceText(\SimpleXMLElement $element): string
    {
        foreach ([(string) $element['code'], trim((string) $element), (string) $element['status']] as $text) {
            if ($text !== '') {
                return $text;
            }
        }

        return 'the device reported failure with no detail';
    }

    private function recordFailure(PrintJob $job, string $text): void
    {
        $job->setError(mb_substr($text, 0, self::ERROR_LENGTH));
        if ($job->getAttempts() >= PrintJobRetry::MAX_ATTEMPTS) {
            $job->setStatus(PrintJobStatus::failed);
        }
        $this->printJobsRepository->persist($job);
    }

    /** Fail a job outright, keeping the device's own error if it gave one. */
    private function fail(PrintJob $job, string $fallbackText): void
    {
        $job->setStatus(PrintJobStatus::failed);
        if ($job->getError() === null) {
            $job->setError($fallbackText);
        }
        $this->printJobsRepository->persist($job);
    }

    /** A short, printable form of something the device sent, for a log line. */
    private function label(string $value): string
    {
        if (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            $value = bin2hex($value);
        }

        return mb_substr($value, 0, self::LOGGED_VALUE_LENGTH);
    }

    /**
     * Warn once per hour per `$key`, which must be a constant: the throttle's table is capped and evicts oldest-first,
     * so a key built from anything the device sent would let it push the real ones out. What the device sent goes in
     * `$context`.
     *
     * @param array<string, mixed> $context
     */
    private function warnOnce(string $key, string $message, array $context = []): void
    {
        $suppressed = $this->throttle->claim($key, self::LOG_WINDOW_SECONDS);
        if ($suppressed !== null) {
            $this->logger->warning($message, $context + ['suppressed' => $suppressed]);
        }
    }
}
