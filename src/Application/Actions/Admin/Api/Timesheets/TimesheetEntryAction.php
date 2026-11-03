<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Timesheets;

use Application\Actions\UsersApp\Api\HoursRefusal;
use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Scan;
use Domain\Repositories\ScansRepository;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The skeleton of the three Timesheets writes (add, edit, delete), so they cannot differ in the parts that matter:
 *
 *  1. the PERSON is resolved first, from the route (add) or from the scan row (edit, delete), as a bare id - nothing
 *     is hydrated yet;
 *  2. everything else runs inside {@see HoursSupport::write()} keyed on that person: the SAME `pg_advisory_xact_lock`
 *     the employee's clock toggle takes, so a manager's save and the employee's tap serialise instead of
 *     interleaving. The scan, the person and the overlap candidates are all read AFTER the lock is held, so they
 *     are what the other writer committed, not what was there before the wait;
 *  3. the answer is the refreshed {@see ListTimesheet::payload()} for that person and that entry's month, built from
 *     the write's one `$now`, plus `result` (and `entryId` where one remains).
 *
 * A {@see HoursRefusal} thrown inside rolls the whole write back and is answered as the house JSON error.
 */
abstract class TimesheetEntryAction
{
    /** @param Closure(): DateTimeImmutable|null $clock replaces the wall clock; tests only */
    public function __construct(
        protected EntityManager $em,
        protected ScansRepository $scans,
        protected UsersRepository $users,
        protected ListTimesheet $timesheet,
        private ?Closure $clock = null,
    ) {
    }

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

    /** @return array<string, mixed> the refreshed page for the person and the month the entry sits in */
    protected function answer(string $result, int $personId, DateTimeInterface $monthOf, DateTimeInterface $now, ?Scan $entry = null): array
    {
        $answer = $this->timesheet->payload($personId, HoursSupport::athens($monthOf)->format('Y-m'), $now) + ['result' => $result];
        if ($entry !== null) {
            $answer['entryId'] = $entry->getId();
        }

        return $answer;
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
