<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Timesheets;

use Application\Actions\Admin\Api\Shared\EntryWriteHelpers;
use Application\Actions\UsersApp\Api\HoursRefusal;
use Application\Actions\UsersApp\Api\HoursSupport;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Scan;
use Domain\Repositories\ScansRepository;
use Domain\Repositories\UsersRepository;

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
    // run(), idOf(), body() and notFound() - the generic lock-and-answer skeleton, shared with the Attendance writes.
    use EntryWriteHelpers;

    /** @param Closure(): DateTimeImmutable|null $clock replaces the wall clock; tests only */
    public function __construct(
        protected EntityManager $em,
        protected ScansRepository $scans,
        protected UsersRepository $users,
        protected ListTimesheet $timesheet,
        private ?Closure $clock = null,
    ) {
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
}
