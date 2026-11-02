<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Application\Serializers\PrintJobSerializer;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Repositories\PrintJobsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/print-jobs/{id}`: one job, WITH its `xml` (spec 2026-11-02-print-queue-page 1.8/1.9).
 *
 * It answers for ANY id that exists, whatever the job's status or age: the drawer is keyed by `?job=` so a link to a
 * failure can be pasted into a chat, and a link outlives every chip window (an 8-day-old cancelled row is outside all
 * of them and must still open). Only a missing id is a 404. The id goes through `RouteId`, so one past int4 is a 404
 * rather than a PostgreSQL 22003.
 */
final class GetJob
{
    public function __construct(private PrintJobsRepository $jobs)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $id = RouteId::from($args['id'] ?? null);
        $job = $id === null ? null : $this->jobs->find($id);
        if ($job === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η εργασία εκτύπωσης δεν βρέθηκε');
        }

        $now = new DateTimeImmutable('now', new DateTimeZone(ListJobs::TIMEZONE));

        // The row itself, as the brief says: the drawer measures time against the poll's `serverNow`.
        return JsonResponse::ok($response, PrintJobSerializer::toDetail($job, $now));
    }
}
