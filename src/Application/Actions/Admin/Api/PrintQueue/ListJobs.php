<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Application\Http\JsonResponse;
use Application\Serializers\PrintJobSerializer;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\PrintJobsRepository;
use Domain\Services\PrinterHealth;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/print-jobs?chip=`: the chip's rows, the count of EVERY chip, the printers' health and the server's
 * clock (spec 2026-11-02-print-queue-page 1.9).
 *
 * `payload()` is the one builder. The page action embeds it for first paint and every write action answers it, so the
 * first paint, the five-second poll and the answer to a click cannot disagree about what the queue holds.
 *
 * Windows per chip are the repository's (`PrintJobsRepository::findForChip()`, spec 1.5): the counts cover all five
 * whatever `chip` says, because the chip bar shows them all at once. An unknown or malformed `chip` is the default
 * rather than a 422: the page keeps its state in the URL, a bookmark outlives a chip's name, and the Reports page set
 * the precedent that a query the endpoint would refuse opens on the default instead.
 *
 * `serverNow` is what the front end measures relative times against, so a browser whose clock is wrong still reads
 * "3 min ago" correctly. It is built in Europe/Athens because nothing sets PHP's default zone (CLAUDE.md).
 *
 * `printers` is the health of the printers a row can name -- `{id, name, isActive, health, lastSeenAt}` and nothing
 * else; the Printers page owns the full card. A job's `printer` is a NAME with no foreign key, so a job whose printer
 * has gone simply has no entry here and the page shows the name alone.
 */
final class ListJobs
{
    public const TIMEZONE = 'Europe/Athens';

    public function __construct(
        private PrintJobsRepository $jobs,
        private PrintersRepository $printers
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $chip = $request->getQueryParams()['chip'] ?? null;

        return JsonResponse::ok($response, $this->payload(is_string($chip) ? $chip : PrintJobsRepository::DEFAULT_CHIP));
    }

    /**
     * @return array{jobs: list<array>, counts: array<string, int>, printers: list<array>, serverNow: string}
     */
    public function payload(string $chip): array
    {
        if (!in_array($chip, PrintJobsRepository::CHIPS, true)) {
            $chip = PrintJobsRepository::DEFAULT_CHIP;
        }

        // One instant for the rows, the counts, the health and serverNow.
        $now = new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE));

        $jobs = [];
        foreach ($this->jobs->findForChip($chip, $now) as $job) {
            $jobs[] = PrintJobSerializer::toArray($job, $now);
        }

        $printers = [];
        foreach ($this->printers->findBy([], ['name' => 'asc']) as $printer) {
            $printers[] = [
                'id' => $printer->getId(),
                'name' => $printer->getName(),
                'isActive' => $printer->getIsActive(),
                'health' => PrinterHealth::of($printer, $now),
                'lastSeenAt' => PrintJobSerializer::time(PrinterHealth::lastContact($printer), $now),
            ];
        }

        return [
            'jobs' => $jobs,
            'counts' => $this->jobs->chipCounts($now),
            'printers' => $printers,
            'serverNow' => PrintJobSerializer::time($now, $now),
        ];
    }
}
