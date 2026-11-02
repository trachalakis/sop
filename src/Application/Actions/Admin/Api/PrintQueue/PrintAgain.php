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
 * **The original's printer must exist and be active (422 otherwise).** `Sdp` never reads `is_active`, so a parked printer
 * that still polls WOULD print the reprint - the reason a Move to one is refused (1.6) applies to a reprint just as well -
 * and a printer that is gone leaves a pending row no device ever claims or strands. The printer is read by name through
 * the same `FOR SHARE` read Move's target uses, inside the transaction that creates the job, so a delete or park cannot
 * land between the check and the write. The messages name the remedy that exists: this verb has no other target.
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

        // The creator prunes inside its own (nested) transaction, so this one does not prune a second time.
        $job = $this->support->write(function ($now) use ($original) {
            if (!in_array($original->getStatus(), [PrintJobStatus::completed->value, PrintJobStatus::cancelled->value], true)) {
                return $this->support->wrongState($original, $now);
            }
            $printer = $this->support->freshPrinterNamed($original->getPrinter());
            if ($printer === null) {
                return QueueRefusal::invalid(['printer' => sprintf(
                    'Ο εκτυπωτής «%s» δεν υπάρχει πια — δημιουργήστε τον ξανά στους Εκτυπωτές για να τυπώσετε ξανά',
                    $original->getPrinter()
                )]);
            }
            if (!$printer->getIsActive()) {
                return QueueRefusal::invalid(['printer' => sprintf(
                    'Ο εκτυπωτής «%s» είναι ανενεργός — ενεργοποιήστε τον στους Εκτυπωτές για να τυπώσετε ξανά',
                    $original->getPrinter()
                )]);
            }

            return $this->creator->create($original->getPrinter(), $original->getXml(), $original->getTitle(), $now);
        }, prune: false);
        if ($job instanceof QueueRefusal) {
            return $job->respond($response);
        }

        return JsonResponse::ok($response, $this->support->answer($request, [
            'job' => PrintJobSerializer::toArray($job, $this->support->now()),
            'fromJobId' => $original->getId(),
        ]), 201);
    }
}
