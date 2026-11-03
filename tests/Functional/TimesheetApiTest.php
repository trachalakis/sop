<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Timesheets\ListTimesheet;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\Role;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * `GET /admin/api/timesheets` (spec 2026-11-03-timesheets-page §1.2/§1.3, claims 1, 2, 3, 8 and Review Focus 1, 2,
 * 5). Every payload is built at NOW = 2026-11-15 12:00 Athens (a Sunday), so the current month is 2026-11.
 *
 * The suite runs against the install's own database, rolled back per test, so the REAL staff's scans are in every
 * month from 2021-06. Anything that asserts a whole roster or the month range therefore uses 2019, which has no real
 * rows, and every current-month roster assertion picks the fixtures out by id. Populations are kept apart on
 * purpose: three distinct rates (two snapshots and a current one), a second person whose every figure differs from
 * the first's, one flag per row so a count is unambiguous.
 */
final class TimesheetApiTest extends DatabaseTestCase
{
    private const NOW = '2026-11-15 12:00:00';

    private function at(string $when): DateTime
    {
        return new DateTime($when, HoursSupport::zone());
    }

    private function now(string $when = self::NOW): DateTimeImmutable
    {
        return new DateTimeImmutable($when, HoursSupport::zone());
    }

    private function user(string $name, float $rate = 15.0, bool $active = true, array $roles = []): User
    {
        $user = new User($active, 'ts-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, $rate, $roles);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function scan(User $user, string $in, ?string $out, float $rate): Scan
    {
        $user = $this->em->getRepository(User::class)->find($user->getId());
        $scan = new Scan($rate, $this->at($in), $out === null ? null : $this->at($out), $user);
        $this->em->persist($scan);
        $this->em->flush();

        return $scan;
    }

    private function payload(?User $person, ?string $month = null, string $now = self::NOW): array
    {
        $this->em->clear();

        return $this->container->get(ListTimesheet::class)->payload($person?->getId(), $month, $this->now($now));
    }

    /** @return array<string, array> the days keyed by date */
    private function days(array $payload): array
    {
        $byDate = [];
        foreach ($payload['days'] as $day) {
            $byDate[$day['date']] = $day;
        }

        return $byDate;
    }

    /** @return array<string, array> the shifts of the days that have any, keyed by their check-in's date and time */
    private function shiftsByIn(array $payload): array
    {
        $out = [];
        foreach ($payload['days'] as $day) {
            foreach ($day['shifts'] as $shift) {
                $out[substr($shift['in'], 0, 16)] = $shift;
            }
        }

        return $out;
    }

    private function rosterRow(array $payload, User $user): ?array
    {
        foreach ($payload['roster'] as $row) {
            if ($row['id'] === $user->getId()) {
                return $row;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- claim 1: pay is the snapshots

    public function test_month_pay_sums_snapshotted_rates_across_a_raise(): void
    {
        // Three distinct rates: 6.0 and 8.5 were snapshotted on the rows, 11.0 is what the person earns now.
        $a = $this->user('Alpha Raise', 11.0);
        $this->scan($a, '2026-11-03 09:00', '2026-11-03 13:00', 6.0);   // 240 min -> 24.00
        $this->scan($a, '2026-11-04 09:00', '2026-11-04 14:00', 8.5);   // 300 min -> 42.50
        $this->scan($a, '2026-11-10 10:00', '2026-11-10 12:00', 8.5);   // 120 min -> 17.00
        // A second person whose minutes, rate and pay all differ, so a roster row cannot borrow the first's.
        $b = $this->user('Bravo Other', 20.0);
        $this->scan($b, '2026-11-03 09:00', '2026-11-03 12:00', 15.0);  // 180 min -> 45.00

        $payload = $this->payload($a);

        $this->assertSame(660, $payload['kpis']['minutes']);
        $this->assertSame(83.5, $payload['kpis']['pay'], 'snapshots: 24 + 42.5 + 17; current rate x hours would be 121');
        $this->assertSame(3, $payload['kpis']['daysWorked']);
        $this->assertSame(11.0, $payload['person']['rateNow'], 'the current rate is context only');
        $days = $this->days($payload);
        $this->assertSame(24.0, $days['2026-11-03']['dayPay']);
        $this->assertSame(42.5, $days['2026-11-04']['dayPay']);
        $this->assertSame(17.0, $days['2026-11-10']['dayPay']);
        $this->assertSame(240, $days['2026-11-03']['dayMinutes']);
        $shifts = $this->shiftsByIn($payload);
        $this->assertSame(24.0, $shifts['2026-11-03T09:00']['pay']);
        $this->assertSame(240, $shifts['2026-11-03T09:00']['minutes']);

        $rowA = $this->rosterRow($payload, $a);
        $rowB = $this->rosterRow($payload, $b);
        $this->assertSame([660, 83.5], [$rowA['minutes'], $rowA['pay']]);
        $this->assertSame([180, 45.0], [$rowB['minutes'], $rowB['pay']]);
        $this->assertSame('Alpha Raise', $rowA['name']);
        $this->assertSame(0, $rowA['flagCount']);
    }

    public function test_a_row_with_no_recorded_rate_is_worth_zero_and_does_not_throw(): void
    {
        $a = $this->user('Alpha Norate', 11.0);
        $scan = $this->scan($a, '2026-11-03 09:00', '2026-11-03 13:00', 6.0);
        $this->scan($a, '2026-11-04 09:00', '2026-11-04 11:00', 8.0);                    // 16.00
        $this->em->getConnection()->executeStatement('UPDATE scans SET hourly_rate = NULL WHERE id = ?', [$scan->getId()]);

        $payload = $this->payload($a);

        $this->assertSame(360, $payload['kpis']['minutes'], 'the hours are real');
        $this->assertSame(16.0, $payload['kpis']['pay'], 'the money of the NULL-rate row is not knowable, so 0');
        $this->assertSame('no_rate', $this->shiftsByIn($payload)['2026-11-03T09:00']['flag'], 'and it says so');
        $this->assertSame(0.0, $this->shiftsByIn($payload)['2026-11-03T09:00']['pay']);
        $this->assertNull($this->shiftsByIn($payload)['2026-11-04T09:00']['flag']);
        $this->assertSame(1, $payload['kpis']['needsLook']);
    }

    // ---------------------------------------------------------------- claim 2: open entries

    public function test_an_open_past_entry_is_zero_and_flags_no_checkout_but_today_is_on_shift(): void
    {
        $a = $this->user('Alpha Open', 10.0);
        $this->scan($a, '2026-11-06 09:00', '2026-11-06 17:00', 10.0);   // 480 min, 80.00, clean
        $past = $this->scan($a, '2026-11-05 18:00', null, 10.0);        // forgotten
        $today = $this->scan($a, '2026-11-15 09:00', null, 10.0);       // running

        $payload = $this->payload($a);
        $shifts = $this->shiftsByIn($payload);

        $p = $shifts['2026-11-05T18:00'];
        $this->assertSame($past->getId(), $p['id']);
        $this->assertTrue($p['open']);
        $this->assertFalse($p['onShift']);
        $this->assertSame('no_checkout', $p['flag']);
        $this->assertNull($p['minutes']);
        $this->assertNull($p['pay']);
        $this->assertNull($p['out']);

        $t = $shifts['2026-11-15T09:00'];
        $this->assertSame($today->getId(), $t['id']);
        $this->assertTrue($t['open']);
        $this->assertTrue($t['onShift']);
        $this->assertNull($t['flag'], 'running is not a problem');

        $this->assertSame(480, $payload['kpis']['minutes'], 'open shifts add no hours');
        $this->assertSame(80.0, $payload['kpis']['pay'], 'open shifts add no money');
        $this->assertSame(1, $payload['kpis']['needsLook'], 'only the forgotten one; the running one is not "needs a look"');
        $this->assertSame(1, $this->rosterRow($payload, $a)['flagCount']);
        $this->assertCount(1, $payload['issues']);
        $this->assertSame($past->getId(), $payload['issues'][0]['scanId']);
        $this->assertSame('no_checkout', $payload['issues'][0]['flag']);
        $this->assertSame('2026-11-05', $payload['issues'][0]['date']);
        $this->assertNull($payload['issues'][0]['out']);
        $days = $this->days($payload);
        $this->assertSame(0, $days['2026-11-05']['dayMinutes']);
        $this->assertSame(0.0, $days['2026-11-05']['dayPay']);
    }

    // ---------------------------------------------------------------- claim 3: thresholds, both sides

    public function test_over_12h_and_under_1h_flag_and_count_in_needs_look_both_sides(): void
    {
        $a = $this->user('Alpha Edges', 10.0);
        $this->scan($a, '2026-11-02 08:00', '2026-11-02 20:00', 10.0);   // 720 min: NOT over 12 h
        $over = $this->scan($a, '2026-11-03 08:00', '2026-11-03 20:01', 10.0);   // 721 min: over
        $this->scan($a, '2026-11-04 08:00', '2026-11-04 09:00', 10.0);   // 60 min: NOT under 1 h
        $under = $this->scan($a, '2026-11-05 08:00', '2026-11-05 08:59', 10.0);  // 59 min: under
        $this->scan($a, '2026-11-06 08:00', '2026-11-06 16:00', 10.0);   // clean
        // A second person with ONE flag, so the roster count is per person, and the KPI is the viewed one's.
        $b = $this->user('Bravo Edges', 12.0);
        $this->scan($b, '2026-11-03 09:00', '2026-11-03 09:10', 12.0);

        $payload = $this->payload($a);
        $shifts = $this->shiftsByIn($payload);

        $this->assertNull($shifts['2026-11-02T08:00']['flag']);
        $this->assertSame(720, $shifts['2026-11-02T08:00']['minutes']);
        $this->assertSame('over12', $shifts['2026-11-03T08:00']['flag']);
        $this->assertNull($shifts['2026-11-04T08:00']['flag']);
        $this->assertSame('under1', $shifts['2026-11-05T08:00']['flag']);
        $this->assertNull($shifts['2026-11-06T08:00']['flag']);

        $this->assertSame(2, $payload['kpis']['needsLook']);
        $this->assertSame(2, $this->rosterRow($payload, $a)['flagCount']);
        $this->assertSame(1, $this->rosterRow($payload, $b)['flagCount']);
        $this->assertSame(
            [[$over->getId(), 'over12'], [$under->getId(), 'under1']],
            array_map(static fn(array $i): array => [$i['scanId'], $i['flag']], $payload['issues'])
        );
        // The flagged hours still count: a flag is a prompt to look, not a deduction.
        $this->assertSame(720 + 721 + 60 + 59 + 480, $payload['kpis']['minutes']);
        $this->assertSame(1, $this->payload($b)['kpis']['needsLook']);
    }

    public function test_an_inverted_or_future_entry_shows_zero_and_a_wrong_flag(): void
    {
        $a = $this->user('Alpha Wrong', 10.0);
        $this->scan($a, '2026-11-02 09:00', '2026-11-02 11:00', 10.0);                         // 120 min, 20.00, clean
        $inverted = $this->scan($a, '2026-11-03 18:00', '2026-11-03 09:00', 50.0);              // backwards
        $future = $this->scan($a, '2026-11-15 10:00', '2026-11-15 18:00', 50.0);                // ends after NOW (12:00)

        $payload = $this->payload($a);
        $shifts = $this->shiftsByIn($payload);

        foreach (['2026-11-03T18:00' => $inverted, '2026-11-15T10:00' => $future] as $key => $scan) {
            $this->assertSame($scan->getId(), $shifts[$key]['id']);
            $this->assertSame('wrong', $shifts[$key]['flag'], $key . ' is a wrong recording, not "under 1h"');
            $this->assertSame(0, $shifts[$key]['minutes']);
            $this->assertSame(0.0, $shifts[$key]['pay']);
            $this->assertFalse($shifts[$key]['open']);
        }
        $this->assertSame(120, $payload['kpis']['minutes']);
        $this->assertSame(20.0, $payload['kpis']['pay']);
        $this->assertSame(2, $payload['kpis']['needsLook'], 'a wrong recording is something to fix: it counts');
        $this->assertSame(2, $this->rosterRow($payload, $a)['flagCount']);
        $this->assertSame(
            [[$inverted->getId(), 'wrong'], [$future->getId(), 'wrong']],
            array_map(static fn(array $i): array => [$i['scanId'], $i['flag']], $payload['issues']),
            'and the banner lists exactly what the KPI counts'
        );
        $this->assertSame($payload['kpis']['needsLook'], count($payload['issues']));
        $this->assertNotSame('', $payload['issues'][0]['why']);

        // The verdict is the clock's: one hour later the same row is a believable 8 h shift.
        $later = $this->payload($a, null, '2026-11-15 19:00:00');
        $this->assertNull($this->shiftsByIn($later)['2026-11-15T10:00']['flag']);
        $this->assertSame(480, $this->shiftsByIn($later)['2026-11-15T10:00']['minutes']);
    }

    // ---------------------------------------------------------------- no_rate, and one number for "needs a look"

    public function test_a_no_rate_entry_is_flagged_after_wrong_and_instead_of_a_threshold_and_needs_look_equals_the_issues(): void
    {
        $a = $this->user('Alpha Mixed', 10.0);
        // One flag per row, each on its own day, so every count is unambiguous.
        $noRateShort = $this->scan($a, '2026-11-02 09:00', '2026-11-02 09:30', 0.0);    // 30 min at rate 0: no_rate, NOT under1
        $wrong = $this->scan($a, '2026-11-03 18:00', '2026-11-03 09:00', 0.0);          // inverted at rate 0: wrong, NOT no_rate
        $under = $this->scan($a, '2026-11-04 09:00', '2026-11-04 09:20', 12.0);         // under1, has a rate
        $zero = $this->scan($a, '2026-11-05 09:00', '2026-11-05 09:00', 0.0);           // 0 min at rate 0: under1, NOT no_rate
        $noRateFull = $this->scan($a, '2026-11-06 08:00', '2026-11-06 16:00', 0.0);     // 480 min at rate 0: no_rate, hours count
        $this->scan($a, '2026-11-07 10:00', '2026-11-07 12:00', 10.0);                   // clean: 120 min, 20.00
        $open = $this->scan($a, '2026-11-08 18:00', null, 10.0);                         // no_checkout
        $over = $this->scan($a, '2026-11-09 08:00', '2026-11-09 21:00', 10.0);           // 780 min, 130.00: over12
        $this->scan($a, '2026-11-15 09:00', null, 10.0);                                 // on shift: no flag, not counted
        // A second person with a different count, so the roster badge is per person.
        $b = $this->user('Bravo Mixed', 12.0);
        $this->scan($b, '2026-11-03 09:00', '2026-11-03 17:00', 0.0);                    // one no_rate

        $payload = $this->payload($a);
        $shifts = $this->shiftsByIn($payload);

        $this->assertSame('no_rate', $shifts['2026-11-02T09:00']['flag']);
        $this->assertSame('wrong', $shifts['2026-11-03T18:00']['flag']);
        $this->assertSame('under1', $shifts['2026-11-04T09:00']['flag']);
        $this->assertSame('under1', $shifts['2026-11-05T09:00']['flag'], 'no minutes means no rate problem to speak of');
        $this->assertSame('no_rate', $shifts['2026-11-06T08:00']['flag']);
        $this->assertSame(0.0, $shifts['2026-11-06T08:00']['pay'], 'a no-rate row is worth 0 ...');
        $this->assertSame(480, $shifts['2026-11-06T08:00']['minutes'], '... for real hours');
        $this->assertNull($shifts['2026-11-07T10:00']['flag']);
        $this->assertSame('no_checkout', $shifts['2026-11-08T18:00']['flag']);
        $this->assertSame('over12', $shifts['2026-11-09T08:00']['flag']);
        $this->assertNull($shifts['2026-11-15T09:00']['flag']);
        $this->assertTrue($shifts['2026-11-15T09:00']['onShift']);

        $this->assertSame(
            [
                [$noRateShort->getId(), 'no_rate'], [$wrong->getId(), 'wrong'], [$under->getId(), 'under1'],
                [$zero->getId(), 'under1'], [$noRateFull->getId(), 'no_rate'], [$open->getId(), 'no_checkout'],
                [$over->getId(), 'over12'],
            ],
            array_map(static fn(array $i): array => [$i['scanId'], $i['flag']], $payload['issues'])
        );
        $this->assertSame(7, $payload['kpis']['needsLook']);
        $this->assertSame(count($payload['issues']), $payload['kpis']['needsLook'], 'the KPI and the banner are one number');
        $this->assertSame($payload['kpis']['needsLook'], $this->rosterRow($payload, $a)['flagCount']);
        $this->assertSame(1, $this->rosterRow($payload, $b)['flagCount']);
        $this->assertSame(1, $this->payload($b)['kpis']['needsLook']);
        $this->assertSame(30 + 0 + 20 + 0 + 480 + 120 + 780, $payload['kpis']['minutes']);
        $this->assertSame(4.0 + 20.0 + 130.0, $payload['kpis']['pay'], 'only the rows that have a rate pay');
        $this->assertSame('Χωρίς ωρομίσθιο — ορίστε το στο προσωπικό', $payload['issues'][0]['why']);
        $this->assertNotSame($payload['issues'][0]['why'], $payload['issues'][1]['why']);
    }

    // ---------------------------------------------------------------- claim 8: the roster

    public function test_the_roster_includes_a_leaver_with_scans_in_a_past_month(): void
    {
        $keeper = $this->user('Keeper Kappa', 9.0);
        $leaver = $this->user('Leaver Lamda', 7.0, false);
        $scanless = $this->user('Scanless Sigma', 8.0);
        $this->scan($leaver, '2019-05-06 09:00', '2019-05-06 17:00', 7.0);   // 480 -> 56.00
        $this->scan($leaver, '2019-05-07 09:00', '2019-05-07 13:00', 7.5);   // 240 -> 30.00
        $this->scan($keeper, '2019-05-06 10:00', '2019-05-06 12:00', 9.0);   // 120 -> 18.00

        $past = $this->payload($leaver, '2019-05');

        // 2019 holds no real rows, so the roster is exactly the two who worked, by name; the active person with
        // nothing in May (Sigma) is not on a PAST month's roster.
        $this->assertSame(
            [[$keeper->getId(), 120, 18.0], [$leaver->getId(), 720, 86.0]],
            array_map(static fn(array $r): array => [$r['id'], $r['minutes'], $r['pay']], $past['roster'])
        );
        $this->assertSame($leaver->getId(), $past['person']['id']);
        $this->assertSame(720, $past['kpis']['minutes']);
        $this->assertSame(86.0, $past['kpis']['pay']);
        $this->assertSame('2019-05', $past['month']['key']);
        $this->assertFalse($past['month']['current']);

        // The current month lists the ACTIVE people (scans or not) and not a leaver who did not work in it.
        $now = $this->payload(null);
        $this->assertNotNull($this->rosterRow($now, $keeper));
        $this->assertSame([0, 0.0, 0], [$this->rosterRow($now, $scanless)['minutes'], $this->rosterRow($now, $scanless)['pay'], $this->rosterRow($now, $scanless)['flagCount']]);
        $this->assertNull($this->rosterRow($now, $leaver));
        $this->assertTrue($now['month']['current']);
    }

    public function test_a_person_with_no_scans_in_the_month_renders_empty(): void
    {
        $a = $this->user('Alpha Quiet', 9.0);
        $leaver = $this->user('Leaver Quiet', 9.0, false);
        $this->scan($a, '2019-05-06 10:00', '2019-05-06 12:00', 9.0);
        $this->scan($leaver, '2019-05-06 10:00', '2019-05-06 12:00', 9.0);

        // An active person with nothing yet this month: on the roster, with an empty month.
        $now = $this->payload($a);
        $this->assertSame($a->getId(), $now['person']['id']);
        $this->assertSame('2019-05', $now['person']['since']);
        $this->assertSame(['daysWorked' => 0, 'minutes' => 0, 'pay' => 0.0, 'needsLook' => 0], $now['kpis']);
        $this->assertSame([], $now['issues']);
        $this->assertCount(15, $now['days'], 'the current month lists its days up to today');
        $this->assertSame([], array_merge(...array_column($now['days'], 'shifts')));
        $this->assertSame([0, 0], [$now['days'][0]['dayMinutes'], $now['days'][14]['dayMinutes']]);
        $this->assertNotNull($this->rosterRow($now, $a));

        // A leaver asked for by id in a month after they left: shown, empty, and NOT put on the roster.
        $this->em->clear();
        $left = $this->container->get(ListTimesheet::class)->payload($leaver->getId(), '2026-11', $this->now());
        $this->assertSame($leaver->getId(), $left['person']['id']);
        $this->assertSame(0, $left['kpis']['daysWorked']);
        $this->assertSame([], $left['issues']);
        $this->assertNull($this->rosterRow($left, $leaver));

        // A whole past month the person did not work in: every day, none with a shift; and nobody on the roster.
        $quiet = $this->payload($a, '2019-06');
        $this->assertCount(30, $quiet['days']);
        $this->assertSame([], $quiet['roster']);
        $this->assertSame(0, $quiet['kpis']['daysWorked']);

        // Nobody at all in the month and nobody asked for: no person, and still a well-formed payload.
        $nobody = $this->payload(null, '2019-06');
        $this->assertNull($nobody['person']);
        $this->assertSame([], $nobody['days']);
        $this->assertSame(['daysWorked' => 0, 'minutes' => 0, 'pay' => 0.0, 'needsLook' => 0], $nobody['kpis']);
        $this->assertSame('2019-06', $nobody['month']['key']);
    }

    // ---------------------------------------------------------------- the month range

    public function test_the_month_range_runs_from_the_earliest_scan_and_a_bad_month_opens_current(): void
    {
        // Earlier than anything the install holds (2021-06), so the floor can only come from this fixture.
        $zed = $this->user('Zed Earliest', 9.0);
        $aaa = $this->user('Aaa Later', 9.0);
        $this->scan($zed, '2019-03-10 10:00', '2019-03-10 12:00', 9.0);
        $this->scan($aaa, '2019-03-11 10:00', '2019-03-11 12:00', 9.0);
        $this->scan($aaa, '2019-04-11 10:00', '2019-04-11 12:00', 9.0);

        $default = $this->payload($zed);
        $this->assertSame(['2019-03', '2026-11'], $default['month']['range']);
        $this->assertSame('2026-11', $default['month']['key']);
        $this->assertSame('Νοέμβριος 2026', $default['month']['label']);

        $first = $this->payload($zed, '2019-03');
        $this->assertSame('2019-03', $first['month']['key'], 'the earliest month is reachable');
        $this->assertCount(31, $first['days']);
        $this->assertSame(['2019-03', '2026-11'], $first['month']['range']);
        $this->assertSame('2019-03', $first['person']['since']);
        $this->assertSame('2019-04', $this->payload($aaa, '2019-04')['month']['key']);
        // "since" is the PERSON's first scan, not the install's: this one's is a month after the earliest on record.
        $mid = $this->user('Mid Since', 9.0);
        $this->scan($mid, '2019-04-02 10:00', '2019-04-02 12:00', 9.0);
        $this->assertSame('2019-04', $this->payload($mid, '2019-04')['person']['since']);
        $this->assertSame(['2019-03', '2026-11'], $this->payload($mid, '2019-04')['month']['range']);

        $hostile = [
            null, '', '2019-02', '2026-12', '2027-01', '1999-01', 'garbage', '2026-13', '2026-00', '2026-1', '2019-3',
            "2019-03\0", '2019-03 ', " 2019-03", "2019-03'; DROP TABLE scans; --", '2019-03-01', '99999-01',
        ];
        foreach ($hostile as $month) {
            $this->assertSame('2026-11', $this->payload($zed, $month)['month']['key'], 'month=' . var_export($month, true));
        }

        // An unknown person opens the first rostered one (2019-03's roster by name: Aaa, then Zed) - no 422.
        foreach ([null, 999999999] as $person) {
            $this->em->clear();
            $payload = $this->container->get(ListTimesheet::class)->payload($person, '2019-03', $this->now());
            $this->assertSame($aaa->getId(), $payload['person']['id'], 'person=' . var_export($person, true));
        }
    }

    public function test_the_http_action_answers_200_for_any_month_or_person_the_query_string_carries(): void
    {
        $zed = $this->user('Zed Http', 9.0);
        $aaa = $this->user('Aaa Http', 9.0);
        $this->scan($zed, '2019-03-10 10:00', '2019-03-10 12:00', 9.0);
        $this->scan($aaa, '2019-03-11 10:00', '2019-03-11 12:00', 9.0);
        $this->scan($aaa, '2019-03-12 10:00', null, 9.0);

        $queries = [
            ['month' => '2019-03', 'person' => (string) $zed->getId()],
            ['month' => '2019-03', 'person' => 'abc'],
            ['month' => '2019-03', 'person' => '99999999999'],
            ['month' => '2019-03', 'person' => '2147483648'],
            ['month' => '2019-03', 'person' => '-1'],
            ['month' => '2019-03', 'person' => ['1']],
            ['month' => ['2019-03'], 'person' => (string) $zed->getId()],
            [],
        ];
        foreach ($queries as $query) {
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/timesheets')->withQueryParams($query);
            $response = $this->container->get(ListTimesheet::class)($request, new Response());
            $this->assertSame(200, $response->getStatusCode(), json_encode($query));
            $body = json_decode((string) $response->getBody(), true);
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $body['serverNow']);
            $this->assertSame(['person', 'roster', 'month', 'kpis', 'days', 'issues', 'serverNow'], array_keys($body));
        }

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/timesheets')
            ->withQueryParams(['month' => '2019-03', 'person' => (string) $zed->getId()]);
        $body = json_decode((string) $this->container->get(ListTimesheet::class)($request, new Response())->getBody(), true);
        $this->assertSame($zed->getId(), $body['person']['id']);
        $this->assertSame('2019-03', $body['month']['key']);
        // A past month's open shift is a forgotten one (that month's own days are all "not today").
        $this->assertSame(1, $body['kpis']['daysWorked']);
    }

    // ---------------------------------------------------------------- which day a shift is on

    public function test_a_cross_midnight_shift_belongs_to_its_check_in_day(): void
    {
        $a = $this->user('Alpha Night', 10.0);
        $this->scan($a, '2026-11-07 22:00', '2026-11-08 02:00', 10.0);    // 240 min, ends on the 8th
        $this->scan($a, '2026-10-31 22:00', '2026-11-01 03:00', 10.0);    // belongs to OCTOBER (300 min)

        $november = $this->payload($a);
        $days = $this->days($november);
        $this->assertCount(1, $days['2026-11-07']['shifts']);
        $this->assertSame(240, $days['2026-11-07']['dayMinutes']);
        $this->assertSame(40.0, $days['2026-11-07']['dayPay']);
        $this->assertSame([], $days['2026-11-08']['shifts'], 'the check-out day does not get the shift');
        $this->assertSame(0, $days['2026-11-08']['dayMinutes']);
        $this->assertStringStartsWith('2026-11-08T02:00:00', $days['2026-11-07']['shifts'][0]['out']);
        $this->assertSame([], $days['2026-11-01']['shifts'], 'a check-out on the 1st does not pull October\'s shift into November');
        $this->assertSame(240, $november['kpis']['minutes']);
        $this->assertSame(1, $november['kpis']['daysWorked']);

        $october = $this->payload($a, '2026-10');
        $this->assertCount(1, $this->days($october)['2026-10-31']['shifts']);
        $this->assertSame(300, $october['kpis']['minutes']);
        $this->assertSame(50.0, $october['kpis']['pay']);
    }

    public function test_month_boundaries_are_athens_midnights_and_the_days_describe_the_calendar(): void
    {
        $a = $this->user('Alpha Edge', 10.0);
        // 00:30 Athens on Nov 1 is still Oct 31 in UTC; 23:30 Athens on Oct 31 is Oct 31 in both.
        $this->scan($a, '2026-11-01 00:30', '2026-11-01 04:30', 10.0);
        $this->scan($a, '2026-10-31 23:30', '2026-11-01 00:10', 10.0);

        $november = $this->payload($a);
        $this->assertCount(1, $this->days($november)['2026-11-01']['shifts']);
        $this->assertSame(240, $november['kpis']['minutes']);
        $october = $this->payload($a, '2026-10');
        $this->assertSame(40, $october['kpis']['minutes']);
        $this->assertCount(31, $october['days']);
        $this->assertSame(6, $this->days($october)['2026-10-31']['weekday'], 'Oct 31 2026 is a Saturday (ISO 6)');

        $this->assertCount(15, $november['days']);
        $this->assertSame([7, true], [$november['days'][0]['weekday'], $november['days'][0]['weekend']], 'Nov 1 2026 is a Sunday');
        $this->assertSame([1, false], [$november['days'][1]['weekday'], $november['days'][1]['weekend']]);
        $this->assertSame('2026-11-15', $november['days'][14]['date']);
    }

    public function test_an_entry_dated_after_today_is_not_dropped_from_the_current_month(): void
    {
        $a = $this->user('Alpha Typo', 10.0);
        $this->scan($a, '2026-11-20 09:00', '2026-11-20 10:00', 10.0);    // keyed ahead of time: still visible to fix

        $payload = $this->payload($a);
        $this->assertSame('2026-11-20', $payload['days'][19]['date']);
        $this->assertCount(20, $payload['days']);
        $this->assertSame('wrong', $payload['days'][19]['shifts'][0]['flag']);
        $this->assertSame(0, $payload['kpis']['minutes']);
    }

    public function test_a_persons_role_is_named_without_the_base_employee_role(): void
    {
        $roles = $this->em->getRepository(Role::class);
        $waiter = $roles->findOneBy(['name' => 'waiter']);
        $employee = $roles->findOneBy(['name' => 'employee']);
        $this->assertNotNull($waiter);
        $this->assertNotNull($employee);

        $a = $this->user('Alpha Roles', 10.0, true, [$waiter, $employee]);
        $b = $this->user('Bravo Roles', 10.0, true, [$employee]);
        $c = $this->user('Charlie Roles', 10.0, true, []);

        $payload = $this->payload($a);
        $this->assertSame($waiter->getLabel(), $payload['person']['role']);
        $this->assertSame($waiter->getLabel(), $this->rosterRow($payload, $a)['role']);
        $this->assertSame($employee->getLabel(), $this->rosterRow($payload, $b)['role']);
        $this->assertSame('', $this->rosterRow($payload, $c)['role']);
    }
}
