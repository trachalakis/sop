<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Rota;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Serializers\RotaSerializer;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Repositories\RolesRepository;
use Domain\Repositories\RotaShiftsRepository;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/rota?date=YYYY-MM-DD` (spec 2026-11-09-rota-design): one rota date, every planned shift on it.
 * {@see self::payload()} is the one builder; the page action and every write answer it, so first paint and a refresh
 * cannot disagree. Planned shifts only: nothing here reads or writes `scans`.
 *
 *  - One `$now`, built in Europe/Athens (nothing sets PHP's default), published as `serverNow` (ISO 8601 with offset).
 *  - The Rota is a PLANNING tool, so navigation is unbounded: any well-formed, real `YYYY-MM-DD` - past or future - is
 *    honoured, and `hasPrev`/`hasNext` are always true. Only a missing or unusable date (garbled, an impossible
 *    calendar date, a NUL byte) opens TODAY, never a 422. `min`/`max` are informational and null (no bound exists).
 *  - Figures are {@see RotaSerializer}'s; this class resolves the day and assembles the payload.
 *
 * Cost: the schedulable roles, the active people (roles fetch-joined) and one shifts query, whatever the day holds.
 */
final class ListData
{
    private const DAY_NAMES = [
        1 => 'Δευτέρα', 2 => 'Τρίτη', 3 => 'Τετάρτη', 4 => 'Πέμπτη', 5 => 'Παρασκευή', 6 => 'Σάββατο', 7 => 'Κυριακή',
    ];

    private const MONTH_NAMES_GENITIVE = [
        1 => 'Ιανουαρίου', 2 => 'Φεβρουαρίου', 3 => 'Μαρτίου', 4 => 'Απριλίου', 5 => 'Μαΐου', 6 => 'Ιουνίου',
        7 => 'Ιουλίου', 8 => 'Αυγούστου', 9 => 'Σεπτεμβρίου', 10 => 'Οκτωβρίου', 11 => 'Νοεμβρίου', 12 => 'Δεκεμβρίου',
    ];

    public function __construct(
        private RotaShiftsRepository $shifts,
        private RolesRepository $roles,
        private UsersRepository $users
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $date = $request->getQueryParams()['date'] ?? null;

        return JsonResponse::ok($response, $this->payload(is_string($date) ? $date : null));
    }

    /**
     * @param DateTimeInterface|null $now the request's one clock; tests (and callers that hold it) pass it
     * @return array{
     *     date: array, serverNow: string, window: array, roles: list<array>, people: list<array>,
     *     shifts: list<array>, totals: array
     * }
     */
    public function payload(?string $date, ?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? HoursSupport::now());
        $today = $now->format('Y-m-d');
        $key = self::resolveDay($date, $today);

        $start = new DateTimeImmutable($key . ' 00:00:00', HoursSupport::zone());
        $built = RotaSerializer::build(
            $this->shifts->forDate($start),
            $this->users->activeWithRoles(),
            $this->roles->schedulable(),
            $start
        );

        return [
            'date' => [
                'key' => $key,
                'label' => self::label($start),
                'today' => $key === $today,
                'hasPrev' => true,
                'hasNext' => true,
                'min' => null,
                'max' => null,
            ],
            'serverNow' => HoursSupport::iso($now),
            'window' => $built['window'],
            'roles' => $built['roles'],
            'people' => $built['people'],
            'shifts' => $built['shifts'],
            'totals' => $built['totals'],
        ];
    }

    /** A real calendar `YYYY-MM-DD`, past or future, else today. */
    private static function resolveDay(?string $date, string $today): string
    {
        if ($date === null || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1) {
            return $today;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, HoursSupport::zone());
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            return $today;
        }

        return $date;
    }

    /** e.g. `Τρίτη 3 Νοεμβρίου 2026`. */
    private static function label(DateTimeInterface $day): string
    {
        return sprintf(
            '%s %d %s %d',
            self::DAY_NAMES[(int) $day->format('N')],
            (int) $day->format('j'),
            self::MONTH_NAMES_GENITIVE[(int) $day->format('n')],
            (int) $day->format('Y')
        );
    }
}
