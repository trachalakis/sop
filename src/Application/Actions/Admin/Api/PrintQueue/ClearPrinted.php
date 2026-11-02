<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Application\Http\JsonResponse;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Domain\Enums\PrintJobStatus;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/print-jobs/clear-printed`: delete every `completed` row in the TABLE (spec
 * 2026-11-02-print-queue-page 1.6, claim 10), not just those the 24-hour Printed chip lists, and answer `{deleted: n}`
 * with that table-wide count - the number the confirmation dialog names.
 *
 * **Only `completed`.** A failed job is evidence, a pending one is work, a cancelled one is history retention owns.
 * This is one of the two places a job is ever deleted (the other is retention), and it is a bulk DELETE in the status
 * column's own terms, so there is no per-row path for a wrong row to take. The retention prune runs after it in the same
 * transaction, as for every queue write; the count is the clear's alone.
 */
final class ClearPrinted
{
    public function __construct(private QueueSupport $support, private EntityManager $em)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $deleted = $this->support->write(fn ($now) => (int) $this->em->getConnection()->executeStatement(
            'DELETE FROM print_jobs WHERE status = :completed',
            ['completed' => PrintJobStatus::completed->value],
            ['completed' => Types::STRING]
        ));

        return JsonResponse::ok($response, $this->support->answer($request, ['deleted' => $deleted]));
    }
}
