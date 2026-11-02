<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp\Api;

use Application\Http\JsonResponse;
use Application\Serializers\HoursSerializer;
use Closure;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Domain\Repositories\ScansRepository;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /users-app/api/hours/toggle` (spec 2026-11-03 §1.2): the one write the employee's phone can make into the
 * payroll table, replacing `GET /users-app/clock`. The session user's own scans, never a parameter.
 *
 * What it does depends on the user's OPEN scans (check_out IS NULL), read under the per-user advisory lock that
 * {@see HoursSupport::write()} takes:
 *
 *  - none            -> a new scan: hourly_rate (NULL -> 0.0, the payload flags `no_rate`) and role names snapshotted,
 *                       check-in = now.                                                              `started`
 *  - one, < 60 s old -> the row is DELETED: a double-tap is not work. Exactly 60 s is a shift.       `discarded`
 *  - one, <= 24 h    -> check-out = now.                                                             `ended`
 *  - one, > 24 h     -> 409 `fields.status = stale`, nothing written: a forgotten shift is the manager's to repair.
 *  - two or more     -> 409 `fields.status = two_open`, nothing written: a corrupt state (the retired
 *                       clock threw on it); a repair is the back office's job, and the employee must not meet a 500.
 *
 * **One `$now`.** {@see HoursSupport::write()} builds it once, in Athens, after the lock is held; the check-in or
 * check-out is set from it and the very same instant goes to every figure of the answer. A second clock would
 * answer a just-ended shift as a check-out "in the future" - zero minutes, €0 (Task 1's caution). The stored
 * `Datetime` is therefore Athens-built too: the `scans` column is timestamptz and the mapping zone-less, so the
 * driver sends the wall-clock digits and Postgres reads them in the session zone, which
 * {@see \Application\Database\PinnedSessionZone} pins to Athens on every connection.
 *
 * The stale line is {@see HoursSupport::isStale()} and the double-tap line is {@see HoursSupport::isDoubleTap()};
 * neither number is written here, so the gate and the payload's `openShift.stale` cannot disagree.
 */
final class ToggleShift
{
    public const MESSAGE_STALE = 'Η βάρδιά σας έμεινε ανοιχτή για πάνω από 24 ώρες. Ενημερώστε τον διαχειριστή για να τη διορθώσει.';
    public const MESSAGE_TWO_OPEN = 'Υπάρχουν δύο ανοιχτές βάρδιες στο όνομά σας. Ενημερώστε τον διαχειριστή για να τις διορθώσει.';
    public const MESSAGE_CHANGED = 'Η βάρδιά σας άλλαξε την ώρα που πατήσατε. Δοκιμάστε ξανά.';

    /** @param Closure(): DateTimeImmutable|null $clock replaces the wall clock; tests only */
    public function __construct(
        private EntityManager $em,
        private ScansRepository $scans,
        private UsersRepository $users,
        private ListHours $hours,
        private ?Closure $clock = null,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $userId = (int) $_SESSION['user']->getId();

        try {
            $answer = HoursSupport::write($this->em, $userId, fn(DateTimeImmutable $now): array => $this->toggle($userId, $now), $this->clock);
        } catch (HoursRefusal $refusal) {
            return JsonResponse::error($response, $refusal->status, $refusal->errorCode, $refusal->getMessage(), $refusal->fields);
        }

        return JsonResponse::ok($response, $answer);
    }

    private function toggle(int $userId, DateTimeImmutable $now): array
    {
        $user = $this->users->find($userId);
        if ($user === null) {
            throw new HoursRefusal(404, 'not_found', 'Ο χρήστης δεν βρέθηκε');
        }

        $open = $this->scans->findOpenScans($user);

        if (count($open) > 1) {
            throw new HoursRefusal(409, 'conflict', self::MESSAGE_TWO_OPEN, ['status' => 'two_open']);
        }

        if ($open === []) {
            $scan = new Scan(
                $user->getHourlyRate() ?? 0.0,
                DateTime::createFromImmutable($now),
                null,
                $user,
                array_map(fn($role) => $role->getName(), $user->getRoles())
            );
            $this->em->persist($scan);
            $this->em->flush();

            $shift = HoursSerializer::span($scan, $now);
            if (HoursSerializer::hasNoRate($scan)) {
                $shift['reason'] = HoursSerializer::REASON_NO_RATE;
            }

            return $this->answer('started', $shift, $user, $now);
        }

        $scan = $open[0];

        if (HoursSupport::isStale($scan, $now)) {
            throw new HoursRefusal(409, 'conflict', self::MESSAGE_STALE, ['status' => 'stale']);
        }

        if (HoursSupport::isDoubleTap($scan, $now)) {
            // The DELETE floors the check-in the way isDoubleTap() does, so a sub-second-old scan discards cleanly.
            // Zero rows is therefore a true race only (an admin edit between our read and here, outside the lock);
            // that is why this branch has no deterministic test.
            if ($this->scans->deleteOpenScanYoungerThan($scan, $userId, $now, HoursSupport::DOUBLE_TAP_SECONDS) !== 1) {
                throw new HoursRefusal(409, 'conflict', self::MESSAGE_CHANGED, ['status' => 'changed']);
            }

            return $this->answer('discarded', null, $user, $now);
        }

        $scan->setCheckOut(DateTime::createFromImmutable($now));
        $this->em->flush();

        return $this->answer('ended', HoursSerializer::span($scan, $now), $user, $now);
    }

    private function answer(string $result, ?array $shift, User $user, DateTimeImmutable $now): array
    {
        $answer = $this->hours->payload($user, null, $now) + ['result' => $result];
        if ($shift !== null) {
            $answer['shift'] = $shift;
        }

        return $answer;
    }
}
