<?php

declare(strict_types=1);

namespace Application\Actions;

use Application\Services\LogThrottle;
use Application\Services\PrinterEndpointKey;
use DateTimeImmutable;
use Domain\Entities\Printer;
use Domain\Repositories\PrintersRepository;
use Domain\Services\PrinterHealth;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `/printers/status`: the device reports its own health (paper out, cover open, offline) and this records it on the
 * printer (spec 2026-10-29-printer-liveness 1.3).
 *
 * Nobody has ever seen a real SetStatus payload. The `ID` field, its being the printer's name, and the element and
 * attribute names below are all inferred from the code this replaced, so every one of them is allowed to be wrong: the
 * device always gets a normal answer, and whatever cannot be understood is logged (once per printer per hour) with the
 * whole body, which is how the real shape will be learned.
 */
final class PrinterStatus
{
    /** `printers.last_status` is varchar(32) and an unrecognised severity is stored verbatim. */
    private const STATUS_LENGTH = 32;

    /** `printers.last_error` is varchar(255). */
    private const ERROR_LENGTH = 255;

    /** Enough for any real status document; a hostile body is not logged in full. */
    private const LOGGED_BODY_LENGTH = 4000;

    private const LOG_WINDOW_SECONDS = 3600;

    public function __construct(
        private PrintersRepository $printers,
        private Logger $logger,
        private LogThrottle $throttle,
    ) {}

    public function __invoke(Request $request, Response $response, $args)
    {
        if (!PrinterEndpointKey::isAllowed($request)) {
            if ($this->throttle->allow('status:refused', self::LOG_WINDOW_SECONDS)) {
                $this->logger->warning('printer status refused: missing or wrong endpoint key');
            }

            return $response->withStatus(403);
        }

        $params = $request->getParsedBody();
        if (!is_array($params)) {
            $params = [];
        }

        if (($params['ConnectionType'] ?? null) === 'SetStatus') {
            $this->record($params);
        }

        $response->getBody()->write('');

        return $response;
    }

    /** @param array<mixed> $params */
    private function record(array $params): void
    {
        $printer = $this->resolve($params['ID'] ?? null);
        if ($printer === null) {
            $this->logOnce($params, $this->idLabel($params['ID'] ?? null), 'no printer could be identified');

            return;
        }

        // Whatever the body says, the device is talking to us.
        $printer->setLastSeenAt(new DateTimeImmutable());

        $entries = $this->entries($params['Status'] ?? null);
        if ($entries === null || $entries === []) {
            // Understood nothing: leave the recorded fault alone (silence is not recovery) and capture the shape.
            $this->logOnce(
                $params,
                $printer->getName(),
                $entries === null ? 'status body is not parseable XML' : 'status body has no servicestatus entries',
            );
            $this->printers->persist($printer);

            return;
        }

        $severities = array_map(static fn (\SimpleXMLElement $e) => $e['severity'], $entries);
        $worst = PrinterHealth::worstSeverity($severities);

        // null means an empty list and nothing else; '' is a real, unrecognised fault. Never test this with `!$worst`.
        if ($worst === null || $worst === 'INFO') {
            $printer->setLastStatus($worst === null ? null : 'INFO');
            $printer->setLastError(null);
        } else {
            $printer->setLastStatus(mb_substr($worst, 0, self::STATUS_LENGTH));
            $printer->setLastError($this->textOf($this->entryWith($entries, $worst)));
        }

        $this->printers->persist($printer);
    }

    private function resolve(mixed $id): ?Printer
    {
        // A string Postgres cannot hold as text would throw out of the query and turn into a 500.
        if (!is_string($id) || $id === '' || str_contains($id, "\0") || !mb_check_encoding($id, 'UTF-8')) {
            return null;
        }

        return $this->printers->findOneBy(['name' => $id]);
    }

    /** @return list<\SimpleXMLElement>|null null when the body is not parseable XML */
    private function entries(mixed $status): ?array
    {
        if (!is_string($status) || trim($status) === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($status);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($xml === false) {
            return null;
        }

        // Anywhere in the document, root included: the wrapper element is a guess too.
        $found = $xml->xpath('//servicestatus');

        return is_array($found) ? array_values($found) : [];
    }

    /** The first entry whose severity is the one `worstSeverity()` picked, so the text comes from the entry that won. */
    private function entryWith(array $entries, string $worst): \SimpleXMLElement
    {
        foreach ($entries as $entry) {
            if (PrinterHealth::worstSeverity([$entry['severity']]) === $worst) {
                return $entry;
            }
        }

        return $entries[0];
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

    private function idLabel(mixed $id): string
    {
        if (is_string($id) && $id !== '') {
            return mb_substr(mb_check_encoding($id, 'UTF-8') ? $id : bin2hex($id), 0, 100);
        }

        return is_string($id) ? '(empty ID)' : (is_null($id) ? '(no ID)' : '(non-string ID)');
    }

    /** @param array<mixed> $params */
    private function logOnce(array $params, string $who, string $why): void
    {
        if (!$this->throttle->allow('status:' . $who, self::LOG_WINDOW_SECONDS)) {
            return;
        }

        $body = json_encode($params, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $this->logger->warning('printer status not understood: ' . $why, [
            'printer' => $who,
            'body' => mb_substr(is_string($body) ? $body : '', 0, self::LOGGED_BODY_LENGTH),
        ]);
    }
}
