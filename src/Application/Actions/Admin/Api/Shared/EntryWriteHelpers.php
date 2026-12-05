<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Shared;

use Application\Actions\UsersApp\Api\HoursRefusal;
use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Closure;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The generic skeleton every scan-write action shares, whatever page it answers (Timesheets, Attendance): run the
 * work under the subject's advisory lock through {@see HoursSupport::write()} and answer it as JSON, parse a route id
 * and the JSON body, and shape the 404. It was extracted verbatim from the Timesheets `TimesheetEntryAction` so the
 * Attendance writes reuse the exact same lock-and-answer machinery rather than a copy of it.
 *
 * It carries NO page-specific knowledge: what the answer looks like (which page's payload, and the `result` beside it)
 * belongs to each action's own base, not here. The using class MUST declare the two properties {@see self::run()}
 * reads: `$em` (an `EntityManager`) and `$clock` (a nullable `Closure(): DateTimeImmutable`, the test clock).
 */
trait EntryWriteHelpers
{
    /** Runs the write for $personId under the lock and answers it. $work returns the JSON answer. */
    protected function run(Response $response, int $personId, Closure $work): Response
    {
        try {
            $answer = HoursSupport::write($this->em, $personId, $work, $this->clock);
        } catch (HoursRefusal $refusal) {
            return JsonResponse::error($response, $refusal->status, $refusal->errorCode, $refusal->getMessage(), $refusal->fields);
        }

        return JsonResponse::ok($response, $answer);
    }

    /** A positive id that fits an int4 column, or null (an id beyond it would reach Postgres as an error, not a miss). */
    protected static function idOf(mixed $raw): ?int
    {
        $raw = (string) $raw;
        if (preg_match('/\A[1-9]\d{0,9}\z/', $raw) !== 1 || (int) $raw > 2147483647) {
            return null;
        }

        return (int) $raw;
    }

    protected static function notFound(Response $response, string $what): Response
    {
        return JsonResponse::error($response, 404, 'not_found', $what);
    }

    protected static function body(Request $request, Response $response): array|Response
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
    }
}
