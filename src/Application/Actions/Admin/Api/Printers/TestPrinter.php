<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Http\JsonResponse;
use Domain\Services\PrintJobCreator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/printers/{id}/test`: queue one test page for a printer (spec 2026-10-30-printers-page-design 1.3).
 *
 * **The document is the browser's, and this action never reads it.** The page composes the test page with the
 * production composer (`receipt-canvas.js` and `ReceiptBuilder.canvasToEposXml()`), so it travels exactly the path a
 * real ticket travels: a 576 px raster, wrapped in ePOS. A document composed here would be the first text print this
 * system has ever made, over a codepage the device may not have for Greek -- a test page that prints while tickets
 * do not, or the reverse, answers the wrong question. So the body's `xml` is length-capped and stored as it came; it
 * is not parsed, validated as ePOS or sanitised, because any of those would be this action forming an opinion about
 * a format only the composer owns.
 *
 * **The printer is the route's id, never anything in the body.** `print_jobs.printer` holds a NAME, and a name a
 * client supplies is a name a client can aim at another printer's queue -- or at `"Bar\0junk"`, which libpq truncates
 * at the NUL and so matches `Bar`. The body is not consulted for one: a `printer` key in it is ignored.
 *
 * **It says `queued`, which is all it knows.** A printer that never polls leaves this job `pending` for ever, and
 * that is the answer the page exists to give. "Test page sent" is the one thing nothing here can know; the response
 * carries the job's id so the page can follow that one job, and the printer's refreshed `queued` counts.
 *
 * The job is created at "now" in Europe/Athens, never the host's zone, because `nextFor()` refuses a job older than
 * 48 hours and a created-at on the wrong side of a zone offset would be judged against the wrong clock.
 */
final class TestPrinter
{
    /**
     * The longest `xml` accepted, in bytes. A real ticket is a 576 px raster: the largest of the 37 jobs on this
     * install is 48 KB, so a megabyte is twenty times anything the composer has made while still refusing a body
     * that is a mistake or an attack. The cap is on BYTES, not characters, because it protects the row.
     */
    public const MAX_XML_BYTES = 1048576;

    /** The queue page's line for this job; the printer's name follows it, so two test pages tell apart. */
    public const TITLE = 'Δοκιμαστική σελίδα';

    public function __construct(private PrinterApiSupport $support, private ListPrinters $list, private PrintJobCreator $creator)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $printer = $this->support->printerOr404((string) ($args['id'] ?? ''));
        if ($printer === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Ο εκτυπωτής δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        $xml = $body['xml'] ?? null;
        if (!is_string($xml) || $xml === '') {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['xml' => 'Η σελίδα δοκιμής είναι κενή']);
        }
        if (strlen($xml) > self::MAX_XML_BYTES) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['xml' => 'Η σελίδα δοκιμής είναι υπερβολικά μεγάλη']);
        }

        // Not a reading of the document: the column is `text`, and PostgreSQL refuses a NUL byte or an invalid UTF-8
        // sequence in one with a driver exception, which would reach the page as a 500 for a body that is only wrong.
        if (str_contains($xml, "\0") || !mb_check_encoding($xml, 'UTF-8')) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['xml' => 'Η σελίδα δοκιμής δεν είναι έγκυρο κείμενο']);
        }

        $job = $this->creator->create($printer->getName(), $xml, self::TITLE . ' · ' . $printer->getName(), $this->support->now());
        // The creator has committed; this is the cache clear every printers write ends with, after the commit.
        $this->support->flush();

        return JsonResponse::ok(
            $response,
            $this->list->payload() + [
                'printerId' => $printer->getId(),
                'jobId' => $job->getId(),
                'queued' => $this->support->jobs()->countFor($printer->getName()),
            ],
            201
        );
    }
}
