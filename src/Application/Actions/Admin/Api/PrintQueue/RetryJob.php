<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Application\Serializers\PrintJobSerializer;
use Domain\Enums\PrintJobStatus;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/print-jobs/{id}/retry`: put one failed job back in the queue (spec 2026-11-02-print-queue-page 1.6).
 *
 * **Only a `failed` job that `isRetryable()`**, the Printers page's own rule. A stranded one (older than
 * `PrinterHealth::STRANDED_AFTER_SECONDS`) answers 409 `stranded`: the queue would never hand it out, and a retry
 * that appeared to work would leave it pending for ever. A job in any other state answers 409 naming that state, and in
 * particular a `pending` job is never requeued - `requeue()` zeroes `last_attempted_at`, which is what withholds a job
 * that is printing right now, and the next poll would hand the same bill out twice. `requeue()` has no precondition of
 * its own; these are its guards.
 */
final class RetryJob
{
    public function __construct(private QueueSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $id = RouteId::from($args['id'] ?? null);

        $outcome = $this->support->write(function ($now) use ($id) {
            $job = $this->support->lockedJob($id);
            if ($job === null) {
                return QueueRefusal::notFound();
            }
            if ($job->getStatus() !== PrintJobStatus::failed->value) {
                return $this->support->wrongState($job, $now);
            }
            if (!$job->isRetryable($now)) {
                return $this->support->stranded();
            }
            $job->requeue();

            return $job;
        });
        if ($outcome instanceof QueueRefusal) {
            return $outcome->respond($response);
        }

        return JsonResponse::ok($response, $this->support->answer($request, [
            'job' => PrintJobSerializer::toArray($outcome, $this->support->now()),
        ]));
    }
}
