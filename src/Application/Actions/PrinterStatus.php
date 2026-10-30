<?php

declare(strict_types=1);

namespace Application\Actions;

use Application\Services\LogThrottle;
use Application\Services\PrinterEndpointAccess;
use Application\Services\PrinterEndpointKey;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Printer;
use Domain\Repositories\PrintersRepository;
use Domain\Services\PrinterHealth;
use Domain\Services\PrinterName;
use Monolog\Level;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `/printers/status`: the device reports its own health (paper out, cover open, offline) and this records it on the
 * printer (spec 2026-10-29-printer-liveness 1.3).
 *
 * Nobody has ever seen a real SetStatus payload. The `ConnectionType` value, the `ID` field, its being the printer's
 * name, and the element and attribute names below are all inferred from the code this replaced, so every one of them is
 * allowed to be wrong: the device always gets a normal answer, and whatever cannot be understood is logged with the
 * whole body, which is how the real shape will be learned. A payload that WAS understood is logged too, once per printer
 * per hour, because a guess that is wrong in the over-collecting direction records wrong data without failing anywhere.
 *
 * Every log line here is throttled, and the throttle keys are never taken from what the device sent: see LogThrottle.
 */
final class PrinterStatus
{
    /** `printers.last_status` is varchar(32) and an unrecognised severity is stored verbatim. */
    private const STATUS_LENGTH = 32;

    /** `printers.last_error` is varchar(255). */
    private const ERROR_LENGTH = 255;

    /** Each field of a captured body is cut to this, so the line scales with the cap and not with the request. */
    private const CAPTURE_FIELD_LENGTH = 4000;

    /** And the whole captured body to this. */
    private const CAPTURE_TOTAL_LENGTH = 8000;

    private const LOGGED_FIELDS = 30;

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

    /** How many throttle keys anything the device sent may be spread over. A device must not be able to mint keys. */
    private const BUCKETS = 8;

    public function __construct(
        private PrintersRepository $printers,
        private Logger $logger,
        private LogThrottle $throttle,
    ) {}

    public function __invoke(Request $request, Response $response, $args)
    {
        $access = PrinterEndpointKey::check($request);

        if ($access === PrinterEndpointAccess::Refused) {
            $suppressed = $this->throttle->claim('status:refused', self::LOG_WINDOW_SECONDS);
            if ($suppressed !== null) {
                $this->logger->warning('printer status refused: missing or wrong endpoint key', [
                    'suppressed' => $suppressed,
                ]);
            }

            return $response->withStatus(403);
        }

        if ($access === PrinterEndpointAccess::Unguarded && !self::$unauthenticatedReported) {
            self::$unauthenticatedReported = true;
            $this->logger->warning('printer status endpoint is unauthenticated: PRINTER_ENDPOINT_KEY is not set');
        }

        $params = $request->getParsedBody();
        if (!is_array($params)) {
            $params = [];
        }

        $type = $params['ConnectionType'] ?? null;
        if ($type === 'SetStatus') {
            $this->record($params);
        } elseif ($type !== null) {
            // Not SetStatus and not absent. If the real value differs from the guess by a character the whole fleet
            // would otherwise report forever into nothing, and this is the only line that would say so.
            $label = $this->label($type, '(non-string ConnectionType)');
            $this->logOnce($params, 'connection-type:' . $this->bucket($label), 'printer status: unexpected ConnectionType', [
                'connectionType' => $label,
            ]);
        }

        $response->getBody()->write('');

        return $response;
    }

    /** @param array<mixed> $params */
    private function record(array $params): void
    {
        $id = $params['ID'] ?? null;
        $printer = $this->resolve($id);
        if ($printer === null) {
            [$key, $label] = $this->unresolved($id);
            $this->logOnce($params, 'unresolved:' . $key, 'printer status not understood: no printer could be identified', [
                'printer' => $label,
            ]);

            return;
        }

        // Whatever the body says, the device is talking to us. Europe/Athens, because nothing sets PHP's default
        // zone and CLAUDE.md's standing rule for this repo is to build every "now" in it, as Sdp does.
        $printer->setLastSeenAt(new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')));

        $problem = null;
        $entries = $this->entries($params['Status'] ?? null, $problem);
        if ($problem !== null) {
            // Understood nothing: leave the recorded fault alone (silence is not recovery) and capture the shape.
            $this->logOnce($params, 'unusable:' . $printer->getName(), 'printer status not understood: ' . $problem, [
                'printer' => $printer->getName(),
            ]);
            $this->printers->persist($printer);

            return;
        }

        // $entries is not empty here, so this is a string. '' is a real, unrecognised fault, so it is recorded.
        $worst = PrinterHealth::worstSeverity(array_map(static fn (\SimpleXMLElement $e) => $e['severity'], $entries));

        if ($worst === 'INFO') {
            $printer->setLastStatus('INFO');
            $printer->setLastError(null);
        } else {
            $printer->setLastStatus(mb_substr($worst, 0, self::STATUS_LENGTH));
            $printer->setLastError($this->textOf($this->entryWith($entries, $worst)));
        }

        $this->printers->persist($printer);

        $this->logOnce($params, 'sample:' . $printer->getName(), 'printer status sample', [
            'printer' => $printer->getName(),
        ], Level::Info);
    }

    private function resolve(mixed $id): ?Printer
    {
        // Not a name Postgres can hold, and compare, as text: see PrinterName::isAddressable(), which is this rule's
        // one copy, shared with /printers/sdp.
        if (!PrinterName::isAddressable($id)) {
            return null;
        }

        return $this->printers->findOneBy(['name' => $id]);
    }

    /**
     * The throttle key and the log label for an ID that named no printer. The missing, empty and non-string cases are
     * constants; a string is spread over a few buckets, so a device cannot mint keys by varying it.
     *
     * @return array{string, string}
     */
    private function unresolved(mixed $id): array
    {
        if ($id === null) {
            return ['no-id', '(no ID)'];
        }
        if (!is_string($id)) {
            return ['non-string-id', '(non-string ID)'];
        }
        if ($id === '') {
            return ['empty-id', '(empty ID)'];
        }

        $label = $this->label($id, '');

        return ['name-' . $this->bucket($label), $label];
    }

    /**
     * Entries are found anywhere in the document, root included, because the wrapper element is a guess too. The cost
     * of that breadth is that a block of older entries (a `<history>`) is collected as well, which is why a parsed
     * payload is sampled into the log rather than trusted silently.
     *
     * @return list<\SimpleXMLElement> empty exactly when `$problem` is set, to a message saying what was wrong
     */
    private function entries(mixed $status, ?string &$problem): array
    {
        if (!is_string($status)) {
            $problem = 'status is missing or not a string';

            return [];
        }
        if (trim($status) === '') {
            $problem = 'status is empty';

            return [];
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($status);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($xml === false) {
            $problem = 'status is not parseable XML';

            return [];
        }

        $found = array_values($xml->xpath('//servicestatus'));
        if ($found === []) {
            $problem = 'status has no servicestatus entries';
        }

        return $found;
    }

    /** The first entry whose severity is the one `worstSeverity()` picked, so the text comes from the entry that won. */
    private function entryWith(array $entries, string $worst): \SimpleXMLElement
    {
        foreach ($entries as $entry) {
            if (PrinterHealth::worstSeverity([$entry['severity']]) === $worst) {
                return $entry;
            }
        }

        throw new \LogicException('the worst severity came from one of the entries');
    }

    /** The device's own words, verbatim, cut to the column. */
    private function textOf(\SimpleXMLElement $entry): ?string
    {
        foreach (['message', 'servicename'] as $attribute) {
            $text = (string) $entry[$attribute];
            if ($text !== '') {
                return mb_substr($text, 0, self::ERROR_LENGTH);
            }
        }

        return null;
    }

    /** A short, printable form of something the device sent, for a log line. */
    private function label(mixed $value, string $fallback): string
    {
        if (!is_string($value)) {
            return $fallback;
        }
        if (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            $value = bin2hex($value);
        }

        return mb_substr($value, 0, 100);
    }

    private function bucket(string $label): string
    {
        return (string) (crc32($label) % self::BUCKETS);
    }

    /**
     * Log once per hour per `$key`. The key must be one the code or the database fixes, never the device's own string
     * (see LogThrottle); `$context` is where the device's words go.
     *
     * @param array<mixed> $params
     * @param array<string, mixed> $context
     */
    private function logOnce(array $params, string $key, string $message, array $context, Level $level = Level::Warning): void
    {
        $suppressed = $this->throttle->claim('status:' . $key, self::LOG_WINDOW_SECONDS);
        if ($suppressed === null) {
            return;
        }

        $this->logger->log($level, $message, $context + ['suppressed' => $suppressed, 'body' => $this->capture($params)]);
    }

    /**
     * The request, as JSON, with Status ahead of anything verbose, every value cut, and the field count capped, so the
     * line is bounded by the caps and not by the request, and the one value worth capturing is never what is cut.
     *
     * @param array<mixed> $params
     */
    private function capture(array $params): string
    {
        $ordered = [];
        foreach (['ConnectionType', 'ID', 'Status'] as $first) {
            if (array_key_exists($first, $params)) {
                $ordered[$first] = $params[$first];
            }
        }
        foreach ($params as $name => $value) {
            if (count($ordered) >= self::LOGGED_FIELDS) {
                break;
            }
            $ordered[$name] ??= $value;
        }

        $flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        $cut = [];
        foreach ($ordered as $name => $value) {
            $text = is_string($value) ? $value : (string) json_encode($value, $flags);
            $cut[substr((string) $name, 0, 100)] = substr($text, 0, self::CAPTURE_FIELD_LENGTH);
        }

        return mb_substr((string) json_encode($cut, $flags), 0, self::CAPTURE_TOTAL_LENGTH);
    }
}
