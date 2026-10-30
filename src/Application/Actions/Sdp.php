<?php

declare(strict_types=1);

namespace Application\Actions;

use Application\Services\LogThrottle;
use Application\Services\PrinterEndpointAccess;
use Application\Services\PrinterEndpointKey;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintJobsRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\PrinterHealth;
use Domain\Services\PrinterName;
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
 * - A job too old to be real is NEVER handed out, and is failed on the first poll that arrives instead. Spec 0.3's
 *   anti-goals say "Printing five-month-old bills. Resolving the backlog must not spray paper", and without the age
 *   bound a printer dead for three weeks would, once repaired, be answered with the oldest job and drain three weeks
 *   of bills chronologically at one a minute. The bound is PrinterHealth::STRANDED_AFTER_SECONDS, the same instant
 *   that makes the page call a job stranded, so the queue agrees with the word it publishes.
 *
 * A job is claimed with one conditional UPDATE that takes the row and counts the attempt together
 * (PrintJobsRepository::claim). Selecting a job and handing it out are separate steps, so two devices polling under one
 * printer's name can both select the same row; exactly one UPDATE changes it, the other changes nothing, and that poll
 * is answered with nothing rather than another job. The count is inside the statement because counting it through the
 * entity would let every racer write the same number and the ceiling would undercount by one per racer. No lock is
 * taken, and none is needed. The poll count is atomic for the same reason (PrintersRepository::recordPoll).
 *
 * The statement stamps `last_attempted_at`, and the window is how a later poll learns the row is taken, so a poll that
 * arrives more than IN_FLIGHT_SECONDS afterwards is a new hand-out by design.
 *
 * Every log line is throttled under a constant key. What the device sent goes into the context, never into a key (see
 * LogThrottle), so a device cannot make this endpoint write unbounded log.
 */
final class Sdp
{
    /** `print_jobs.error` is varchar(255). */
    private const ERROR_LENGTH = 255;

    /** What a logged identifier from the device (a job id, a printer name, a ConnectionType) is cut to. */
    private const LOGGED_IDENTIFIER_LENGTH = 100;

    /** What a logged document from the device (a whole ResponseFile, a whole captured request) is cut to. */
    private const LOGGED_DOCUMENT_LENGTH = 4000;

    /** How many fields of a captured request are logged, so a line scales with the cap and not with the request. */
    private const LOGGED_FIELDS = 30;

    /** `print_jobs.id` is an integer column; anything above it cannot be a job and must not reach the query. */
    private const MAX_JOB_ID = 2147483647;

    /**
     * Why a job was failed, in `print_jobs.error`. Three reasons can put a job in `failed`, and the column is the only
     * place the owner can tell them apart, so each says which happened: the device was asked and never answered; the
     * job was never asked for in time; or (the third, in migrations/add_printer_health_and_job_attempts.php) it was
     * already old when any of this was built.
     */
    public const EXHAUSTED_ERROR = 'gave up after ' . PrintJobRetry::MAX_ATTEMPTS . ' hand-outs with no successful answer';
    public const STRANDED_ERROR = 'stranded: still queued ' . (PrinterHealth::STRANDED_AFTER_SECONDS / 3600) . ' hours after it was created, so it was never printed';

    private const LOG_WINDOW_SECONDS = 3600;

    /**
     * Whether THIS PROCESS has already said the endpoint is unguarded.
     *
     * The line is a standing fact about configuration, not an event, so it needs no per-request state - and with no key
     * set, which is the shipped state, it is reached on every request to this endpoint. Through the throttle that cost
     * a blocking flock(LOCK_EX) and a read-modify-write of the whole key table per request, on the happy path, with
     * legitimate device polls queueing behind any flood. A static flag reports the fact once a worker and writes
     * nothing. Tests reset it by reflection; nothing in production does.
     */
    private static bool $unauthenticatedReported = false;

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

        if ($access === PrinterEndpointAccess::Unguarded && !self::$unauthenticatedReported) {
            self::$unauthenticatedReported = true;
            $this->logger->warning('printer sdp endpoint is unauthenticated: PRINTER_ENDPOINT_KEY is not set');
        }

        $params = $request->getParsedBody();
        if (!is_array($params)) {
            $params = [];
        }

        // Every "now" in this request is this one, built in Europe/Athens because nothing sets PHP's default zone.
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Athens'));

        $type = $params['ConnectionType'] ?? null;
        if ($type === 'SetResponse') {
            $this->setResponse($params['ResponseFile'] ?? null, $params['ID'] ?? null, $now);
        } elseif ($type === 'GetRequest') {
            $xml = $this->getRequest($params['ID'] ?? null, $now);
            if ($xml !== null) {
                $response->getBody()->write($xml);
            }
        } else {
            // `GetRequest` and `SetResponse` are GUESSES, read off the code this replaced; nobody has seen a real
            // device talk to this endpoint. Without this branch a wrong value is answered 200 with an empty body and
            // written nowhere, and the measurement spec 3 mandates ("poll_count is 0 on every printer") would have two
            // causes nothing could separate: nothing reaches the endpoint, or something does and the shape is not the
            // one we guessed. Its sibling has logged a wrong value since Task 4, but not an absent one, so this branch
            // is wider than that one, not a mirror of it. Two keys, not one, so a bodyless health check cannot hold
            // the hour and hide a real device's wrong ConnectionType.
            $this->warnOnce(
                $type === null ? 'sdp:no-connection-type' : 'sdp:unexpected-connection-type',
                'printer sdp: unexpected ConnectionType',
                [
                    'connectionType' => is_string($type) ? $this->label($type, self::LOGGED_IDENTIFIER_LENGTH) : ($type === null ? '(no ConnectionType)' : '(non-string ConnectionType)'),
                    'body' => $this->capture($params),
                ],
            );
        }

        return $response;
    }

    /** The answer to a poll: one job's request XML, or null for "nothing for you". */
    private function getRequest(mixed $id, DateTimeImmutable $now): ?string
    {
        // Not a name Postgres can hold as text, so not a printer and not a queue: see PrinterName::isAddressable(),
        // which is this rule's one copy, shared with /printers/status. That the device's ID IS the printer's name is
        // the other guess this endpoint rests on, so the four shapes that cannot be one are logged rather than
        // refused in silence - the same four its sibling logs.
        if (!PrinterName::isAddressable($id)) {
            [$key, $label] = $this->unaddressable($id);
            $this->warnOnce($key, 'printer sdp poll not understood: the ID is not a usable printer name', [
                'id' => $label,
            ]);

            return null;
        }

        // The poll is stamped before any job is looked for: the common poll is the one with no work. An unknown name
        // has no row to stamp, but is still served, as it was before there was anything to stamp.
        $printer = $this->printersRepository->findOneBy(['name' => $id]);
        if ($printer !== null) {
            // Atomic, and `poll_counting_since` is set only while null: see PrintersRepository::recordPoll().
            $this->printersRepository->recordPoll($printer, $now);
        }

        // Out of attempts: the device was asked five times and never answered. Then: too old to be real. The second
        // query runs after the first has been written, so a job that is both is failed once, as exhausted, which is
        // the more specific of the two reasons.
        $this->failAll($this->printJobsRepository->exhaustedFor($id, $now), self::EXHAUSTED_ERROR, $now);
        $this->failAll($this->printJobsRepository->strandedFor($id, $now), self::STRANDED_ERROR, $now);

        $job = $this->printJobsRepository->nextFor($id, $now);
        if ($job === null) {
            return null;
        }

        // Another device polling under this name may have taken the row since it was selected. Hand out nothing then,
        // and do not go on to another job: a contended row means someone else is being served, and a second query
        // would be a second race.
        if (!$this->printJobsRepository->claim($job, $now)) {
            return null;
        }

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

    private function setResponse(mixed $responseFile, mixed $deviceId, DateTimeImmutable $now): void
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
                'body' => $this->label($responseFile, self::LOGGED_DOCUMENT_LENGTH),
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
                'body' => $this->label($responseFile, self::LOGGED_DOCUMENT_LENGTH),
            ]);

            return;
        }

        $job = null;
        if (preg_match('/^[0-9]{1,10}$/', $jobId) === 1 && (int) $jobId <= self::MAX_JOB_ID) {
            $job = $this->printJobsRepository->find((int) $jobId);
        }
        if ($job === null) {
            $this->warnOnce('sdp:unknown-job', 'printer sdp response names a print job that does not exist', [
                'printjobid' => $this->label($jobId, self::LOGGED_IDENTIFIER_LENGTH),
            ]);

            return;
        }

        // The body's ID is the printer that is answering. It is only logged when it disagrees with the job's printer,
        // never refused: the SetResponse shape has not been observed, a device may omit or mis-state its ID, and
        // refusing would turn a successful print into a job that never completes. The endpoint key is the real guard.
        if (is_string($deviceId) && $deviceId !== '' && $deviceId !== $job->getPrinter()) {
            $this->warnOnce('sdp:printer-mismatch', 'printer sdp response for a job that belongs to another printer', [
                'reportedBy' => $this->label($deviceId, self::LOGGED_IDENTIFIER_LENGTH),
                'jobPrinter' => $job->getPrinter(),
            ]);
        }

        if ($success === 'true') {
            // Completes a job that was already failed too: the paper came out, and the alternative invites a reprint of a
            // bill that already printed. A give-up error left on it would say the opposite, so it goes.
            $job->setStatus(PrintJobStatus::completed);
            $job->setError(null);
            $this->printJobsRepository->persist($job);

            return;
        }

        // A failure report only means something for a job still waiting on its answer: a late "false" must not reopen
        // or annotate a job that has since completed or been failed.
        if ($job->getStatus() !== PrintJobStatus::pending->value) {
            return;
        }

        // Records the error and does NOT count an attempt: the hand-out already did, so one real try costs one.
        $text = $this->deviceText($element);
        if ($text === null) {
            // The failure shape is inferred, not observed. If it is wrong this is the only sign, and it costs nothing
            // else: no control flow reads this text, only the error column. So say so, with the body, and the first real
            // failure shows what the device sends.
            $this->warnOnce('sdp:no-detail', 'printer sdp failure response carried no detail: the failure shape may differ from the one assumed', [
                'body' => $this->label($responseFile, self::LOGGED_DOCUMENT_LENGTH),
            ]);
            $text = 'the device reported failure with no detail';
        }

        $this->recordFailure($job, $text, $now);
    }

    /**
     * The device's own words for a failure: the response code (Epson sends e.g. EPTR_COVER_OPEN), else element text,
     * else the status bitfield. Null when the device said nothing usable, so the caller can tell.
     */
    private function deviceText(\SimpleXMLElement $element): ?string
    {
        foreach ([(string) $element['code'], trim((string) $element), (string) $element['status']] as $text) {
            if ($text !== '') {
                return $text;
            }
        }

        return null;
    }

    private function recordFailure(PrintJob $job, string $text, DateTimeImmutable $now): void
    {
        $job->setError(mb_substr($text, 0, self::ERROR_LENGTH));
        if ($job->getAttempts() >= PrintJobRetry::MAX_ATTEMPTS) {
            $job->markFailed($now);
        }
        $this->printJobsRepository->persist($job);
    }

    /**
     * Fail these jobs for `$reason`, keeping each device's own error where it gave one, in ONE transaction.
     *
     * One flush after the loop, not one per job: this is the hot poll path, and a drained backlog would otherwise cost
     * a round trip per job per poll per printer. The flush is what lets the caller's next query see these rows as
     * failed.
     *
     * @param list<PrintJob> $jobs
     */
    private function failAll(array $jobs, string $reason, DateTimeImmutable $now): void
    {
        if ($jobs === []) {
            return;
        }

        foreach ($jobs as $job) {
            $job->markFailed($now);
            if ($job->getError() === null) {
                $job->setError($reason);
            }
        }

        $this->printJobsRepository->flush();
    }

    /**
     * The throttle key and the log label for an `ID` that cannot be a printer's name. Every key is a compile-time
     * constant: a key built from what the device sent could be minted at will, and the throttle's table is capped and
     * evicts oldest-first, so that would push the real keys out. The device's own string goes in the label, cut, and
     * hex-encoded when it is not printable.
     *
     * @return array{string, string}
     */
    private function unaddressable(mixed $id): array
    {
        if ($id === null) {
            return ['sdp:no-id', '(no ID)'];
        }
        if (!is_string($id)) {
            return ['sdp:non-string-id', '(non-string ID)'];
        }
        if ($id === '') {
            return ['sdp:empty-id', '(empty ID)'];
        }

        return ['sdp:unusable-id', $this->label($id, self::LOGGED_IDENTIFIER_LENGTH)];
    }

    /**
     * The request, as JSON, with every value and the whole line cut and the field count capped, so the line is bounded
     * by the caps and not by the request. This is how the shape of a payload nobody has seen gets learned.
     *
     * @param array<mixed> $params
     */
    private function capture(array $params): string
    {
        $flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        $cut = [];
        foreach ($params as $name => $value) {
            if (count($cut) >= self::LOGGED_FIELDS) {
                break;
            }
            $text = is_string($value) ? $value : (string) json_encode($value, $flags);
            $cut[substr((string) $name, 0, self::LOGGED_IDENTIFIER_LENGTH)] = substr($text, 0, self::LOGGED_DOCUMENT_LENGTH);
        }

        return mb_substr((string) json_encode($cut, $flags), 0, self::LOGGED_DOCUMENT_LENGTH);
    }

    /** A printable form of something the device sent, cut to `$limit`, for a log line. */
    private function label(string $value, int $limit): string
    {
        if (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            $value = bin2hex($value);
        }

        return mb_substr($value, 0, $limit);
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
