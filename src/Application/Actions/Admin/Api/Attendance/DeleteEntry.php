<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Attendance;

use Application\Actions\UsersApp\Api\HoursRefusal;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `DELETE /admin/api/attendance/entries/{scanId}?day=YYYY-MM-DD` (spec 2026-12-05-attendance-edit-delete): the
 * Attendance page's inline removal of one recorded shift. It is {@see \Application\Actions\Admin\Api\Timesheets\DeleteEntry}
 * with one difference - the answer is the attendance DAY the page is viewing, not a person's month: a HARD delete (the
 * row leaves the table, no soft-delete column and no audit trail) through {@see \Domain\Repositories\ScansRepository::delete()},
 * taken under the person's lock. No validation applies - any row, however out of bounds, open or closed, may be
 * deleted.
 */
final class DeleteEntry extends AttendanceEntryAction
{
    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $scanId = self::idOf($args['scanId'] ?? '');
        $personId = $scanId === null ? null : $this->scans->ownerIdOf($scanId);
        if ($scanId === null || $personId === null) {
            return self::notFound($response, 'Η βάρδια δεν βρέθηκε');
        }
        $day = self::viewedDay($request, null);

        return $this->run($response, $personId, function (DateTimeImmutable $now) use ($scanId, $day): array {
            $scan = $this->scans->find($scanId);
            if ($scan === null) {
                throw new HoursRefusal(404, 'not_found', 'Η βάρδια δεν βρέθηκε');
            }
            $this->scans->delete($scan);

            return $this->answer('deleted', $day, $now);
        });
    }
}
