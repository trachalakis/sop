<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\UsersApp\Api\HomeData;
use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Actions\UsersApp\Api\ListHours;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\Role;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * `GET /users-app/api/home` (spec 2026-11-05 employee home, Builder-check resolutions 1-4, 8).
 *
 * Every payload is built at NOW = 2026-11-15 12:00 Athens unless a test says otherwise.
 *
 * The `user_permissions` table is REPLACED inside each test's transaction by the rows below, so the launcher tests
 * do not depend on what the owner has granted on the Staff page today. The rows mirror this install's (orders and
 * reservations for employee+terminal, the users-app wildcard for employee, shopping for its manager) plus two
 * deliberate decoys so that "shown because a row grants my role" and "hidden because there is no row / the row
 * names another role" are different populations:
 *   - `/take-out/*` EXISTS but names `terminal` only: an employee is hidden by the WRONG-ROLE row, a terminal user
 *     is shown by the RIGHT-ROLE row;
 *   - `/admin/` has NO row at all: hidden from every non-webmaster by the no-row default.
 */
final class EmployeeHomeApiTest extends DatabaseTestCase
{
    private const NOW = '2026-11-15 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->em->getConnection()->executeStatement('DELETE FROM user_permissions');
        foreach ([
            ['/orders-app/*', ['employee', 'terminal']],
            ['/reservations-app/*', ['employee', 'terminal']],
            ['/users-app/*', ['employee']],
            ['shopping-lists-app', ['shopping_lists_manager']],
            ['/take-out/*', ['terminal']],
            ['/admin/printers', []],
        ] as [$path, $roles]) {
            $row = new UserPermission();
            $row->setPath($path);
            $row->setAllowedRoles($roles);
            $this->em->persist($row);
        }
        $this->em->flush();
    }

    private function at(string $when): DateTime
    {
        return new DateTime($when, HoursSupport::zone());
    }

    private function now(string $when = self::NOW): DateTimeImmutable
    {
        return new DateTimeImmutable($when, HoursSupport::zone());
    }

    /** @param list<string> $roleNames */
    private function user(string $name, array $roleNames = ['employee']): User
    {
        $roles = array_map(
            fn(string $n) => $this->em->getRepository(Role::class)->findOneBy(['name' => $n]) ?? $this->fail("role $n is not seeded"),
            $roleNames
        );
        $user = new User(true, 'home-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, 10.0, $roles);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function scan(User $user, string $in, ?string $out, float $rate = 10.0): Scan
    {
        // home() clears the unit of work, so a user held across it is detached: re-find it.
        $user = $this->em->getRepository(User::class)->find($user->getId());
        $scan = new Scan($rate, $this->at($in), $out === null ? null : $this->at($out), $user);
        $this->em->persist($scan);
        $this->em->flush();

        return $scan;
    }

    private function home(User $user, string $now = self::NOW): array
    {
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->find($user->getId());

        return $this->container->get(HomeData::class)->payload($user, $this->now($now));
    }

    /** What the Hours page itself says about the user's day: closed spans of that Athens date + the running shift. */
    private function hoursPageMinutes(User $user, string $date, string $now = self::NOW): int
    {
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->find($user->getId());
        $payload = $this->container->get(ListHours::class)->payload($user, substr($date, 0, 7), $this->now($now));

        $minutes = 0;
        foreach ($payload['detail']['days'] as $day) {
            if ($day['date'] === $date) {
                foreach ($day['spans'] as $span) {
                    $minutes += $span['minutes'] ?? 0;
                }
            }
        }
        if ($payload['openShift'] !== null && !$payload['openShift']['stale']) {
            $minutes += $payload['openShift']['elapsedMinutes'];
        }

        return $minutes;
    }

    /** @return list<string> */
    private function keys(array $payload): array
    {
        return array_column($payload['apps'], 'key');
    }

    // ---- minutesToday ----------------------------------------------------------------------------------------

    public function test_a_closed_two_hour_shift_and_a_thirty_minute_running_one_make_150(): void
    {
        $user = $this->user('Eleni');
        $this->scan($user, '2026-11-15 08:00:00', '2026-11-15 10:00:00');
        $this->scan($user, '2026-11-15 11:30:00', null);

        $home = $this->home($user);

        $this->assertSame(150, $home['minutesToday']);
        $this->assertSame(30, $home['shift']['elapsedMinutes']);
        $this->assertSame(150, $this->hoursPageMinutes($user, '2026-11-15'), 'the Hours page says the same');
    }

    public function test_minutes_follow_the_hours_pages_athens_check_in_day(): void
    {
        $user = $this->user('Nikos');
        // Today (Athens): 04:00-06:00 crosses 05:00 and still belongs to its check-in day (120);
        // 01:00-02:00 is 23:00-00:00 UTC the DAY BEFORE, yet an Athens-today row (60); 09:00-10:30 (90).
        $this->scan($user, '2026-11-15 04:00:00', '2026-11-15 06:00:00');
        $this->scan($user, '2026-11-15 01:00:00', '2026-11-15 02:00:00');
        $this->scan($user, '2026-11-15 09:00:00', '2026-11-15 10:30:00');
        // Yesterday: 23:30 -> 02:00 today is yesterday's shift (150), not today's; 22:00-23:00 too.
        $this->scan($user, '2026-11-14 23:30:00', '2026-11-15 02:00:00');
        $this->scan($user, '2026-11-14 22:00:00', '2026-11-14 23:00:00');
        // Tomorrow's row is not today's either.
        $this->scan($user, '2026-11-16 00:00:00', '2026-11-16 01:00:00');

        $home = $this->home($user);

        $this->assertNull($home['shift']);
        $this->assertSame(120 + 60 + 90, $home['minutesToday']);
        $this->assertSame($home['minutesToday'], $this->hoursPageMinutes($user, '2026-11-15'));
        $this->assertSame(150 + 60, $this->hoursPageMinutes($user, '2026-11-14'), 'yesterday keeps the crossing shift');
    }

    public function test_the_day_edges_are_athens_midnights(): void
    {
        $user = $this->user('Edge');
        $this->scan($user, '2026-11-15 00:00:00', '2026-11-15 00:10:00');
        $this->scan($user, '2026-11-14 23:59:59', '2026-11-15 00:09:59');

        $this->assertSame(10, $this->home($user)['minutesToday'], 'the first second of the day is in, the last second before it is out');
        $this->assertSame(10, $this->hoursPageMinutes($user, '2026-11-15'));
    }

    public function test_an_unaccountable_row_counts_zero_exactly_as_the_hours_page_counts_it(): void
    {
        $user = $this->user('Typo');
        $this->scan($user, '2026-11-15 09:00:00', '2026-11-15 10:00:00');
        $this->scan($user, '2026-11-15 09:30:00', '2026-11-15 09:00:00', 10.0);   // inverted
        $this->scan($user, '2026-11-15 11:00:00', '2026-11-15 13:00:00', 10.0);   // ends after NOW: future

        $this->assertSame(60, $this->home($user)['minutesToday']);
        $this->assertSame(60, $this->hoursPageMinutes($user, '2026-11-15'));
    }

    public function test_only_the_session_users_scans_count(): void
    {
        $user = $this->user('Mine');
        $other = $this->user('Theirs');
        $this->scan($user, '2026-11-15 09:00:00', '2026-11-15 09:20:00');
        $this->scan($other, '2026-11-15 09:00:00', '2026-11-15 12:00:00');
        $this->scan($other, '2026-11-15 11:00:00', null);

        $home = $this->home($user);
        $this->assertSame(20, $home['minutesToday']);
        $this->assertNull($home['shift']);
    }

    public function test_a_shift_running_over_midnight_counts_in_full_and_a_forgotten_one_not_at_all(): void
    {
        $night = $this->user('Night');
        $this->scan($night, '2026-11-14 18:00:00', null);
        // 00:30 on the 15th: the shift that began at 18:00 is the one being worked, and the card must not say zero.
        $this->assertSame(390, $this->home($night, '2026-11-15 00:30:00')['minutesToday']);

        $forgot = $this->user('Forgot');
        $this->scan($forgot, '2026-11-13 12:00:00', null);
        $home = $this->home($forgot);
        $this->assertTrue($home['shift']['stale']);
        $this->assertSame(0, $home['minutesToday'], 'a stale shift is not today\'s work');
    }

    // ---- shift, name, clock ----------------------------------------------------------------------------------

    public function test_shift_is_the_open_shift_serialisation_when_on_shift_and_null_when_off(): void
    {
        $user = $this->user('Shifty');
        $this->assertNull($this->home($user)['shift']);

        $open = $this->scan($user, '2026-11-15 11:15:00', null, 12.0);
        $home = $this->home($user);
        $this->em->clear();
        $expected = \Application\Serializers\HoursSerializer::openShift(
            $this->em->getRepository(Scan::class)->find($open->getId()),
            $this->now()
        );

        $this->assertSame($expected, $home['shift']);
        $this->assertSame(45, $home['shift']['elapsedMinutes']);
        $this->assertSame('2026-11-15T11:15:00+02:00', $home['shift']['checkInAt']);
        $this->assertFalse($home['shift']['stale']);
    }

    public function test_the_payload_carries_the_users_name_and_an_iso_server_now_with_offset(): void
    {
        $user = $this->user('Μαρία Παπά');
        $home = $this->home($user);

        $this->assertSame(['serverNow', 'user', 'shift', 'minutesToday', 'apps'], array_keys($home));
        $this->assertSame(['name' => 'Μαρία Παπά'], $home['user']);
        $this->assertSame('2026-11-15T12:00:00+02:00', $home['serverNow']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $home['serverNow']);
    }

    public function test_the_clock_is_athens_whatever_zone_the_caller_hands_in(): void
    {
        $user = $this->user('Zone');
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->find($user->getId());
        $utc = new DateTimeImmutable('2026-11-15 10:00:00', new \DateTimeZone('UTC'));

        $this->assertSame('2026-11-15T12:00:00+02:00', $this->container->get(HomeData::class)->payload($user, $utc)['serverNow']);
    }

    // ---- apps -------------------------------------------------------------------------------------------------

    public function test_an_employee_sees_orders_reservations_my_hours_and_my_orders_only(): void
    {
        $home = $this->home($this->user('Emp'));

        $this->assertSame(['orders', 'reservations', 'hours', 'staff'], $this->keys($home));
        $this->assertSame([
            ['key' => 'orders', 'label' => 'Παραγγελίες', 'href' => '/orders-app/'],
            ['key' => 'reservations', 'label' => 'Κρατήσεις', 'href' => '/reservations-app/'],
            ['key' => 'hours', 'label' => 'Οι ώρες μου', 'href' => '/users-app/hours'],
            ['key' => 'staff', 'label' => 'Οι παραγγελίες μου', 'href' => '/users-app/orders'],
        ], $home['apps']);
    }

    public function test_a_webmaster_gets_all_seven_with_no_row_needed(): void
    {
        $home = $this->home($this->user('Boss', ['webmaster']));

        $this->assertSame(['orders', 'takeaway', 'reservations', 'hours', 'staff', 'shopping', 'office'], $this->keys($home));
        $this->assertSame('/admin/', $home['apps'][6]['href']);
        $this->assertSame('Διαχείριση', $home['apps'][6]['label']);
    }

    public function test_a_shopping_lists_manager_who_is_an_employee_also_gets_shopping(): void
    {
        $home = $this->home($this->user('Buyer', ['employee', 'shopping_lists_manager']));

        $this->assertSame(['orders', 'reservations', 'hours', 'staff', 'shopping'], $this->keys($home));
        $this->assertSame('/shopping-lists-app', $home['apps'][4]['href']);
        $this->assertSame('Λίστες αγορών', $home['apps'][4]['label']);
    }

    public function test_the_shopping_tile_comes_from_the_row_and_nothing_else(): void
    {
        // The shopping manager alone has no /users-app/* row: they get exactly the shopping tile.
        $this->assertSame(['shopping'], $this->keys($this->home($this->user('Only Shop', ['shopping_lists_manager']))));
    }

    public function test_a_row_naming_another_role_hides_a_tile_and_the_right_role_shows_it(): void
    {
        // /take-out/* EXISTS and names terminal only.
        $this->assertNotContains('takeaway', $this->keys($this->home($this->user('Emp2'))), 'wrong-role row hides it');
        $this->assertSame(['orders', 'takeaway', 'reservations'], $this->keys($this->home($this->user('Term', ['terminal']))));
    }

    public function test_a_path_with_no_row_is_hidden_from_everyone_but_a_webmaster(): void
    {
        foreach ([['employee'], ['terminal'], ['employee', 'terminal', 'shopping_lists_manager']] as $roles) {
            $this->assertNotContains('office', $this->keys($this->home($this->user('NoRow ' . implode('+', $roles), $roles))), implode('+', $roles));
        }
        $this->assertContains('office', $this->keys($this->home($this->user('Webm', ['webmaster']))));
    }

    public function test_a_user_with_no_roles_sees_no_tiles(): void
    {
        $this->assertSame([], $this->home($this->user('Nobody', []))['apps']);
    }

    public function test_granting_a_role_on_the_staff_page_is_what_adds_the_tile(): void
    {
        $user = $this->user('Grown');
        $this->assertNotContains('takeaway', $this->keys($this->home($user)));

        $row = $this->em->getRepository(UserPermission::class)->findOneBy(['path' => '/take-out/*']);
        $row->setAllowedRoles(['terminal', 'employee']);
        $this->em->flush();

        $this->assertContains('takeaway', $this->keys($this->home($user)));
    }

    // ---- the action and the route ---------------------------------------------------------------------------

    public function test_the_action_answers_the_session_users_payload_as_json(): void
    {
        $user = $this->user('Session Sam');
        $this->scan($user, '2026-11-15 11:00:00', null);
        $_SESSION['user'] = $user;

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/users-app/api/home')
            ->withQueryParams(['user' => '999999', 'userId' => '999999']);
        $response = $this->container->get(HomeData::class)($request, new Response());

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame(['name' => 'Session Sam'], $body['user']);
        $this->assertNotNull($body['shift'], 'a user parameter reaches nothing');
    }

    public function test_the_route_is_a_read_only_get_in_the_users_app_group(): void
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

        $this->assertContains('GET /users-app/api/home', $routes);
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            $this->assertNotContains($verb . ' /users-app/api/home', $routes);
        }
    }
}
