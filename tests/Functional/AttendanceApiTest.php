<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Attendance\ListAttendance;
use Application\Actions\Admin\Api\Timesheets\ListTimesheet;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Role;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * `GET /admin/api/attendance` (spec 2026-11-03-whos-working-attendance, data rules and Builder-check resolutions).
 * Every payload is built at NOW = 2019-03-14 12:00:41 Athens (a Thursday, before that year's clock change), and every
 * seeded shift sits in March 2019: the suite runs against the install's own database (rolled back per test), whose
 * real staff's scans start in 2021, so a 2019 day is empty until a test fills it and exact-set assertions are safe.
 *
 * Populations are kept apart on purpose: the "running" shift (open, today) and the "finished" one (closed, today)
 * differ in check-in AND rate; the "forgotten" shift is open on a past day and is NOT stale by the Hours app's 24 h
 * rule (so "past day" and "stale" cannot be mistaken for each other); NOW carries 41 seconds so a floor and a round
 * give different minutes; each person's rate snapshot differs from their current rate.
 */
final class AttendanceApiTest extends DatabaseTestCase
{
    private const NOW = '2019-03-14 12:00:41';
    private const TODAY = '2019-03-14';
    private const YESTERDAY = '2019-03-13';

    private function at(string $when): DateTime
    {
        return new DateTime($when, HoursSupport::zone());
    }

    private function now(string $when = self::NOW): DateTimeImmutable
    {
        return new DateTimeImmutable($when, HoursSupport::zone());
    }

    private function user(string $name, float $rate = 15.0, array $roles = []): User
    {
        $user = new User(true, 'at-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, $rate, $roles);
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

    /** The earliest scan on record, so the day range is [2019-03-10, today] whatever else the install holds. */
    private function anchor(): void
    {
        $this->scan($this->user('Anchor Zero'), '2019-03-10 09:00', '2019-03-10 10:00', 1.0);
    }

    private function payload(?string $day, string $now = self::NOW): array
    {
        $this->em->clear();

        return $this->container->get(ListAttendance::class)->payload($day, $this->now($now));
    }

    /** @return array<int, array> the rows keyed by scan id */
    private function rowsById(array $payload): array
    {
        $out = [];
        foreach ($payload['rows'] as $row) {
            $out[$row['scanId']] = $row;
        }

        return $out;
    }

    // ---------------------------------------------------------------- finished: the snapshot, not the current rate

    public function test_a_finished_shift_is_priced_at_its_snapshotted_rate_like_timesheets(): void
    {
        $this->anchor();
        $a = $this->user('Alpha Finished', 20.0);   // earns 20 now, but the row was snapshotted at 7.5
        $scan = $this->scan($a, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 14:30', 7.5);   // 270 min -> 33.75

        $payload = $this->payload(self::YESTERDAY);
        $row = $this->rowsById($payload)[$scan->getId()];

        $this->assertSame('finished', $row['status']);
        $this->assertSame(270, $row['minutes']);
        $this->assertSame(33.75, $row['pay'], 'snapshot 7.5 x 4.5 h; the current rate would make it 90');
        $this->assertSame(7.5, $row['rate']);
        $this->assertSame('10:00', $row['inAt']);
        $this->assertSame('14:30', $row['outAt']);
        $this->assertFalse($row['pastMidnight']);
        $this->assertSame(1, $row['shiftIndex']);
        $this->assertSame(1, $row['shiftsForPerson']);
        $this->assertNull($row['dayPay'], 'only a split shift carries a day total');
        $this->assertSame('Alpha Finished', $row['name']);
        $this->assertSame('AF', $row['initials']);

        $this->assertSame(['people' => 1, 'shifts' => 1, 'minutes' => 270, 'pay' => 33.75, 'openCount' => 0, 'missingCount' => 0], $payload['totals']);
        $this->assertNull($payload['banner']);
        $this->assertSame([], $payload['onShiftNow']);

        // The same shift on the Timesheets page says the same money: the two screens price a shift identically.
        $timesheet = $this->container->get(ListTimesheet::class)->payload($a->getId(), '2019-03', $this->now());
        $shifts = [];
        foreach ($timesheet['days'] as $day) {
            foreach ($day['shifts'] as $shift) {
                $shifts[$shift['id']] = $shift;
            }
        }
        $this->assertSame($shifts[$scan->getId()]['pay'], $row['pay']);
        $this->assertSame($shifts[$scan->getId()]['minutes'], $row['minutes']);
    }

    // ---------------------------------------------------------------- running: today's open shift

    public function test_an_open_shift_today_runs_to_server_now_and_counts_in_every_total(): void
    {
        $this->anchor();
        $runner = $this->user('Rita Running', 30.0);                  // current rate 30; the shift's snapshot is 12
        $running = $this->scan($runner, self::TODAY . ' 10:07:00', null, 12.0);
        $finisher = $this->user('Fotis Finished', 9.0);
        $finished = $this->scan($finisher, self::TODAY . ' 08:00', self::TODAY . ' 10:00', 9.0);   // 120 min -> 18.00

        $payload = $this->payload(self::TODAY);
        $rows = $this->rowsById($payload);

        // 10:07:00 -> 12:00:41 is 1 h 53 m 41 s: the floor is 113 (a round would say 114).
        $this->assertSame(113, intdiv($this->now()->getTimestamp() - $this->at(self::TODAY . ' 10:07:00')->getTimestamp(), 60));
        $this->assertSame('on_shift', $rows[$running->getId()]['status']);
        $this->assertSame(113, $rows[$running->getId()]['minutes']);
        $this->assertSame(22.6, $rows[$running->getId()]['pay'], '113/60 x the SNAPSHOTTED 12 (current 30 would be 56.5)');
        $this->assertNull($rows[$running->getId()]['outAt']);
        $this->assertFalse($rows[$running->getId()]['pastMidnight']);
        $this->assertSame('finished', $rows[$finished->getId()]['status'], 'closed today is finished, not running');
        $this->assertSame([120, 18.0], [$rows[$finished->getId()]['minutes'], $rows[$finished->getId()]['pay']]);

        // Running first although it checked in AFTER the finished one.
        $this->assertSame([$running->getId(), $finished->getId()], array_column($payload['rows'], 'scanId'));
        $this->assertSame(
            [['scanId' => $running->getId(), 'name' => 'Rita Running', 'initials' => 'RR', 'role' => '', 'inAt' => '10:07', 'minutes' => 113]],
            $payload['onShiftNow']
        );
        $this->assertSame(['people' => 2, 'shifts' => 2, 'minutes' => 233, 'pay' => 40.6, 'openCount' => 1, 'missingCount' => 0], $payload['totals']);
        $this->assertSame(['people' => 2, 'shifts' => 2, 'minutes' => 233, 'pay' => 40.6], $payload['summary']);
        $this->assertNull($payload['banner'], 'a running shift is not a forgotten one');
        $this->assertTrue($payload['day']['today']);
    }

    public function test_the_running_minutes_follow_the_injected_clock_not_the_wall_clock(): void
    {
        $this->anchor();
        $u = $this->user('Clock Person');
        $scan = $this->scan($u, self::TODAY . ' 10:00:30', null, 10.0);

        $a = $this->payload(self::TODAY, self::TODAY . ' 10:30:29');
        $b = $this->payload(self::TODAY, self::TODAY . ' 10:30:30');
        $c = $this->payload(self::TODAY, self::TODAY . ' 13:00:30');

        $this->assertSame(29, $a['rows'][0]['minutes'], '29 m 59 s floors to 29');
        $this->assertSame(30, $b['rows'][0]['minutes']);
        $this->assertSame(5.0, $b['rows'][0]['pay']);
        $this->assertSame(180, $c['rows'][0]['minutes']);
        $this->assertSame(30.0, $c['rows'][0]['pay']);
        $this->assertSame($scan->getId(), $c['onShiftNow'][0]['scanId']);
    }

    public function test_a_running_shift_with_no_rate_shows_its_hours_and_zero_euro(): void
    {
        $this->anchor();
        $u = $this->user('Nora Norate', 11.0);
        $zero = $this->scan($u, self::TODAY . ' 11:00', null, 0.0);
        $v = $this->user('Nikos Nullrate', 11.0);
        $null = $this->scan($v, self::TODAY . ' 10:00', null, 5.0);
        $this->em->getConnection()->executeStatement('UPDATE scans SET hourly_rate = NULL WHERE id = ?', [$null->getId()]);

        $rows = $this->rowsById($this->payload(self::TODAY));

        $this->assertSame([60, 0.0, 0.0, 'on_shift'], [$rows[$zero->getId()]['minutes'], $rows[$zero->getId()]['pay'], $rows[$zero->getId()]['rate'], $rows[$zero->getId()]['status']]);
        $this->assertSame([120, 0.0, 0.0, 'on_shift'], [$rows[$null->getId()]['minutes'], $rows[$null->getId()]['pay'], $rows[$null->getId()]['rate'], $rows[$null->getId()]['status']]);
    }

    // ---------------------------------------------------------------- forgotten: open on a past day

    public function test_an_open_shift_on_a_past_day_is_a_missing_checkout_worth_nothing_in_the_totals(): void
    {
        $this->anchor();
        $c = $this->user('Chara Forgot', 10.0);
        $forgot = $this->scan($c, self::YESTERDAY . ' 17:30', null, 10.0);   // 18.5 h before NOW: not stale by the Hours rule
        $d = $this->user('Dimos Done', 10.0);
        $done = $this->scan($d, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 12:00', 10.0);   // 120 min -> 20.00

        $payload = $this->payload(self::YESTERDAY);
        $rows = $this->rowsById($payload);

        $this->assertSame('no_checkout', $rows[$forgot->getId()]['status']);
        $this->assertNull($rows[$forgot->getId()]['minutes']);
        $this->assertNull($rows[$forgot->getId()]['pay']);
        $this->assertNull($rows[$forgot->getId()]['outAt']);
        $this->assertSame('finished', $rows[$done->getId()]['status']);

        // Missing sorts first although it checked in later.
        $this->assertSame([$forgot->getId(), $done->getId()], array_column($payload['rows'], 'scanId'));
        $this->assertSame(['people' => 2, 'shifts' => 2, 'minutes' => 120, 'pay' => 20.0, 'openCount' => 0, 'missingCount' => 1], $payload['totals']);
        $this->assertSame(['people' => 2, 'shifts' => 2, 'minutes' => 120, 'pay' => 20.0], $payload['summary']);
        $this->assertSame([['scanId' => $forgot->getId(), 'name' => 'Chara Forgot', 'inAt' => '17:30']], $payload['banner']['missing']);
        $this->assertSame([], $payload['onShiftNow'], 'on a past day nobody is on shift now');
        $this->assertFalse($payload['day']['today']);
    }

    public function test_yesterdays_forgotten_shift_is_not_on_shift_now_today(): void
    {
        $this->anchor();
        $c = $this->user('Chara Forgot', 10.0);
        $this->scan($c, self::YESTERDAY . ' 17:30', null, 10.0);
        $r = $this->user('Rita Running', 10.0);
        $running = $this->scan($r, self::TODAY . ' 10:00', null, 10.0);

        $payload = $this->payload(self::TODAY);

        $this->assertSame([$running->getId()], array_column($payload['onShiftNow'], 'scanId'));
        $this->assertSame([$running->getId()], array_column($payload['rows'], 'scanId'), 'the forgotten shift sits on its own day');
        $this->assertNull($payload['banner'], 'today shows no banner for a past day\'s shift');
        $this->assertSame(1, $payload['totals']['openCount']);
    }

    // ---------------------------------------------------------------- the check-in day

    public function test_a_shift_ending_after_midnight_stays_on_its_check_in_day(): void
    {
        $this->anchor();
        $e = $this->user('Eleni Late', 12.0);
        $late = $this->scan($e, '2019-03-12 23:30', '2019-03-13 00:35', 10.0);   // 65 min -> 10.83
        $f = $this->user('Fanis Fixed', 12.0);
        $this->scan($f, '2019-03-13 09:00', '2019-03-13 10:00', 10.0);

        $inDay = $this->payload('2019-03-12');
        $row = $this->rowsById($inDay)[$late->getId()];
        $this->assertTrue($row['pastMidnight']);
        $this->assertSame('00:35', $row['outAt']);
        $this->assertSame('23:30', $row['inAt']);
        $this->assertSame([65, 10.83], [$row['minutes'], $row['pay']]);
        $this->assertSame(65, $inDay['totals']['minutes']);

        $next = $this->payload('2019-03-13');
        $this->assertArrayNotHasKey($late->getId(), $this->rowsById($next), 'the check-out day does not claim it');
        $this->assertSame(1, $next['totals']['shifts']);
        $this->assertSame(60, $next['totals']['minutes']);
    }

    public function test_the_day_edges_are_athens_midnights(): void
    {
        $this->anchor();
        $u = $this->user('Edge Person', 10.0);
        $lastOfDay = $this->scan($u, '2019-03-12 23:59:59', '2019-03-13 02:00', 10.0);
        $firstOfDay = $this->scan($u, '2019-03-13 00:00:00', '2019-03-13 01:00', 10.0);

        $this->assertSame([$lastOfDay->getId()], array_column($this->payload('2019-03-12')['rows'], 'scanId'));
        $this->assertSame([$firstOfDay->getId()], array_column($this->payload('2019-03-13')['rows'], 'scanId'));
    }

    // ---------------------------------------------------------------- split shifts and people

    public function test_two_shifts_for_one_person_are_two_rows_with_their_day_total(): void
    {
        $this->anchor();
        $roles = $this->em->getRepository(Role::class);
        $waiter = $roles->findOneBy(['name' => 'waiter']);
        $this->assertNotNull($waiter);
        $m = $this->user('Maria Split', 14.0, [$waiter]);
        $second = $this->scan($m, self::YESTERDAY . ' 18:00', self::YESTERDAY . ' 22:30', 8.5);   // 270 -> 38.25
        $first = $this->scan($m, self::YESTERDAY . ' 11:00', self::YESTERDAY . ' 15:00', 8.0);    // 240 -> 32.00
        $s = $this->user('Solo Person', 14.0);
        $solo = $this->scan($s, self::YESTERDAY . ' 12:00', self::YESTERDAY . ' 13:00', 6.0);

        $payload = $this->payload(self::YESTERDAY);
        $rows = $this->rowsById($payload);

        $this->assertSame([$first->getId(), $solo->getId(), $second->getId()], array_column($payload['rows'], 'scanId'));
        $this->assertSame([1, 2, 2, 70.25], [$rows[$first->getId()]['shiftIndex'], $rows[$second->getId()]['shiftIndex'], $rows[$second->getId()]['shiftsForPerson'], $rows[$second->getId()]['dayPay']]);
        $this->assertSame(2, $rows[$first->getId()]['shiftsForPerson']);
        $this->assertSame(70.25, $rows[$first->getId()]['dayPay']);
        $this->assertSame($waiter->getLabel() . ' · πρώτη βάρδια', $rows[$first->getId()]['sub']);
        $this->assertSame($waiter->getLabel() . ' · δεύτερη βάρδια', $rows[$second->getId()]['sub']);
        $this->assertSame([1, 1, null, ''], [$rows[$solo->getId()]['shiftIndex'], $rows[$solo->getId()]['shiftsForPerson'], $rows[$solo->getId()]['dayPay'], $rows[$solo->getId()]['sub']]);

        // Derived by hand: 240 + 270 + 60 = 570 minutes; 32.00 + 38.25 + 6.00 = 76.25.
        $this->assertSame(['people' => 2, 'shifts' => 3, 'minutes' => 570, 'pay' => 76.25], $payload['summary']);
        $this->assertSame(2, $payload['totals']['people'], 'distinct persons, not rows');
        $this->assertSame(3, $payload['totals']['shifts']);
    }

    public function test_a_split_day_total_includes_a_running_shift_and_not_a_forgotten_one(): void
    {
        $this->anchor();
        $m = $this->user('Maria Split');
        $this->scan($m, self::TODAY . ' 08:00', self::TODAY . ' 10:00', 10.0);                  // 120 -> 20.00
        $this->scan($m, self::TODAY . ' 11:00:00', null, 12.0);                                  // 60 min (12:00:41) -> 12.00

        $rows = $this->payload(self::TODAY)['rows'];

        $this->assertSame([32.0, 32.0], [$rows[0]['dayPay'], $rows[1]['dayPay']]);
        $this->assertSame(['on_shift', 'finished'], array_column($rows, 'status'));
        $this->assertSame([2, 1], array_column($rows, 'shiftIndex'), 'the index follows check-in order, not the display order');
    }

    // ---------------------------------------------------------------- doubtful and zero-rate closed rows

    public function test_a_zero_rate_closed_row_is_finished_with_zero_pay_and_not_hidden(): void
    {
        $this->anchor();
        $u = $this->user('Zero Rate', 11.0);
        $zero = $this->scan($u, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 12:00', 0.0);
        $v = $this->user('Null Rate', 11.0);
        $null = $this->scan($v, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 11:00', 5.0);
        $this->em->getConnection()->executeStatement('UPDATE scans SET hourly_rate = NULL WHERE id = ?', [$null->getId()]);

        $payload = $this->payload(self::YESTERDAY);
        $rows = $this->rowsById($payload);

        $this->assertSame(['finished', 120, 0.0, 0.0], [$rows[$zero->getId()]['status'], $rows[$zero->getId()]['minutes'], $rows[$zero->getId()]['pay'], $rows[$zero->getId()]['rate']]);
        $this->assertSame(['finished', 60, 0.0, 0.0], [$rows[$null->getId()]['status'], $rows[$null->getId()]['minutes'], $rows[$null->getId()]['pay'], $rows[$null->getId()]['rate']]);
        $this->assertSame(180, $payload['totals']['minutes'], 'the hours are real');
        $this->assertSame(0.0, $payload['totals']['pay']);
    }

    public function test_inverted_and_future_ending_rows_are_finished_and_worth_zero_like_timesheets(): void
    {
        $this->anchor();
        $u = $this->user('Typo Person', 10.0);
        $inverted = $this->scan($u, self::TODAY . ' 09:00', self::TODAY . ' 08:00', 10.0);
        $future = $this->scan($u, self::TODAY . ' 11:00', self::TODAY . ' 13:00', 10.0);   // ends after NOW (12:00:41)

        $payload = $this->payload(self::TODAY);
        $rows = $this->rowsById($payload);

        foreach ([$inverted, $future] as $scan) {
            $this->assertSame(['finished', 0, 0.0], [$rows[$scan->getId()]['status'], $rows[$scan->getId()]['minutes'], $rows[$scan->getId()]['pay']]);
        }
        $this->assertSame(['minutes' => 0, 'pay' => 0.0], ['minutes' => $payload['totals']['minutes'], 'pay' => $payload['totals']['pay']]);
        $this->assertSame(2, $payload['totals']['shifts']);
    }

    // ---------------------------------------------------------------- unusual-shift flags (spec 2026-12-06)

    public function test_a_shift_over_twelve_hours_is_flagged_over12(): void
    {
        $this->anchor();
        $u = $this->user('Long Day', 10.0);
        $scan = $this->scan($u, self::YESTERDAY . ' 08:00', self::YESTERDAY . ' 21:00', 10.0);   // 780 min > 720

        $row = $this->rowsById($this->payload(self::YESTERDAY))[$scan->getId()];
        $this->assertSame(['over12'], $row['flags']);
    }

    public function test_a_shift_under_one_hour_is_flagged_under1(): void
    {
        $this->anchor();
        $u = $this->user('Quick One', 10.0);
        $scan = $this->scan($u, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 10:30', 10.0);   // 30 min < 60

        $row = $this->rowsById($this->payload(self::YESTERDAY))[$scan->getId()];
        $this->assertSame(['under1'], $row['flags']);
    }

    public function test_an_inverted_or_future_ending_shift_is_flagged_wrong(): void
    {
        $this->anchor();
        $a = $this->user('Inverted Person', 10.0);
        $inverted = $this->scan($a, self::TODAY . ' 09:00', self::TODAY . ' 08:00', 10.0);       // ends before it starts
        $b = $this->user('Future Person', 10.0);
        $future = $this->scan($b, self::TODAY . ' 11:00', self::TODAY . ' 13:00', 10.0);          // ends after NOW

        $rows = $this->rowsById($this->payload(self::TODAY));
        $this->assertSame(['wrong'], $rows[$inverted->getId()]['flags']);
        $this->assertSame(['wrong'], $rows[$future->getId()]['flags']);
    }

    public function test_a_real_span_with_zero_or_null_rate_is_flagged_no_rate(): void
    {
        $this->anchor();
        $u = $this->user('Zero Rate', 11.0);
        $zero = $this->scan($u, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 12:00', 0.0);
        $v = $this->user('Null Rate', 11.0);
        $null = $this->scan($v, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 11:00', 5.0);
        $this->em->getConnection()->executeStatement('UPDATE scans SET hourly_rate = NULL WHERE id = ?', [$null->getId()]);

        $rows = $this->rowsById($this->payload(self::YESTERDAY));
        $this->assertSame(['no_rate'], $rows[$zero->getId()]['flags']);
        $this->assertSame(['no_rate'], $rows[$null->getId()]['flags']);
    }

    public function test_an_on_shift_now_row_carries_no_flag(): void
    {
        $this->anchor();
        $u = $this->user('Runner', 10.0);
        $scan = $this->scan($u, self::TODAY . ' 10:00', null, 10.0);

        $row = $this->rowsById($this->payload(self::TODAY))[$scan->getId()];
        $this->assertSame('on_shift', $row['status']);
        $this->assertSame([], $row['flags'], 'a shift on now is never flagged');
    }

    public function test_an_open_past_day_row_is_a_no_checkout_status_with_no_row_flag(): void
    {
        $this->anchor();
        $u = $this->user('Forgot', 10.0);
        $scan = $this->scan($u, self::YESTERDAY . ' 17:30', null, 10.0);

        $row = $this->rowsById($this->payload(self::YESTERDAY))[$scan->getId()];
        $this->assertSame('no_checkout', $row['status']);
        $this->assertSame([], $row['flags'], 'no_checkout is the status and the banner, not a row chip');
    }

    public function test_every_row_of_a_person_with_two_shifts_carries_multiple_and_stacks_with_a_shift_flag(): void
    {
        $this->anchor();
        $m = $this->user('Maria Split', 10.0);
        $long = $this->scan($m, self::YESTERDAY . ' 06:00', self::YESTERDAY . ' 19:00', 10.0);    // 780 min -> over12
        $normal = $this->scan($m, self::YESTERDAY . ' 20:00', self::YESTERDAY . ' 22:00', 10.0);  // 120 min, clean

        $rows = $this->rowsById($this->payload(self::YESTERDAY));
        $this->assertSame(['over12', 'multiple'], $rows[$long->getId()]['flags'], 'the shift flag first, then multiple');
        $this->assertSame(['multiple'], $rows[$normal->getId()]['flags']);
    }

    public function test_the_flagged_count_is_the_number_of_rows_with_a_non_empty_flags_list(): void
    {
        $this->anchor();
        $m = $this->user('Maria Split', 10.0);
        $this->scan($m, self::YESTERDAY . ' 06:00', self::YESTERDAY . ' 19:00', 10.0);            // over12 + multiple
        $this->scan($m, self::YESTERDAY . ' 20:00', self::YESTERDAY . ' 22:00', 10.0);            // multiple
        $clean = $this->user('Clean Solo', 10.0);
        $this->scan($clean, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 14:00', 10.0);        // clean
        $quick = $this->user('Quick Solo', 10.0);
        $this->scan($quick, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 10:20', 10.0);        // under1

        $payload = $this->payload(self::YESTERDAY);
        $flagged = count(array_filter($payload['rows'], static fn(array $r): bool => $r['flags'] !== []));
        $this->assertSame(3, $flagged, 'two split rows plus the under-an-hour one; the clean solo is not flagged');
        $this->assertSame($flagged, $payload['flaggedCount']);
    }

    // ---------------------------------------------------------------- people, roles

    public function test_the_role_is_the_persons_current_one_and_none_means_no_sub_role(): void
    {
        $this->anchor();
        $roles = $this->em->getRepository(Role::class);
        $waiter = $roles->findOneBy(['name' => 'waiter']);
        $this->assertNotNull($waiter);
        $a = $this->user('Ann Waiter', 10.0, [$waiter]);
        $b = $this->user('Bob Roleless', 10.0);
        $sa = $this->scan($a, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 11:00', 10.0);
        $sa->setRoles(['a_snapshot_that_is_not_current']);
        $sb = $this->scan($b, self::YESTERDAY . ' 12:00', self::YESTERDAY . ' 13:00', 10.0);
        $this->em->flush();

        $rows = $this->rowsById($this->payload(self::YESTERDAY));

        $this->assertSame([$waiter->getLabel(), $waiter->getLabel()], [$rows[$sa->getId()]['role'], $rows[$sa->getId()]['sub']]);
        $this->assertSame(['', ''], [$rows[$sb->getId()]['role'], $rows[$sb->getId()]['sub']]);
    }

    public function test_initials_use_the_first_two_words(): void
    {
        $this->anchor();
        foreach (['kostas antoniou' => 'KA', 'Σοφία' => 'Σ', '  Ann   Marie  Lee ' => 'AM'] as $name => $expected) {
            $u = $this->user($name);
            $scan = $this->scan($u, self::YESTERDAY . ' 10:00', self::YESTERDAY . ' 11:00', 10.0);
            $row = $this->rowsById($this->payload(self::YESTERDAY))[$scan->getId()];
            $this->assertSame($expected, $row['initials'], $name);
        }
    }

    // ---------------------------------------------------------------- the day range

    public function test_a_missing_garbled_future_or_prehistoric_day_opens_today(): void
    {
        $this->anchor();
        foreach ([null, '', 'nonsense', '2019-02-30', '2019-3-13', '2019-03-13 ', '20190313', '2019-13-01', '2019-03-15', '2099-01-01', '2019-03-09', '1999-01-01'] as $bad) {
            $day = $this->payload($bad)['day'];
            $this->assertSame(self::TODAY, $day['key'], var_export($bad, true));
            $this->assertTrue($day['today']);
        }
        $this->assertSame(self::YESTERDAY, $this->payload(self::YESTERDAY)['day']['key']);
    }

    public function test_an_impossible_calendar_date_inside_the_range_opens_today(): void
    {
        // A wider range than anchor(), so these dates sort inside [earliest, today] and only the calendar check
        // can refuse them (PHP would otherwise roll 2019-02-30 over to 2019-03-02).
        $this->scan($this->user('Early Anchor'), '2019-01-05 09:00', '2019-01-05 10:00', 1.0);

        foreach (['2019-02-30', '2019-02-29', '2019-04-31', '2019-02-00'] as $bad) {
            $this->assertSame(self::TODAY, $this->payload($bad)['day']['key'], $bad);
        }
        $this->assertSame('2019-02-28', $this->payload('2019-02-28')['day']['key']);
        $this->assertSame('2019-01-05', $this->payload('2019-01-05')['day']['min']);
    }

    public function test_the_day_range_runs_from_the_earliest_scan_day_to_today(): void
    {
        $this->anchor();   // earliest check-in 2019-03-10

        $first = $this->payload('2019-03-10')['day'];
        $this->assertSame(['2019-03-10', false, true, '2019-03-10', self::TODAY], [$first['key'], $first['hasPrev'], $first['hasNext'], $first['min'], $first['max']]);

        $middle = $this->payload('2019-03-11')['day'];
        $this->assertSame([true, true, false], [$middle['hasPrev'], $middle['hasNext'], $middle['today']], 'an empty day in between is reachable');

        $today = $this->payload(self::TODAY)['day'];
        $this->assertSame([true, false, true, '2019-03-10', self::TODAY], [$today['hasPrev'], $today['hasNext'], $today['today'], $today['min'], $today['max']]);
        $this->assertSame('Πέμπτη 14 Μαρτίου 2019', $today['label']);
        $this->assertSame('Κυριακή 10 Μαρτίου 2019', $first['label']);
    }

    public function test_an_empty_day_is_a_valid_empty_payload(): void
    {
        $this->anchor();

        $payload = $this->payload('2019-03-11');

        $this->assertSame([], $payload['rows']);
        $this->assertSame([], $payload['onShiftNow']);
        $this->assertNull($payload['banner']);
        $this->assertSame(['people' => 0, 'shifts' => 0, 'minutes' => 0, 'pay' => 0.0, 'openCount' => 0, 'missingCount' => 0], $payload['totals']);
        $this->assertSame(['people' => 0, 'shifts' => 0, 'minutes' => 0, 'pay' => 0.0], $payload['summary']);
    }

    // ---------------------------------------------------------------- the clock

    public function test_server_now_is_iso_with_the_athens_offset_and_the_zone_the_clock_is_given_in_does_not_matter(): void
    {
        $this->anchor();
        $u = $this->user('Zone Person');
        $this->scan($u, self::TODAY . ' 10:07:00', null, 12.0);

        $athens = $this->payload(self::TODAY);
        $this->em->clear();
        $utc = $this->container->get(ListAttendance::class)->payload(self::TODAY, new DateTimeImmutable('2019-03-14 10:00:41', new DateTimeZone('UTC')));

        $this->assertSame('2019-03-14T12:00:41+02:00', $athens['serverNow']);
        $this->assertSame($athens, $utc);
        $this->assertSame(['day', 'serverNow', 'summary', 'onShiftNow', 'rows', 'totals', 'flaggedCount', 'banner'], array_keys($athens));
    }

    public function test_the_action_answers_json_and_a_bad_day_is_not_a_422(): void
    {
        $this->anchor();
        foreach ([['day' => 'garbage'], [], ['day' => ['a']], ['day' => '2019-03-12']] as $query) {
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/attendance')->withQueryParams($query);
            $response = $this->container->get(ListAttendance::class)($request, new Response());
            $this->assertSame(200, $response->getStatusCode(), json_encode($query));
            $body = json_decode((string) $response->getBody(), true);
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $body['serverNow']);
            $this->assertSame(['day', 'serverNow', 'summary', 'onShiftNow', 'rows', 'totals', 'flaggedCount', 'banner'], array_keys($body));
        }
    }

    public function test_the_route_is_a_read_only_get_in_the_admin_group(): void
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $this->container);
        $routes = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $routes[] = $method . ' ' . $route->getPattern();
            }
        }

        $this->assertContains('GET /admin/api/attendance', $routes);
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            $this->assertNotContains($verb . ' /admin/api/attendance', $routes, 'this screen never writes scans');
        }
    }
}
