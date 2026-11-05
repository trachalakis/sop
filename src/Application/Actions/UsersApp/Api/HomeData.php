<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp\Api;

use Application\Http\JsonResponse;
use Application\Serializers\HoursSerializer;
use Application\Services\PermissionRule;
use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Entities\User;
use Domain\Repositories\ScansRepository;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /users-app/api/home` (spec 2026-11-05 employee home): what the employee's front door shows - who they are,
 * whether they are on shift, how much they have worked today, and which apps they may open.
 *
 * {@see self::payload()} is the one builder (the page and the post-toggle re-read both answer it). The user is the
 * session user; there is no user parameter anywhere.
 *
 *  - ONE `$now`, built in Athens ({@see HoursSupport::athens()}), decides the day, the running shift's elapsed time
 *    and `serverNow`.
 *  - `minutesToday` follows the Hours page's day rule and has no second one: a shift belongs to the Athens day of its
 *    CHECK-IN, selected by the same `findUserScans` window and summed with the same `Scan::getMinutes($now) ?? 0` as
 *    {@see ListHours} (an unaccountable row counts zero). A shift that crosses 05:00 or midnight stays with its
 *    check-in day. The RUNNING shift is added by the minutes `openShift.elapsedMinutes` publishes, so the card's
 *    status line and its total cannot disagree - except that a STALE running shift (forgotten, > 24 h) adds nothing,
 *    as it earns nothing on the card.
 *  - `apps` is the fixed entry-point list filtered through {@see PermissionRule::openable()} (`userMayOpen()` for many paths over one read of the rows), probed with each
 *    entry path exactly as the `Authorization` middleware receives it. A tile the user cannot open is omitted.
 */
final class HomeData
{
    /**
     * key => [label, entry path]. The path is both the permission probe and the tile's link. `hours` and `staff`
     * sit under `/users-app/*`, which this very request already passed.
     */
    public const APPS = [
        'orders' => ['Παραγγελίες', '/orders-app/'],
        'takeaway' => ['Take away', '/take-out/'],
        'reservations' => ['Κρατήσεις', '/reservations-app/'],
        'hours' => ['Οι ώρες μου', '/users-app/hours'],
        'staff' => ['Οι παραγγελίες μου', '/users-app/orders'],
        'shopping' => ['Λίστες αγορών', '/shopping-lists-app'],
        'office' => ['Διαχείριση', '/admin/'],
    ];

    public function __construct(
        private ScansRepository $scans,
        private UsersRepository $users,
        private PermissionRule $permissions
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $user = $this->users->find($_SESSION['user']->getId());
        if ($user === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Ο χρήστης δεν βρέθηκε');
        }

        return JsonResponse::ok($response, $this->payload($user));
    }

    public function payload(User $user, ?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? HoursSupport::now());

        $open = $this->scans->findOpenScans($user)[0] ?? null;
        $shift = $open === null ? null : HoursSerializer::openShift($open, $now);

        $minutesToday = $this->closedMinutesToday($user, $now);
        if ($shift !== null && !$shift['stale']) {
            $minutesToday += $shift['elapsedMinutes'];
        }

        return [
            'serverNow' => HoursSupport::iso($now),
            'user' => ['name' => $user->getFullName()],
            'shift' => $shift,
            'minutesToday' => $minutesToday,
            'apps' => $this->apps($user),
        ];
    }

    /** Σ minutes of the user's CLOSED shifts that checked in on $now's Athens day, counted as ListHours counts them. */
    private function closedMinutesToday(User $user, DateTimeImmutable $now): int
    {
        $dayStart = new DateTimeImmutable($now->format('Y-m-d') . ' 00:00:00', HoursSupport::zone());
        $period = new DatePeriod($dayStart, new DateInterval('P1D'), $dayStart->modify('+1 day'));

        $minutes = 0;
        foreach ($this->scans->findUserScans($user, $period) as $scan) {
            if ($scan->getCheckOut() !== null) {
                $minutes += $scan->getMinutes($now) ?? 0;
            }
        }

        return $minutes;
    }

    /** @return list<array{key: string, label: string, href: string}> */
    private function apps(User $user): array
    {
        $paths = array_map(static fn(array $app): string => $app[1], self::APPS);
        $openable = $this->permissions->openable($user, $paths);

        $apps = [];
        foreach (self::APPS as $key => [$label, $path]) {
            if (isset($openable[$key])) {
                $apps[] = ['key' => $key, 'label' => $label, 'href' => $path];
            }
        }

        return $apps;
    }
}
