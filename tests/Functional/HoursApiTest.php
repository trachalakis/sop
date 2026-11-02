<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Actions\UsersApp\Api\ListHours;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Domain\Repositories\UsersRepository;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * `GET /users-app/api/hours` (spec 2026-11-03 §1.2/§1.3, claims 3, 5, 6, 7 and Review Focus 1, 2, 5).
 *
 * Every payload here is built at NOW = 2026-11-15 12:00 Athens, so the trailing-12 window is 2025-12 .. 2026-11 and
 * the day-by-day months are 2026-09, 2026-10 and 2026-11. Fixtures are written so that populations differ: three
 * distinct rates (two snapshots and a current one), a second user whose every figure differs from the first's, and
 * a "future" row whose verdict flips with the clock.
 */
final class HoursApiTest extends DatabaseTestCase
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

    private function user(string $name, ?float $rate = 15.0): User
    {
        $user = new User(true, 'hours-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, $rate ?? 0.0, []);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();
        if ($rate === null) {
            $this->em->getConnection()->executeStatement('UPDATE users SET hourly_rate = NULL WHERE id = ?', [$user->getId()]);
            $this->em->clear();
            $user = $this->em->getRepository(User::class)->find($user->getId());
        }

        return $user;
    }

    private function scan(User $user, string $in, ?string $out, float $rate): Scan
    {
        // payload() clears the unit of work, so a user held across it is detached: re-find it.
        $user = $this->em->getRepository(User::class)->find($user->getId());
        $scan = new Scan($rate, $this->at($in), $out === null ? null : $this->at($out), $user);
        $this->em->persist($scan);
        $this->em->flush();

        return $scan;
    }

    private function payload(User $user, ?string $month = null, string $now = self::NOW): array
    {
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->find($user->getId());

        return $this->container->get(ListHours::class)->payload($user, $month, $this->now($now));
    }

    private function month(array $payload, string $month): ?array
    {
        foreach ($payload['months'] as $m) {
            if ($m['month'] === $month) {
                return $m;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- claim 3: no leak

    public function test_the_payload_never_leaks_another_users_rows(): void
    {
        $a = $this->user('Alpha Own', 15.0);
        $b = $this->user('Bravo Other', 77.0);
        $this->scan($a, '2026-11-10 09:00', '2026-11-10 11:00', 8.0);                     // A: 2 h, 16.00
        // B: a different rate, hours, month (only B has 2026-07), an open shift, and a name no figure of A can spell.
        $this->scan($b, '2026-11-10 09:30', '2026-11-10 17:30', 77.0);                    // 8 h, 616.00
        $this->scan($b, '2026-07-04 08:00', '2026-07-04 20:00', 77.0);
        $this->scan($b, '2026-11-14 18:00', null, 77.0);

        $baseline = $this->payload($a);
        $this->assertNull($baseline['openShift'], "B's open shift is not A's");
        $this->assertNull($this->month($baseline, '2026-07'), "B's month is not listed for A");
        $this->assertSame(120, $this->month($baseline, '2026-11')['minutes']);
        $this->assertSame(16.0, $this->month($baseline, '2026-11')['money']);

        $hostile = [
            null, '2026-11', '2026-07', '2026-11\' OR 1=1 --', "2026-11\0", '../../etc/passwd', '2026-13', '0000-00',
            '2026-11-10', ' 2026-11', '2026-11 ', 'all', '*', (string) $b->getId(), '2026-11%', '2026-1', '99999-11',
        ];
        foreach ($hostile as $month) {
            $payload = $this->payload($a, $month);
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('Bravo', $json, "month=" . var_export($month, true));
            $this->assertStringNotContainsString('616', $json);
            if ($month === '2026-07') {
                // A valid month in the window is honoured -- as A's own, empty July.
                $this->assertSame(['month' => '2026-07', 'minutes' => 0, 'money' => 0.0, 'days' => []], $payload['detail']);
            } else {
                $this->assertStringNotContainsString('2026-07', $json);
            }
            $this->assertStringNotContainsString('T09:30:00', $json);
            $this->assertStringNotContainsString('T18:00:00', $json);
            $this->assertNull($payload['openShift']);
            $this->assertSame('Alpha Own', $payload['me']['name']);
        }
    }

    public function test_the_http_action_takes_the_user_from_the_session_and_ignores_every_user_parameter(): void
    {
        // This test runs on the real clock (the action has none to inject), so its rows sit in LAST month: always
        // past, and never on a month boundary whatever time the suite runs.
        $lastMonth = HoursSupport::now()->modify('first day of last month')->format('Y-m');
        $a = $this->user('Alpha Session', 15.0);
        $b = $this->user('Bravo Param', 77.0);
        $this->scan($a, $lastMonth . '-02 09:00', $lastMonth . '-02 10:00', 8.0);
        $this->scan($b, $lastMonth . '-02 09:00', $lastMonth . '-02 18:00', 77.0);
        $_SESSION['user'] = $a;

        $query = ['user' => (string) $b->getId(), 'userId' => (string) $b->getId(), 'id' => (string) $b->getId(), 'month' => [$lastMonth], 'email' => $b->getEmailAddress()];
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/users-app/api/hours')->withQueryParams($query);
        $response = $this->container->get(ListHours::class)($request, new Response());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('Alpha Session', $body['me']['name']);
        $this->assertSame([['month' => $lastMonth, 'shifts' => 1, 'minutes' => 60, 'money' => 8, 'current' => false]], $body['months']); // JSON has one number type
        $this->assertSame(HoursSupport::now()->format('Y-m'), $body['detail']['month'], 'an array-valued month is not a month');
        $this->assertStringNotContainsString('Bravo', (string) $response->getBody());
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $body['serverNow']);
    }

    public function test_the_route_is_registered_in_the_users_app_group(): void
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        $patterns = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $patterns[] = $method . ' ' . $route->getPattern();
            }
        }
        $this->assertContains('GET /users-app/api/hours', $patterns);
        $this->assertNotContains('GET /admin/api/hours', $patterns);
    }

    public function test_an_employee_reaches_the_route_through_the_real_middleware_and_a_stranger_does_not(): void
    {
        $role = $this->em->getRepository(\Domain\Entities\Role::class)->findOneBy(['name' => 'employee'])
            ?? StaffEntitiesTest::makeRole($this->em, 'employee', 'Employee');
        $user = $this->user('Through Middleware', 15.0);
        $user->setRoles([$role]);
        $this->em->flush();
        $_SESSION['user'] = $user;

        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/users-app/api/hours')->withQueryParams(['month' => 'nonsense']);
        $response = $app->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Through Middleware', json_decode((string) $response->getBody(), true)['me']['name']);

        $_SESSION['user'] = $this->user('No Role', 15.0);
        $denied = $app->handle($request);
        $this->assertSame(403, $denied->getStatusCode(), 'the wildcard row is for the employee role only');
        $this->assertSame('forbidden', json_decode((string) $denied->getBody(), true)['error']['code'], 'JSON, not a redirect: /users-app/api/ is an API path');
    }

    // ---------------------------------------------------------------- claim 5: money

    public function test_months_money_sums_snapshotted_rates(): void
    {
        // Three different numbers: two snapshots (8.00, 12.50) and the CURRENT rate (15.00). Current-rate x hours
        // would say 75.00; the sum of the rows says 53.50.
        $user = $this->user('Raise', 15.0);
        $this->scan($user, '2026-10-05 09:00', '2026-10-05 11:00', 8.0);       // 2 h x 8.00  = 16.00
        $this->scan($user, '2026-10-20 09:00', '2026-10-20 12:00', 12.5);      // 3 h x 12.50 = 37.50
        $this->scan($user, '2026-11-03 10:00', '2026-11-03 10:30', 12.5);      // 0.5 h       =  6.25
        $this->scan($user, '2026-11-14 22:00', null, 12.5);                    // running: in no total

        $payload = $this->payload($user);

        $oct = $this->month($payload, '2026-10');
        $this->assertSame(['month' => '2026-10', 'shifts' => 2, 'minutes' => 300, 'money' => 53.5, 'current' => false], $oct);
        $this->assertNotSame(75.0, $oct['money']);
        $nov = $this->month($payload, '2026-11');
        $this->assertSame(['month' => '2026-11', 'shifts' => 1, 'minutes' => 30, 'money' => 6.25, 'current' => true], $nov, 'the running shift is in no total');
        $this->assertSame(15.0, $payload['me']['rateNow']);

        // The same figure, derived independently from the entities.
        $sum = 0.0;
        foreach ($this->em->getRepository(Scan::class)->findBy(['user' => $user]) as $scan) {
            if ($scan->getCheckOut() !== null && $scan->getCheckIn()->format('Y-m') === '2026-10') {
                $sum += $scan->getSalary($this->now());
            }
        }
        $this->assertEqualsWithDelta($sum, $oct['money'], 0.0001);

        $this->assertSame(['2026-11', '2026-10'], array_column($payload['months'], 'month'), 'newest first, only months with a scan');
        $detail = $this->payload($user, '2026-10')['detail'];
        $spans = array_merge(...array_column($detail['days'], 'spans'));
        usort($spans, fn($x, $y) => strcmp($x['in'], $y['in']));
        $this->assertSame([16.0, 37.5], array_column($spans, 'money'));
        $this->assertSame(53.5, $detail['money']);
        $this->assertSame(300, $detail['minutes']);
    }

    public function test_the_window_is_the_trailing_twelve_months_on_the_check_in_instant(): void
    {
        $user = $this->user('Window', 10.0);
        $this->scan($user, '2025-11-30 23:59:59', '2025-12-01 01:00', 10.0);   // November: out of the window by one second
        $this->scan($user, '2025-12-01 00:00:00', '2025-12-01 01:00', 10.0);   // December: the first instant in
        $this->scan($user, '2021-06-01 09:00', '2021-06-01 10:00', 10.0);      // ancient

        $payload = $this->payload($user);

        $this->assertSame(['2025-12'], array_column($payload['months'], 'month'));
        $this->assertSame(1, $payload['months'][0]['shifts']);
        $this->assertSame(60, $payload['months'][0]['minutes']);
    }

    public function test_the_month_boundary_is_athens_midnight_not_utc(): void
    {
        $user = $this->user('Zone', 10.0);
        // 00:30 on 1 Nov in Athens is 22:30 on 31 Oct in UTC.
        $this->scan($user, '2026-11-01 00:30', '2026-11-01 01:30', 10.0);

        $payload = $this->payload($user, '2026-11');

        $this->assertSame(['2026-11'], array_column($payload['months'], 'month'));
        $this->assertSame('2026-11-01', $payload['detail']['days'][0]['date']);
    }

    // ---------------------------------------------------------------- claim 6: the three-month display rule

    public function test_day_detail_stops_at_three_months_totals_stay(): void
    {
        $user = $this->user('Retention', 10.0);
        $this->scan($user, '2026-08-31 09:00', '2026-08-31 11:00', 10.0);   // 4th month back: totals only
        $this->scan($user, '2026-09-01 09:00', '2026-09-01 12:00', 10.0);   // 3rd month back (current, -1, -2): days
        $this->scan($user, '2026-11-02 09:00', '2026-11-02 10:00', 10.0);

        $aug = $this->payload($user, '2026-08')['detail'];
        $this->assertSame([], $aug['days']);
        $this->assertSame(120, $aug['minutes']);
        $this->assertSame(20.0, $aug['money']);
        $this->assertSame('2026-08', $aug['month']);

        $sep = $this->payload($user, '2026-09')['detail'];
        $this->assertCount(1, $sep['days']);
        $this->assertSame('2026-09-01', $sep['days'][0]['date']);
        $this->assertSame(180, $sep['days'][0]['spans'][0]['minutes']);
        $this->assertSame(30.0, $sep['money']);

        $nov = $this->payload($user, '2026-11')['detail'];
        $this->assertCount(1, $nov['days']);

        // The months list is unaffected by the display rule.
        $months = $this->payload($user)['months'];
        $this->assertSame(['2026-11', '2026-09', '2026-08'], array_column($months, 'month'));
        $this->assertSame(120, $this->month($this->payload($user), '2026-08')['minutes']);
    }

    public function test_an_unknown_or_out_of_window_month_opens_the_current_month(): void
    {
        $user = $this->user('Fallback', 10.0);
        $this->scan($user, '2026-11-02 09:00', '2026-11-02 10:00', 10.0);
        $this->scan($user, '2025-11-05 09:00', '2025-11-05 10:00', 10.0);

        foreach (['garbage', '2026-13', '2027-01', '2025-11', '2020-01', '', '2026-1'] as $month) {
            $this->assertSame('2026-11', $this->payload($user, $month)['detail']['month'], var_export($month, true));
        }
        $this->assertSame('2025-12', $this->payload($user, '2025-12')['detail']['month'], 'the oldest listed month is valid');
    }

    // ---------------------------------------------------------------- claim 7

    public function test_a_midnight_spanning_scan_lists_under_its_check_in_day(): void
    {
        $user = $this->user('Night', 10.0);
        $this->scan($user, '2026-10-31 22:00', '2026-11-01 01:30', 10.0);

        $oct = $this->payload($user, '2026-10');
        $nov = $this->payload($user, '2026-11');

        $this->assertSame('2026-10-31', $oct['detail']['days'][0]['date']);
        $span = $oct['detail']['days'][0]['spans'][0];
        $this->assertSame('2026-10-31T22:00:00+02:00', $span['in']);
        $this->assertSame('2026-11-01T01:30:00+02:00', $span['out']);
        $this->assertSame(210, $span['minutes']);
        $this->assertSame(35.0, $span['money']);
        $this->assertFalse($span['open']);
        $this->assertArrayNotHasKey('reason', $span);
        $this->assertSame(210, $oct['detail']['minutes']);
        $this->assertSame([], $nov['detail']['days'], 'the next day does not list it');
        $this->assertNull($this->month($nov, '2026-11'));
    }

    // ---------------------------------------------------------------- the card

    public function test_a_stale_open_shift_hides_the_money(): void
    {
        $user = $this->user('Forgetful', 12.0);
        $now = $this->now();

        // Both sides of the line, in seconds: exactly 86 400 s is still live; one more is stale.
        $this->scan($user, $now->modify('-86400 seconds')->format('Y-m-d H:i:s'), null, 12.0);
        $live = $this->payload($user)['openShift'];
        $this->assertFalse($live['stale']);
        $this->assertSame(1440, $live['elapsedMinutes']);
        $this->assertSame(288.0, $live['earnedSoFar']);

        $this->em->getConnection()->executeStatement('DELETE FROM scans WHERE user_id = ?', [$user->getId()]);
        $this->scan($user, $now->modify('-86401 seconds')->format('Y-m-d H:i:s'), null, 12.0);
        $stale = $this->payload($user)['openShift'];
        $this->assertTrue($stale['stale']);
        $this->assertArrayNotHasKey('earnedSoFar', $stale, 'absent, not zero');
        $this->assertSame(1440, $stale['elapsedMinutes']);
        $this->assertSame('2026-11-14T11:59:59+02:00', $stale['checkInAt']);
        $this->assertSame(['checkInAt', 'elapsedMinutes', 'stale', 'rate'], array_keys($stale));
        $this->assertSame(12.0, $stale['rate']);
    }

    public function test_the_stale_rule_has_one_owner(): void
    {
        $this->assertSame(86400, HoursSupport::STALE_AFTER_SECONDS);
        $user = $this->user('Owner', 12.0);
        $scan = $this->scan($user, '2026-11-14 12:00', null, 12.0);
        $this->assertFalse(HoursSupport::isStale($scan, $this->now()));
        $this->assertTrue(HoursSupport::isStale($scan, $this->now('2026-11-15 12:00:01')));
    }

    public function test_nothing_else_restates_the_stale_line(): void
    {
        // Behaviour cannot tell an inline 86400 from the constant, so pin the structure: the payload's `stale` and
        // (Task 3) the toggle's refusal both go through HoursSupport::isStale(), and no other file spells the line.
        $root = __DIR__ . '/../../src/Application';
        foreach (['Actions/UsersApp/Api/ListHours.php', 'Serializers/HoursSerializer.php'] as $file) {
            $source = (string) file_get_contents("$root/$file");
            if (str_ends_with($file, 'HoursSerializer.php')) {
                $this->assertStringContainsString('HoursSupport::isStale(', $source, $file);
            }
            $this->assertDoesNotMatchRegularExpression('/86400|\b24\s*\*\s*3600|STALE_AFTER_SECONDS|\b1440\s*\*\s*60/', $source, $file);
        }
    }

    public function test_a_running_shift_earns_by_the_minute_at_its_own_snapshot(): void
    {
        $user = $this->user('Running', 30.0);                                   // current rate 30; the shift snapshotted 12
        $this->scan($user, '2026-11-15 09:30:45', null, 12.0);

        $open = $this->payload($user)['openShift'];

        $this->assertSame(149, $open['elapsedMinutes'], 'whole minutes, seconds dropped');
        $this->assertSame(29.8, $open['earnedSoFar']);                          // 149/60 h x 12
        $this->assertSame(12.0, $open['rate'], "the scan's own snapshot, not the user's 30: the card ticks on it");
        $this->assertSame('2026-11-15T09:30:45+02:00', $open['checkInAt']);
        $this->assertSame('2026-11-15T12:00:00+02:00', $this->payload($user)['serverNow']);
    }

    public function test_the_open_span_shows_in_the_detail_but_not_in_the_totals(): void
    {
        $user = $this->user('Open Day', 10.0);
        $this->scan($user, '2026-11-15 09:00', null, 10.0);

        $payload = $this->payload($user);

        $day = $payload['detail']['days'][0];
        $this->assertSame(['in' => '2026-11-15T09:00:00+02:00', 'out' => null, 'minutes' => null, 'money' => null, 'open' => true], $day['spans'][0]);
        $this->assertTrue($day['flagged']);
        $this->assertSame(0, $payload['detail']['minutes']);
        $this->assertSame(0.0, $payload['detail']['money']);
        $this->assertSame(['2026-11'], array_column($payload['months'], 'month'), 'the month exists, listed with no shifts');
        $this->assertSame(0, $payload['months'][0]['shifts']);
    }

    // ---------------------------------------------------------------- Review Focus 1, 2

    public function test_a_new_hire_and_a_zero_length_row_render_quietly(): void
    {
        $newHire = $this->user('New Hire', 9.0);
        $payload = $this->payload($newHire);
        $this->assertSame([], $payload['months']);
        $this->assertNull($payload['openShift']);
        $this->assertSame(['month' => '2026-11', 'minutes' => 0, 'money' => 0.0, 'days' => []], $payload['detail']);
        $this->assertSame(['name' => 'New Hire', 'rateNow' => 9.0, 'hasRate' => true], $payload['me']);

        $legacy = $this->user('Legacy', 9.0);
        $this->scan($legacy, '2026-11-03 10:00', '2026-11-03 10:00', 9.0);
        $payload = $this->payload($legacy);
        $span = $payload['detail']['days'][0]['spans'][0];
        $this->assertSame(0, $span['minutes']);
        $this->assertSame(0.0, $span['money']);
        $this->assertArrayNotHasKey('reason', $span);
        $this->assertFalse($payload['detail']['days'][0]['flagged']);
        $this->assertSame(['month' => '2026-11', 'shifts' => 1, 'minutes' => 0, 'money' => 0.0, 'current' => true], $payload['months'][0]);
    }

    // ---------------------------------------------------------------- Review Focus 5

    public function test_zero_rate_history_flags_rows_and_keeps_totals_numeric(): void
    {
        $user = $this->user('No Rate', null);                                  // users.hourly_rate IS NULL
        $this->scan($user, '2026-10-02 09:00', '2026-10-02 11:00', 0.0);       // recorded at rate 0
        $this->scan($user, '2026-10-03 09:00', '2026-10-03 10:00', 0.0);
        $nullRate = $this->scan($user, '2026-10-04 09:00', '2026-10-04 10:30', 5.0);
        $this->em->getConnection()->executeStatement('UPDATE scans SET hourly_rate = NULL WHERE id = ?', [$nullRate->getId()]);
        $this->scan($user, '2026-10-05 09:00', '2026-10-05 10:00', 20.0);      // a priced row among them

        $payload = $this->payload($user, '2026-10');

        $this->assertSame(['name' => 'No Rate', 'rateNow' => null, 'hasRate' => false], $payload['me']);
        $reasons = [];
        foreach ($payload['detail']['days'] as $day) {
            $reasons[$day['date']] = ['reason' => $day['spans'][0]['reason'] ?? null, 'money' => $day['spans'][0]['money'], 'flagged' => $day['flagged'], 'minutes' => $day['spans'][0]['minutes']];
        }
        $this->assertSame(['reason' => null, 'money' => 20.0, 'flagged' => false, 'minutes' => 60], $reasons['2026-10-05']);
        foreach (['2026-10-02' => 120, '2026-10-03' => 60, '2026-10-04' => 90] as $date => $minutes) {
            $this->assertSame(['reason' => 'no_rate', 'money' => 0.0, 'flagged' => true, 'minutes' => $minutes], $reasons[$date], $date);
        }
        $this->assertSame(330, $payload['detail']['minutes'], 'hours still count');
        $this->assertSame(20.0, $payload['detail']['money'], 'money is numeric and counts only the priced row');
        $this->assertIsFloat($payload['detail']['money']);
        $this->assertSame(['month' => '2026-10', 'shifts' => 4, 'minutes' => 330, 'money' => 20.0, 'current' => false], $this->month($payload, '2026-10'));
    }

    public function test_a_running_shift_of_a_user_with_no_rate_earns_zero_not_an_error(): void
    {
        $user = $this->user('No Rate Running', null);
        $open = $this->scan($user, '2026-11-15 10:00', null, 0.0);
        $this->em->getConnection()->executeStatement('UPDATE scans SET hourly_rate = NULL WHERE id = ?', [$open->getId()]);

        $card = $this->payload($user)['openShift'];

        $this->assertSame(120, $card['elapsedMinutes']);
        $this->assertSame(0.0, $card['earnedSoFar']);
        $this->assertSame(0.0, $card['rate'], 'a NULL snapshot publishes as 0, never as an error');
    }

    // ---------------------------------------------------------------- Task 1's flags, told apart

    public function test_unaccountable_rows_say_which_kind_and_follow_the_one_clock(): void
    {
        $user = $this->user('Typos', 10.0);
        $this->scan($user, '2026-11-02 12:00', '2026-11-02 10:00', 10.0);   // inverted
        $this->scan($user, '2026-11-15 10:00', '2026-11-16 10:00', 10.0);   // ends after NOW: future
        $this->scan($user, '2026-11-04 09:00', '2026-11-04 11:00', 10.0);   // honest 2 h

        $payload = $this->payload($user);

        $days = array_column($payload['detail']['days'], null, 'date');
        $this->assertSame('inverted', $days['2026-11-02']['spans'][0]['reason']);
        $this->assertSame('future', $days['2026-11-15']['spans'][0]['reason']);
        foreach (['2026-11-02', '2026-11-15'] as $date) {
            $this->assertSame(0, $days[$date]['spans'][0]['minutes']);
            $this->assertSame(0.0, $days[$date]['spans'][0]['money']);
            $this->assertTrue($days[$date]['flagged']);
        }
        $this->assertArrayNotHasKey('reason', $days['2026-11-04']['spans'][0]);
        $this->assertFalse($days['2026-11-04']['flagged']);
        $this->assertSame(['month' => '2026-11', 'shifts' => 3, 'minutes' => 120, 'money' => 20.0, 'current' => true], $payload['months'][0]);

        // Two days later the same row is believable: the verdict comes from the request's $now, not a wall clock.
        $later = $this->payload($user, null, '2026-11-17 12:00:00');
        $row = array_column($later['detail']['days'], null, 'date')['2026-11-15']['spans'][0];
        $this->assertArrayNotHasKey('reason', $row);
        $this->assertSame(1440, $row['minutes']);
        $this->assertSame(240.0, $row['money']);
    }
}
