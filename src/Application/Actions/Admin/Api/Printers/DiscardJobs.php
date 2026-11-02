<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Actions\Admin\Api\PrintQueue\QueueSupport;
use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/printers/{id}/discard`: take this printer's failures that Try again cannot recover out of the queue
 * (spec 2026-10-30-printers-page-design 1.7; amended by 2026-11-02-print-queue-page 1.6).
 *
 * **Discard CANCELS; it no longer deletes.** The route, the button and the `discarded` count are unchanged, but each
 * affected row is now `PrintJob::cancel()`led - `status = cancelled`, `cancelled_at`, `cancelled_by` (the session
 * user) - so a failure the owner may be asked about next week is still in the table, with its xml and error, on the
 * queue page's Cancelled chip until retention removes it seven days later. It is the same transition the queue page's
 * Cancel makes, in one transaction (`QueueSupport::write()`), WITHOUT the retention prune: this is the Printers page's button, not a queue-page
 * write, and it has always touched failures and nothing else.
 *
 * It is the complement of `RetryJobs`: a failed job is retryable, or it is discardable, and never both, because both
 * ask `PrintJob::isRetryable()` of the same instant. A failure older than `PrinterHealth::STRANDED_AFTER_SECONDS`
 * is the one the queue will never hand out again, so the owner clears those deliberately instead of queueing them
 * into a loop. The 37 on this install are all of that kind.
 *
 * **It cancels only `failed` rows.** A `pending` job is work that has not printed yet and a `completed` one is the
 * record of work that did, so neither is this button's to touch, however old - and that also means no job can be in
 * flight here, which is a pending-only state. A FRESH failure survives it: the owner may still press Try again on that.
 * The figures the page reads back (`queued.failed`, `queued.retryable`) drop because the rows are no longer `failed`,
 * which needs no code of its own.
 *
 * A POST rather than a DELETE: it names no single resource, and the page sends it with `X-Requested-With` like any
 * other write.
 */
final class DiscardJobs
{
    public function __construct(
        private PrinterApiSupport $support,
        private ListPrinters $list,
        private QueueSupport $queue
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $printer = $this->support->printerOr404((string) ($args['id'] ?? ''));
        if ($printer === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Ο εκτυπωτής δεν βρέθηκε');
        }

        $discarded = $this->queue->write(function ($now) use ($printer): int {
            $by = $this->queue->actor();
            $cancelled = 0;
            foreach ($this->queue->lockedFailed($printer->getName()) as $job) {
                if (!$job->isRetryable($now)) {
                    $job->cancel($by, $now);
                    $cancelled++;
                }
            }

            return $cancelled;
        }, prune: false);

        // Nothing to cancel writes nothing, so it clears nothing: emptying the 12-hour APCu store for a no-op sends
        // every waiter app back to the database for an answer that did not change.
        if ($discarded > 0) {
            $this->support->flush();
        }

        return JsonResponse::ok($response, $this->list->payload() + [
            'printerId' => $printer->getId(),
            'discarded' => $discarded,
            'queued' => $this->support->jobs()->countFor($printer->getName()),
        ]);
    }
}
