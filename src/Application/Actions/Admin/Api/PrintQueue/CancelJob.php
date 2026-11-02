<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Application\Serializers\PrintJobSerializer;
use DomainException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/print-jobs/{id}/cancel`: cancel a pending or failed job (spec 2026-11-02-print-queue-page 1.6).
 *
 * **It never deletes.** The row keeps its xml, error and attempts and gains `cancelled_at`/`cancelled_by` (the session
 * user's full name); retention removes it seven days later. `PrintJob::cancel()` is the only way to cancel.
 *
 * **Nothing cancels a job in flight**: while it shows *Τυπώνεται* (handed out within the 60 s withhold) the device may
 * be mid-print, so this answers 409 `printing`. Past the withhold it works. A job already `completed` or `cancelled`
 * answers 409 naming that state (`cancel()` throws a DomainException, which is the entity refusing; the user sees the
 * state, not the developer message) - a stale tab clicking Cancel on a job the device has since printed gets the truth.
 */
final class CancelJob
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
            if ($job->isInFlight($now)) {
                return $this->support->inFlight();
            }
            try {
                $job->cancel($this->support->actor(), $now);
            } catch (DomainException) {
                return $this->support->wrongState($job, $now);
            }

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
