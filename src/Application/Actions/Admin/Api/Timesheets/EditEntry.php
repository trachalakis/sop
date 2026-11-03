<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Timesheets;

use Application\Actions\UsersApp\Api\HoursRefusal;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `PUT /admin/api/timesheets/entries/{scanId}` `{checkIn, checkOut|null}` (spec 2026-11-03-timesheets-page §1.5):
 * sets the two instants of an existing entry and NOTHING else - the snapshotted rate and roles stay as the clock
 * recorded them. The lock is the entry's PERSON's, never the session user's: it is the manager editing someone
 * else's row, and the person who can race them is that someone else's toggle.
 *
 * An entry that is already out of bounds (inverted, ending in the future, over 16 h - the live typos) is editable
 * towards a valid value: the rules in {@see TimesheetWriter::validate()} look at the NEW times only, never the
 * stored ones. Only this entry is checked for overlap; two other entries that overlap each other do not matter.
 */
final class EditEntry extends TimesheetEntryAction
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

        return $this->run($response, $personId, function (DateTimeImmutable $now) use ($scanId, $personId, $body): array {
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

            return $this->answer('edited', $personId, $in, $now, $scan);
        });
    }
}
