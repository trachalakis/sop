<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Application\Serializers\PrintJobSerializer;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;
use Domain\Services\PrintJobCreator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/print-jobs/{id}/print-again`: reprint a finished job as a NEW row (spec
 * 2026-11-02-print-queue-page 1.6).
 *
 * Offered for `completed` and `cancelled` jobs only (a pending or failed one is Retry's or Move's, and would be a
 * duplicate of work still in the queue): 409 naming the state otherwise. The new row has the same printer name, xml and
 * title, fresh attempts, today's `created_at`, and `created_by` = the session user. **It goes through `PrintJobCreator`**,
 * the one way a job is created, which stamps the creator, cleans the title and prunes in its own transaction - so this
 * action neither hand-rolls a second creation nor prunes twice. The original is not touched: history is not rewritten.
 *
 * The original's printer is used as it is. A printer since deleted or parked is not refused here: the new job then sits
 * on the Pending chip, visible, where Send-elsewhere and Cancel apply, which is a better place for the owner to decide
 * than a dead end on a finished row.
 */
final class PrintAgain
{
    public function __construct(private QueueSupport $support, private PrintJobCreator $creator)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $id = RouteId::from($args['id'] ?? null);
        /** @var PrintJob|null $original */
        $original = $id === null ? null : $this->support->jobs()->find($id);
        if ($original === null) {
            return QueueRefusal::notFound()->respond($response);
        }
        $now = $this->support->now();
        if (!in_array($original->getStatus(), [PrintJobStatus::completed->value, PrintJobStatus::cancelled->value], true)) {
            return $this->support->wrongState($original, $now)->respond($response);
        }

        $job = $this->creator->create($original->getPrinter(), $original->getXml(), $original->getTitle(), $now);

        return JsonResponse::ok($response, $this->support->answer($request, [
            'job' => PrintJobSerializer::toArray($job, $this->support->now()),
            'fromJobId' => $original->getId(),
        ]), 201);
    }
}
