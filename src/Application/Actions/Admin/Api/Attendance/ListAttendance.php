<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Attendance;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Serializers\AttendanceSerializer;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Repositories\ScansRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/attendance?day=YYYY-MM-DD` (spec 2026-11-03-whos-working-attendance): one Athens day, everyone who
 * checked in on it. {@see self::payload()} is the one builder; the page action and every poll answer it, so first
 * paint and a refresh cannot disagree. Read-only: nothing here writes `scans`.
 *
 *  - One `$now` per request, built in Europe/Athens (nothing sets PHP's default) and published as `serverNow`
 *    (ISO 8601 with offset). Today, "is it running" and every running figure derive from it, never a client clock.
 *  - A shift belongs to its CHECK-IN day in Athens: a check-out after midnight stays on the day the shift began.
 *  - The day is a well-formed, real `YYYY-MM-DD` inside [the earliest scan's day, today]; a missing, garbled, future
 *    or pre-history day opens TODAY - never a 422 (the Timesheets/Reports precedent). With no scan on record the
 *    range is just today.
 *  - Figures and statuses are {@see AttendanceSerializer}'s; this class resolves the day and assembles the payload.
 *
 * Cost: the earliest-day aggregate and one scans query (users and roles fetch-joined), whatever the day holds.
 */
final class ListAttendance
{
    private const DAY_NAMES = [
        1 => 'Δευτέρα', 2 => 'Τρίτη', 3 => 'Τετάρτη', 4 => 'Πέμπτη', 5 => 'Παρασκευή', 6 => 'Σάββατο', 7 => 'Κυριακή',
    ];

    private const MONTH_NAMES_GENITIVE = [
        1 => 'Ιανουαρίου', 2 => 'Φεβρουαρίου', 3 => 'Μαρτίου', 4 => 'Απριλίου', 5 => 'Μαΐου', 6 => 'Ιουνίου',
        7 => 'Ιουλίου', 8 => 'Αυγούστου', 9 => 'Σεπτεμβρίου', 10 => 'Οκτωβρίου', 11 => 'Νοεμβρίου', 12 => 'Δεκεμβρίου',
    ];

    public function __construct(private ScansRepository $scans)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $day = $request->getQueryParams()['day'] ?? null;

        return JsonResponse::ok($response, $this->payload(is_string($day) ? $day : null));
    }

    /**
     * @param DateTimeInterface|null $now the request's one clock; tests (and callers that hold it) pass it
     * @return array{
     *     day: array, serverNow: string, summary: array, onShiftNow: list<array>, rows: list<array>,
     *     totals: array, flaggedCount: int, banner: ?array
     * }
     */
    public function payload(?string $day, ?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? HoursSupport::now());
        $today = $now->format('Y-m-d');
        $min = min($this->scans->earliestScanDay() ?? $today, $today);
        $key = self::resolveDay($day, $min, $today);

        $start = new DateTimeImmutable($key . ' 00:00:00', HoursSupport::zone());
        $built = AttendanceSerializer::build($this->scans->scansCheckedInOnDay($start), $now);

        return [
            'day' => [
                'key' => $key,
                'label' => self::label($start),
                'today' => $key === $today,
                'hasPrev' => $key > $min,
                'hasNext' => $key < $today,
                'min' => $min,
                'max' => $today,
            ],
            'serverNow' => HoursSupport::iso($now),
            'summary' => $built['summary'],
            'onShiftNow' => $built['onShiftNow'],
            'rows' => $built['rows'],
            'totals' => $built['totals'],
            'flaggedCount' => $built['flaggedCount'],
            'banner' => $built['banner'],
        ];
    }

    /** A real calendar `YYYY-MM-DD` inside [min, today], else today. Fixed-width, so strings compare. */
    private static function resolveDay(?string $day, string $min, string $today): string
    {
        if ($day === null || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day) !== 1) {
            return $today;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $day, HoursSupport::zone());
        if ($parsed === false || $parsed->format('Y-m-d') !== $day) {
            return $today;
        }

        return $day >= $min && $day <= $today ? $day : $today;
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
