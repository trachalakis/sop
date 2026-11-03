<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Timesheets;

use Application\Actions\UsersApp\Api\HoursRefusal;
use DateTimeImmutable;
use Domain\Entities\Scan;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/timesheets/{personId}/entries` `{checkIn, checkOut|null}` (spec 2026-11-03-timesheets-page §1.5):
 * a manager adds a shift by hand. The scan is stamped with the person's CURRENT hourly rate and role names - a
 * hand-added shift has no historical rate to recover - exactly the snapshot the employee's own check-in takes.
 * `checkOut` null/'' adds an OPEN entry; unlike the toggle, a manager may add a second open one (they are the one
 * repairing a `two_open` state). Rules: {@see TimesheetWriter}; the lock and transaction: {@see TimesheetEntryAction}.
 */
final class AddEntry extends TimesheetEntryAction
{
    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $personId = self::idOf($args['personId'] ?? '');
        if ($personId === null) {
            return self::notFound($response, 'Ο υπάλληλος δεν βρέθηκε');
        }
        $body = self::body($request, $response);
        if ($body instanceof Response) {
            return $body;
        }

        // The person is locked by id alone: a key for an id that turns out not to exist holds nothing, and the 404 is
        // answered inside, from a row read AFTER the lock like everything else.
        return $this->run($response, $personId, function (DateTimeImmutable $now) use ($personId, $body): array {
            $user = $this->users->find($personId);
            if ($user === null) {
                throw new HoursRefusal(404, 'not_found', 'Ο υπάλληλος δεν βρέθηκε');
            }
            [$in, $out] = TimesheetWriter::parse($body);
            $refusal = TimesheetWriter::validate(null, $in, $out, $out === null ? [] : $this->scans->overlapCandidates($user, $in, $out));
            if ($refusal !== null) {
                throw $refusal;
            }

            $scan = new Scan(
                $user->getHourlyRate() ?? 0.0,
                $in,
                $out,
                $user,
                array_map(fn($role) => $role->getName(), $user->getRoles())
            );
            $this->em->persist($scan);
            $this->em->flush();

            return $this->answer('added', $personId, $in, $now, $scan);
        });
    }
}
