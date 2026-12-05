<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Attendance;

use Application\Actions\Admin\Api\Shared\EntryWriteHelpers;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManager;
use Domain\Repositories\ScansRepository;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The skeleton of the two Attendance writes (edit, delete). It is the Timesheets pair's twin on purpose: the PERSON is
 * resolved from the scan row as a bare id (so the lock is taken before anything is hydrated), every write runs inside
 * {@see \Application\Actions\UsersApp\Api\HoursSupport::write()} keyed on that person - the SAME advisory lock the
 * employee's clock toggle takes, so a manager's correction and that employee's live tap serialise - and the scan is
 * read AFTER the lock. The lock-and-answer plumbing is the shared {@see EntryWriteHelpers}.
 *
 * The ONE thing that differs from Timesheets: the answer is the refreshed {@see ListAttendance::payload()} for the DAY
 * the Attendance page is viewing (not a person's month), plus `result`. The viewed day rides along on the request (a
 * `day` in the body or the query); `ListAttendance::payload()` runs it through `resolveDay`, which defaults a missing
 * or garbled day to today, so a write can never 422 on the day.
 */
abstract class AttendanceEntryAction
{
    // run(), idOf(), body() and notFound() - the generic lock-and-answer skeleton, shared with the Timesheets writes.
    use EntryWriteHelpers;

    /** @param Closure(): DateTimeImmutable|null $clock replaces the wall clock; tests only */
    public function __construct(
        protected EntityManager $em,
        protected ScansRepository $scans,
        protected ListAttendance $attendance,
        private ?Closure $clock = null,
    ) {
    }

    /** @return array<string, mixed> the refreshed attendance day the page is viewing, plus `result`. */
    protected function answer(string $result, ?string $day, DateTimeInterface $now): array
    {
        return $this->attendance->payload($day, $now) + ['result' => $result];
    }

    /**
     * The day the page is viewing, as the request carries it: a `day` in the JSON body (the PUT) or in the query
     * string (the DELETE), whichever is present. It is passed on untrusted - {@see ListAttendance::payload()} cleans
     * a bad value to today - so a write never fails on the day it happens to be looking at.
     */
    protected static function viewedDay(Request $request, ?array $body): ?string
    {
        if ($body !== null && isset($body['day']) && is_string($body['day'])) {
            return $body['day'];
        }
        $day = $request->getQueryParams()['day'] ?? null;

        return is_string($day) ? $day : null;
    }
}
