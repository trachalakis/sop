<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/print-jobs/retry-all`: retry every failed job that can work (spec 2026-11-02-print-queue-page 1.6).
 *
 * Answers `{retried, skippedStranded}` beside the refreshed list: the page says "X μπήκαν ξανά στην ουρά · Y δεν μπορούν
 * (παλιές — ακυρώστε τις)". **Only `failed` rows are read at all**, so a pending job (possibly in flight), a completed
 * or a cancelled one cannot be requeued by this; of the failed ones only those that `isRetryable()` move, and the rest
 * are counted as stranded and left exactly as they are. The failed rows are locked and re-read, so a late device success
 * (`Sdp` completes a failed job whose print confirmation arrives late) cannot be overwritten back to pending.
 *
 * The 37 backlog rows on this install are all stranded, so today this answers `{retried: 0, skippedStranded: 37}`.
 */
final class RetryAllFailed
{
    public function __construct(private QueueSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $counts = $this->support->write(function ($now) {
            $retried = 0;
            $skipped = 0;
            foreach ($this->support->lockedFailed() as $job) {
                if ($job->isRetryable($now)) {
                    $job->requeue();
                    $retried++;
                } else {
                    $skipped++;
                }
            }

            return ['retried' => $retried, 'skippedStranded' => $skipped];
        });

        return JsonResponse::ok($response, $this->support->answer($request, $counts));
    }
}
