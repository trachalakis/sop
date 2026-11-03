<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Timesheets;

use Application\Actions\UsersApp\Api\HoursRefusal;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `DELETE /admin/api/timesheets/entries/{scanId}` (spec 2026-11-03-timesheets-page §1.4/§1.5): a HARD delete - the
 * row leaves the table, with no soft-delete column and no audit trail (the owner's instruction), through the
 * existing {@see \Domain\Repositories\ScansRepository::delete()}. It is how a double check-in is repaired. No
 * validation applies: any entry, however out of bounds, may be deleted. Answers the person's refreshed page for the
 * month the deleted entry sat in.
 */
final class DeleteEntry extends TimesheetEntryAction
{
    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $scanId = self::idOf($args['scanId'] ?? '');
        $personId = $scanId === null ? null : $this->scans->ownerIdOf($scanId);
        if ($scanId === null || $personId === null) {
            return self::notFound($response, 'Η βάρδια δεν βρέθηκε');
        }

        return $this->run($response, $personId, function (DateTimeImmutable $now) use ($scanId, $personId): array {
            $scan = $this->scans->find($scanId);
            if ($scan === null) {
                throw new HoursRefusal(404, 'not_found', 'Η βάρδια δεν βρέθηκε');
            }
            $month = $scan->getCheckIn();
            $this->scans->delete($scan);

            return $this->answer('deleted', $personId, $month, $now);
        });
    }
}
