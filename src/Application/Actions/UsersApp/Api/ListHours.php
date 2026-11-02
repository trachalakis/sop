<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp\Api;

use Application\Http\JsonResponse;
use Application\Serializers\HoursSerializer;
use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Domain\Repositories\ScansRepository;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /users-app/api/hours?month=YYYY-MM` (spec 2026-11-03 §1.2): the session user's own shifts, hours and pay.
 *
 * {@see self::payload()} is the one builder; the page action and the toggle answer it too, so first paint, the
 * poll and the post-toggle refresh cannot disagree. There is no user parameter anywhere: the user is the session
 * user and nothing in the query string reaches a query except a `month` that has been matched against
 * `YYYY-MM` and against the trailing-12 window first.
 *
 * Rules the figures follow:
 *  - One `$now` per request. It decides what counts as a future check-out, whether the open shift is stale, the
 *    elapsed time, and it is published as `serverNow`.
 *  - Money is the sum of per-scan `Scan::getSalary($now)` at the rate snapshotted on each row, never the user's
 *    current rate times hours. Figures are rounded to cents at the edge, so a month's `money` is the rounded
 *    SUM, which can differ by a cent from the sum of its rounded spans.
 *  - The running shift is in no total. `shifts` counts closed scans, unaccountable ones included (a shift that
 *    counts zero minutes is still a row somebody must look at); a month whose only row is the running shift is
 *    listed with `shifts: 0`.
 *  - A shift belongs to its check-in day and month in Athens time, which is also what `findUserScans` filters on.
 *  - Months are the trailing 12 (this one and the 11 before it). Day detail is the last {@see self::DETAIL_MONTHS};
 *    an older month answers its totals with `days: []`.
 *  - A `month` that is garbled, or valid but outside the trailing 12, opens the current month: never a 422, and
 *    never a fetch of rows beyond the window (the 2021 rows carry NULL rates).
 *
 * Grouping happens in PHP over ONE month-spanning fetch, not in SQL: money is `Scan::getSalary()`'s rule (whole
 * minutes, zero for an unaccountable row, a "now" test) and re-stating it in SQL would be a second copy of payroll
 * math; twelve months of one person's shifts is a few hundred rows.
 */
final class ListHours
{
    /** Months (counting the current one) that carry day-by-day spans. */
    public const DETAIL_MONTHS = 3;

    /** Months (counting the current one) listed and fetched. */
    public const WINDOW_MONTHS = 12;

    public function __construct(private ScansRepository $scans, private UsersRepository $users)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $user = $this->users->find($_SESSION['user']->getId());
        if ($user === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Ο χρήστης δεν βρέθηκε');
        }

        $month = $request->getQueryParams()['month'] ?? null;

        return JsonResponse::ok($response, $this->payload($user, is_string($month) ? $month : null));
    }

    /**
     * @param DateTimeInterface|null $now the request's one clock; callers that already hold it (the toggle) pass it
     */
    public function payload(User $user, ?string $month, ?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? HoursSupport::now());
        $zone = HoursSupport::zone();

        $currentMonth = $now->format('Y-m');
        $monthStart = new DateTimeImmutable($currentMonth . '-01 00:00:00', $zone);
        $windowStart = $monthStart->modify('-' . (self::WINDOW_MONTHS - 1) . ' months');
        $windowEnd = $monthStart->modify('+1 month');
        $detailFrom = $monthStart->modify('-' . (self::DETAIL_MONTHS - 1) . ' months')->format('Y-m');

        $selected = self::resolveMonth($month, $windowStart->format('Y-m'), $currentMonth);

        $scans = $this->scans->findUserScans(
            $user,
            new DatePeriod($windowStart, new DateInterval('P1D'), $windowEnd)
        );

        // month => ['shifts', 'minutes', 'money' (unrounded)], and the detail month's rows by Athens day.
        $totals = [];
        $byDay = [];
        foreach ($scans as $scan) {
            $key = HoursSupport::athens($scan->getCheckIn())->format('Y-m');
            $totals[$key] ??= ['shifts' => 0, 'minutes' => 0, 'money' => 0.0];

            if ($scan->getCheckOut() !== null) {
                $totals[$key]['shifts']++;
                $totals[$key]['minutes'] += $scan->getMinutes($now) ?? 0;
                $totals[$key]['money'] += HoursSerializer::salaryOf($scan, $now);
            }

            if ($key === $selected && $selected >= $detailFrom) {
                $byDay[HoursSupport::athens($scan->getCheckIn())->format('Y-m-d')][] = $scan;
            }
        }

        $months = [];
        foreach ($totals as $key => $figures) {
            $months[] = [
                'month' => $key,
                'shifts' => $figures['shifts'],
                'minutes' => $figures['minutes'],
                'money' => HoursSerializer::money($figures['money']),
                'current' => $key === $currentMonth,
            ];
        }
        usort($months, static fn(array $a, array $b): int => strcmp($b['month'], $a['month']));

        $open = $this->scans->findOpenScans($user)[0] ?? null;

        return [
            'me' => HoursSerializer::me($user),
            'openShift' => $open === null ? null : HoursSerializer::openShift($open, $now),
            'months' => $months,
            'detail' => [
                'month' => $selected,
                'minutes' => $totals[$selected]['minutes'] ?? 0,
                'money' => HoursSerializer::money($totals[$selected]['money'] ?? 0.0),
                'days' => $this->days($byDay, $now),
            ],
            'serverNow' => HoursSupport::iso($now),
        ];
    }

    /**
     * A well-formed `YYYY-MM` inside the trailing-12 window, else the current month. The string comparison is
     * sound because the format is fixed-width and zero-padded.
     */
    private static function resolveMonth(?string $month, string $first, string $current): string
    {
        if ($month === null || preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            return $current;
        }

        return $month >= $first && $month <= $current ? $month : $current;
    }

    /**
     * @param array<string, Scan[]> $byDay rows keyed by Athens date, in check-in order (the fetch is ordered)
     * @return list<array{date: string, spans: list<array>, flagged: bool}> newest day first
     */
    private function days(array $byDay, DateTimeInterface $now): array
    {
        krsort($byDay);

        $days = [];
        foreach ($byDay as $date => $scans) {
            $spans = array_map(static fn(Scan $s): array => HoursSerializer::span($s, $now), $scans);
            $days[] = [
                'date' => (string) $date,
                'spans' => $spans,
                'flagged' => count(array_filter($spans, static fn(array $s): bool => $s['open'] || isset($s['reason']))) > 0,
            ];
        }

        return $days;
    }
}
