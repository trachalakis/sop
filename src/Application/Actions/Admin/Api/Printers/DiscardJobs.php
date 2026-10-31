<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Http\JsonResponse;
use Domain\Enums\PrintJobStatus;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/printers/{id}/discard`: delete this printer's failures that Try again cannot recover (spec
 * 2026-10-30-printers-page-design 1.7).
 *
 * It is the complement of `RetryJobs`: a failed job is retryable, or it is discardable, and never both, because both
 * ask `PrintJob::isRetryable()` of the same instant. A failure older than `PrinterHealth::STRANDED_AFTER_SECONDS`
 * is the one the queue will never hand out again, so the owner clears those deliberately instead of queueing them
 * into a loop. The 37 on this install are all of that kind.
 *
 * **It deletes only `failed` rows.** A `pending` job is work that has not printed yet and a `completed` one is the
 * record of work that did, so neither is this button's to remove, however old. And a FRESH failure survives it: the
 * owner may still press Try again on that, and a discard that took it would turn a recoverable job into a lost one
 * -- a job's content exists nowhere else.
 *
 * A POST rather than a DELETE: it names no single resource, and the page sends it with `X-Requested-With` like any
 * other write.
 */
final class DiscardJobs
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

        $now = $this->support->now();
        $discarded = 0;
        foreach ($this->support->jobs()->findBy(['printer' => $printer->getName(), 'status' => PrintJobStatus::failed]) as $job) {
            if (!$job->isRetryable($now)) {
                $this->support->em()->remove($job);
                $discarded++;
            }
        }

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
