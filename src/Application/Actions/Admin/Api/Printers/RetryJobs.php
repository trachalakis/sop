<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Http\JsonResponse;
use Domain\Enums\PrintJobStatus;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/printers/{id}/retry`: put this printer's retryable failures back in the queue (spec
 * 2026-10-30-printers-page-design 1.7).
 *
 * **Only failures younger than `PrinterHealth::STRANDED_AFTER_SECONDS` move**, which is `PrintJob::isRetryable()`.
 * The guard is here and not in `PrintJob::requeue()` because `requeue()` is also how `UpdatePrintJob` reprints a
 * COMPLETED job, which `isRetryable()` refuses; the entity cannot hold a rule one of its callers legitimately
 * breaks. Re-queueing an older failure would either do nothing (`nextFor()` refuses it and `strandedFor()` re-fails
 * it on the next poll) or, if nothing polls, leave it `pending` for ever. The live queue is 37 failures all months
 * old, so on this install this endpoint requeues none, says so, and `DiscardJobs` is the button that applies.
 *
 * Nor does it touch anything that is not `failed`: a job already `pending` that was requeued would have its
 * `last_attempted_at` zeroed, which is what withholds a job that is printing right now, and the next poll would
 * hand the same bill out twice.
 *
 * The printer is the route's id; its NAME, read from the row, is what `print_jobs.printer` is matched on.
 */
final class RetryJobs
{
    public function __construct(private PrinterApiSupport $support, private ListPrinters $list)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $printer = $this->support->printerOr404((string) ($args['id'] ?? ''));
        if ($printer === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Ο εκτυπωτής δεν βρέθηκε');
        }

        // One instant for the whole decision, built in the zone the application keeps its clock in.
        $now = $this->support->now();
        $requeued = 0;
        foreach ($this->support->jobs()->findBy(['printer' => $printer->getName(), 'status' => PrintJobStatus::failed]) as $job) {
            if ($job->isRetryable($now)) {
                $job->requeue();
                $requeued++;
            }
        }

        // Nothing to requeue writes nothing, so it clears nothing: emptying the 12-hour APCu store for a no-op
        // sends every waiter app back to the database for an answer that did not change.
        if ($requeued > 0) {
            $this->support->flush();
        }

        return JsonResponse::ok($response, $this->list->payload() + [
            'printerId' => $printer->getId(),
            'requeued' => $requeued,
            'queued' => $this->support->jobs()->countFor($printer->getName()),
        ]);
    }
}
