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
 * `POST /admin/api/print-jobs/{id}/move` with `{printer: <id>}`: send a job to another printer (spec
 * 2026-11-02-print-queue-page 1.6).
 *
 * Sets the job's `printer` to the target's NAME and `requeue()`s it, in one transaction. The rules, each with its
 * reason:
 *
 * - **Failed, or pending and not in flight.** A job in flight is 409 `printing`: a Move resets `last_attempted_at`,
 *   which would let the second printer claim what the first is printing - a dish cooked twice. `completed` and
 *   `cancelled` are 409 naming the state.
 * - **Refused for a stranded job** (409), exactly as Retry is: moving a five-month-old bill onto a healthy printer is how
 *   it gets printed, and `requeue()` has no age rule of its own. The test is `isYoungEnoughToQueue()`, the queue's own bound.
 * - **The target is read by id, inside the transaction**, fresh from the database: it must exist (404), be active
 *   (422 - any raster prints anywhere, but a parked printer is not a place to send paper) and differ from the job's own
 *   printer (422). The job holds a printer NAME, not an id, so "differs" is a comparison of names.
 */
final class MoveJob
{
    public function __construct(private QueueSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $targetId = RouteId::from($body['printer'] ?? null);
        if ($targetId === null) {
            return QueueRefusal::invalid(['printer' => 'Επιλέξτε εκτυπωτή'])->respond($response);
        }
        $id = RouteId::from($args['id'] ?? null);

        $outcome = $this->support->write(function ($now) use ($id, $targetId) {
            $job = $this->support->lockedJob($id);
            if ($job === null) {
                return QueueRefusal::notFound();
            }
            if (!in_array($job->getStatus(), [PrintJobStatus::failed->value, PrintJobStatus::pending->value], true)) {
                return $this->support->wrongState($job, $now);
            }
            if ($job->isInFlight($now)) {
                return $this->support->inFlight();
            }
            if (!$job->isYoungEnoughToQueue($now)) {
                return $this->support->stranded();
            }

            $target = $this->support->freshPrinter($targetId);
            if ($target === null) {
                return QueueRefusal::notFound('Ο εκτυπωτής δεν βρέθηκε');
            }
            if (!$target->getIsActive()) {
                return QueueRefusal::invalid(['printer' => 'Ο εκτυπωτής είναι ανενεργός']);
            }
            if ($target->getName() === $job->getPrinter()) {
                return QueueRefusal::invalid(['printer' => 'Η εργασία είναι ήδη σε αυτόν τον εκτυπωτή']);
            }

            $job->setPrinter($target->getName());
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
