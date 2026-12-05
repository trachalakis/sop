<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Attendance;

use Application\Actions\Admin\Api\Timesheets\TimesheetWriter;
use Application\Actions\UsersApp\Api\HoursRefusal;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `PUT /admin/api/attendance/entries/{scanId}` `{checkIn, checkOut|null, day?}` (spec 2026-12-05-attendance-edit-delete):
 * the Attendance page's inline correction of one recorded shift. It is {@see \Application\Actions\Admin\Api\Timesheets\EditEntry}
 * with one difference - the answer is the attendance DAY the page is viewing, not a person's month: the same person
 * lock, the same {@see TimesheetWriter} rules (check-out <= check-in rolls +1 day once; over 16 h is a hard 422;
 * overlap against the person's OTHER CLOSED shifts is a 409; an out-of-bounds row is editable toward a valid value),
 * sets the two instants and nothing else (rate and roles stay as the clock snapshotted them). Any row is editable,
 * open or closed: the lock makes an open-row edit safe against the employee's own toggle.
 */
final class EditEntry extends AttendanceEntryAction
{
    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $scanId = self::idOf($args['scanId'] ?? '');
        $personId = $scanId === null ? null : $this->scans->ownerIdOf($scanId);
        if ($scanId === null || $personId === null) {
            return self::notFound($response, 'Η βάρδια δεν βρέθηκε');
        }
        $body = self::body($request, $response);
        if ($body instanceof Response) {
            return $body;
        }
        $day = self::viewedDay($request, $body);

        return $this->run($response, $personId, function (DateTimeImmutable $now) use ($scanId, $day, $body): array {
            // Read under the lock: a toggle that held it may have just ended or discarded this very row.
            $scan = $this->scans->find($scanId);
            if ($scan === null) {
                throw new HoursRefusal(404, 'not_found', 'Η βάρδια δεν βρέθηκε');
            }
            [$in, $out] = TimesheetWriter::parse($body);
            $refusal = TimesheetWriter::validate($scan, $in, $out, $out === null ? [] : $this->scans->overlapCandidates($scan->getUser(), $in, $out));
            if ($refusal !== null) {
                throw $refusal;
            }

            $scan->setCheckIn($in);
            $scan->setCheckOut($out);
            $this->em->flush();

            return $this->answer('edited', $day, $now);
        });
    }
}
