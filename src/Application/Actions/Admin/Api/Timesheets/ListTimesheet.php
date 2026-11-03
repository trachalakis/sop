<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Timesheets;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Serializers\HoursSerializer;
use Application\Serializers\TimesheetSerializer;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Domain\Repositories\ScansRepository;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/timesheets?person=&month=YYYY-MM` (spec 2026-11-03-timesheets-page §1.2/§1.3): one person's one
 * month, day by day, with the month's roster beside it. {@see self::payload()} is the one builder; the page action
 * and every write answer it, so first paint, a refresh and a post-edit answer cannot disagree.
 *
 * Rules the figures follow:
 *  - One `$now` per request, built in Europe/Athens (nothing sets PHP's default). It decides which entries end in
 *    the future, which open ones are "today", and is published as `serverNow`.
 *  - Pay is the sum of per-scan `Scan::getSalary($now)` at the rate snapshotted on each row - never the person's
 *    current rate times hours. `person.rateNow` is context for a human and enters no figure. Money is rounded to
 *    cents at the edge, so a total is the rounded SUM, which can differ by a cent from the sum of rounded rows.
 *  - A shift belongs to its CHECK-IN day (and month) in Athens; a cross-midnight check-out stays on that day.
 *  - An open shift counts 0 minutes and 0 pay in every total (`minutes`/`pay` are null on its row). Open with a
 *    check-in today is `onShift` and carries no flag; open on an earlier day is `no_checkout`. An inverted or
 *    future-ending entry is `wrong`, worth 0. A closed entry with minutes but a NULL/0 snapshotted rate is
 *    `no_rate`, worth 0 (decided after `wrong`, instead of a time threshold). `issues` lists EVERY flagged entry
 *    (`no_checkout`, `over12`, `under1`, `wrong`, `no_rate`; never `onShift` or a clean one) and
 *    `kpis.needsLook`, the roster's `flagCount` and the banner are that one count: `needsLook === count(issues)`.
 *  - Months run from the month of the earliest scan on record to the current one. A `month` that is garbled, or
 *    outside that range, opens the current month; a `person` that is garbled or that no user has opens the first
 *    rostered person. Never a 422 (the Reports precedent).
 *  - The roster is everyone with a scan in the month, active or not (a leaver's payslip survives); for the CURRENT
 *    month the active people with no scans yet are listed too. A person that exists but is not rostered for the
 *    month (a leaver, looking at a month after they left) is still shown, with an empty month.
 *  - `days` lists every calendar day of a past month and, for the current one, every day up to today (or up to a
 *    later day that already holds an entry), each with its shifts - an empty `shifts` is a day off.
 *
 * Grouping happens in PHP: pay is `Scan::getSalary()`'s rule (whole minutes, zero when unaccountable, a "now"
 * test), and one person-month is a few hundred rows at most. Cost: the earliest-scan aggregate, the roster (1 + 1
 * for the current month), the person's own scans and their first scan (2).
 */
final class ListTimesheet
{
    public function __construct(private ScansRepository $scans, private UsersRepository $users)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $person = $query['person'] ?? null;
        $month = $query['month'] ?? null;

        return JsonResponse::ok($response, $this->payload(
            is_string($person) ? self::personIdOf($person) : null,
            is_string($month) ? $month : null
        ));
    }

    /**
     * @param DateTimeInterface|null $now the request's one clock; callers that already hold it (a write) pass it
     * @return array{
     *     person: ?array, roster: list<array>, month: array, kpis: array, days: list<array>, issues: list<array>,
     *     serverNow: string
     * }
     */
    public function payload(?int $personId, ?string $month, ?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? HoursSupport::now());
        $current = $now->format('Y-m');

        $earliest = $this->scans->earliestScanMonth();
        $first = $earliest === null ? $current : min(sprintf('%04d-%02d', $earliest['year'], $earliest['month']), $current);
        $selected = self::resolveMonth($month, $first, $current);
        [$year, $monthNo] = array_map('intval', explode('-', $selected));
        $isCurrent = $selected === $current;

        $roster = [];
        foreach ($this->scans->rosterForMonth($year, $monthNo, $isCurrent) as $entry) {
            $totals = self::totals($entry['scans'], $now);
            $roster[] = [
                'id' => $entry['user']->getId(),
                'name' => $entry['user']->getFullName(),
                'role' => TimesheetSerializer::roleOf($entry['user']),
                'minutes' => $totals['minutes'],
                'pay' => HoursSerializer::money($totals['pay']),
                'flagCount' => $totals['needsLook'],
            ];
        }
        usort($roster, static fn(array $a, array $b): int => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);

        $person = $personId === null ? null : $this->users->find($personId);
        if ($person === null && $roster !== []) {
            $person = $this->users->find($roster[0]['id']);
        }

        $payload = [
            'person' => null,
            'roster' => $roster,
            'month' => TimesheetSerializer::month($year, $monthNo, $isCurrent, $first, $current),
            'kpis' => ['daysWorked' => 0, 'minutes' => 0, 'pay' => 0.0, 'needsLook' => 0],
            'days' => [],
            'issues' => [],
            'serverNow' => HoursSupport::iso($now),
        ];
        if ($person === null) {
            return $payload;
        }

        $scans = $this->scans->scansForUserInMonth($person, $year, $monthNo);
        $totals = self::totals($scans, $now);
        $days = self::days($scans, $year, $monthNo, $isCurrent ? $now : null, $now);

        $payload['person'] = $this->person($person);
        $payload['kpis'] = [
            'daysWorked' => count(array_filter($days, static fn(array $d): bool => $d['shifts'] !== [])),
            'minutes' => $totals['minutes'],
            'pay' => HoursSerializer::money($totals['pay']),
            'needsLook' => $totals['needsLook'],
        ];
        $payload['days'] = $days;
        $payload['issues'] = self::issues($scans, $now);

        return $payload;
    }

    /** A positive id that fits the column, or null: an id beyond int4 would reach Postgres as an error, not a miss. */
    private static function personIdOf(string $raw): ?int
    {
        if (preg_match('/\A[1-9]\d{0,9}\z/', $raw) !== 1 || (int) $raw > 2147483647) {
            return null;
        }

        return (int) $raw;
    }

    /** A well-formed `YYYY-MM` inside [first, current], else the current month. Fixed-width, so strings compare. */
    private static function resolveMonth(?string $month, string $first, string $current): string
    {
        if ($month === null || preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            return $current;
        }

        return $month >= $first && $month <= $current ? $month : $current;
    }

    /** @return array{id: int, name: string, role: string, rateNow: ?float, since: ?string} */
    private function person(User $user): array
    {
        $since = $this->scans->earliestScanMonth($user);

        return [
            'id' => $user->getId(),
            'name' => $user->getFullName(),
            'role' => TimesheetSerializer::roleOf($user),
            'rateNow' => $user->getHourlyRate(),
            'since' => $since === null ? null : sprintf('%04d-%02d', $since['year'], $since['month']),
        ];
    }

    /**
     * @param Scan[] $scans
     * @return array{minutes: int, pay: float, needsLook: int} pay unrounded
     */
    private static function totals(array $scans, DateTimeInterface $now): array
    {
        $totals = ['minutes' => 0, 'pay' => 0.0, 'needsLook' => 0];
        foreach ($scans as $scan) {
            $totals['minutes'] += TimesheetSerializer::countedMinutes($scan, $now);
            $totals['pay'] += TimesheetSerializer::countedPay($scan, $now);
            if (TimesheetSerializer::needsLook(TimesheetSerializer::flagOf($scan, $now))) {
                $totals['needsLook']++;
            }
        }

        return $totals;
    }

    /**
     * @param Scan[] $scans in check-in order
     * @param DateTimeInterface|null $upTo for the current month, "now": days after it are not listed, unless a
     *        scan already sits on one (a check-in keyed into the future must not vanish from the page)
     * @return list<array>
     */
    private static function days(array $scans, int $year, int $month, ?DateTimeInterface $upTo, DateTimeInterface $now): array
    {
        $byDay = [];
        foreach ($scans as $scan) {
            $byDay[(int) HoursSupport::athens($scan->getCheckIn())->format('j')][] = $scan;
        }

        $count = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), HoursSupport::zone()))->format('t');
        $last = $count;
        if ($upTo !== null) {
            $last = max((int) HoursSupport::athens($upTo)->format('j'), $byDay === [] ? 0 : max(array_keys($byDay)));
            $last = min($last, $count);
        }

        $days = [];
        for ($d = 1; $d <= $last; $d++) {
            $date = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $d), HoursSupport::zone());
            $weekday = (int) $date->format('N');
            $shifts = array_map(static fn(Scan $s): array => TimesheetSerializer::shift($s, $now), $byDay[$d] ?? []);
            $minutes = 0;
            $pay = 0.0;
            foreach ($byDay[$d] ?? [] as $scan) {
                $minutes += TimesheetSerializer::countedMinutes($scan, $now);
                $pay += TimesheetSerializer::countedPay($scan, $now);
            }

            $days[] = [
                'date' => $date->format('Y-m-d'),
                'weekday' => $weekday,
                'weekend' => $weekday >= 6,
                'shifts' => $shifts,
                'dayMinutes' => $minutes,
                'dayPay' => HoursSerializer::money($pay),
            ];
        }

        return $days;
    }

    /**
     * @param Scan[] $scans in check-in order
     * @return list<array>
     */
    private static function issues(array $scans, DateTimeInterface $now): array
    {
        $issues = [];
        foreach ($scans as $scan) {
            $flag = TimesheetSerializer::flagOf($scan, $now);
            if ($flag !== null) {
                $issues[] = TimesheetSerializer::issue($scan, $flag);
            }
        }

        return $issues;
    }
}
