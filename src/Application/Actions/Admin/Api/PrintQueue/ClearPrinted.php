<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrintQueue;

use Application\Http\JsonResponse;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Domain\Enums\PrintJobStatus;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/print-jobs/clear-printed` with `{before: <ISO 8601>}`: delete every `completed` row in the TABLE that
 * the confirmation named (spec 2026-11-02-print-queue-page 1.6, claim 10), not just those the 24-hour Printed chip lists,
 * and answer `{deleted: n}`.
 *
 * **The dialog's number is what dies.** The payload publishes `counts.completedInTable` - every completed row, any age,
 * up to the second `serverNow` prints - and the dialog posts that same `serverNow` back as `before`. Only completed rows
 * whose clock, `COALESCE(last_attempted_at, created_at)` (retention's own, since there is no completed-at column), is at
 * or before it are deleted. A job that completes between the paint and the click is therefore not deleted unconfirmed
 * (to the extent that clock tells: it is the last HAND-OUT, a few seconds before the confirmation arrives, so a job handed
 * out just before `before` and confirmed just after is the one row that can slip into the delete). A missing or
 * unreadable `before` is 422: a bound-less clear is exactly what this parameter exists to prevent.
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
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $before = self::instant($body['before'] ?? null);
        if ($before === null) {
            return QueueRefusal::invalid(['before' => 'Λείπει η στιγμή της επιβεβαίωσης'])->respond($response);
        }

        $deleted = $this->support->write(fn ($now) => (int) $this->em->getConnection()->executeStatement(
            'DELETE FROM print_jobs
              WHERE status = :completed AND COALESCE(last_attempted_at, created_at) <= :before',
            ['completed' => PrintJobStatus::completed->value, 'before' => $before],
            ['completed' => Types::STRING, 'before' => Types::DATETIMETZ_IMMUTABLE]
        ));

        return JsonResponse::ok($response, $this->support->answer($request, ['deleted' => $deleted]));
    }

    /** An ISO 8601 instant WITH an offset (what `serverNow` is), with or without fractional seconds; anything else is null. */
    private static function instant(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        foreach ([DATE_ATOM, DATE_RFC3339_EXTENDED] as $format) {
            $at = DateTimeImmutable::createFromFormat($format, $value);
            if ($at !== false && DateTimeImmutable::getLastErrors() === false) {
                return $at;
            }
        }

        return null;
    }
}
