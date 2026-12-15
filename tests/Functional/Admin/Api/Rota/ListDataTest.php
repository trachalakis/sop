<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Rota;

use Application\Actions\Admin\Api\Rota\ListData;
use Application\Actions\Admin\Rota;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTimeImmutable;
use Domain\Entities\Role;
use Domain\Entities\RotaShift;
use Domain\Entities\User;
use Domain\Repositories\RolesRepository;
use Domain\Repositories\RotaShiftsRepository;
use Domain\Repositories\UsersRepository;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Routing\RoutingResults;
use Tests\Support\DatabaseTestCase;

/**
 * `GET /admin/api/rota` (spec 2026-11-09-rota-design): the read builder, against the install's own database (rolled
 * back per test). Every payload is built at NOW = 2026-11-09 12:00 Athens; seeded shifts sit on dates in 2031, far
 * from any real rota row, so exact-set assertions on `shifts` and `totals` are safe. `people` also holds every real
 * active user, so those assertions look people up by id.
 */
final class ListDataTest extends DatabaseTestCase
{
    private const NOW = '2026-11-09 12:00:00';
    private const TODAY = '2026-11-09';
    private const DAY = '2031-05-06';

    private function athens(string $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local, HoursSupport::zone());
    }

    private function payload(?string $date): array
    {
        $this->em->clear();

        return $this->container->get(ListData::class)->payload($date, $this->athens(self::NOW));
    }

    private function role(string $name): Role
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => $name]);
        $this->assertNotNull($role, "the install has no $name role");

        return $role;
    }

    private function user(string $name, ?float $rate, bool $active = true): User
    {
        $user = new User($active, 'rota-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, $rate ?? 0.0, []);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();
        if ($rate === null) {
            // The entity setter takes a float, but the column is nullable and a legacy row can hold NULL.
            $this->em->getConnection()->executeStatement('UPDATE users SET hourly_rate = NULL WHERE id = ?', [$user->getId()]);
        }

        return $user;
    }

    private function shift(?User $user, string $start, string $end, string $day = self::DAY): RotaShift
    {
        $user = $user === null ? null : $this->em->getRepository(User::class)->find($user->getId());
        $shift = new RotaShift($this->athens($day), $user, $this->role('waiter'), $this->athens($start), $this->athens($end));
        $this->container->get(RotaShiftsRepository::class)->persist($shift);

        return $shift;
    }

    /** @return array<string, mixed> the person's entry in `people`, by id */
    private function person(array $payload, User $user): array
    {
        foreach ($payload['people'] as $person) {
            if ($person['id'] === $user->getId()) {
                return $person;
            }
        }
        $this->fail('person ' . $user->getId() . ' is not in the payload');
    }

    public function test_roles_exclude_the_four_auth_names_and_are_ordered_by_id(): void
    {
        $roles = $this->payload(self::DAY)['roles'];
        $ids = array_column($roles, 'id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);

        $names = array_map(fn(array $r) => $this->em->find(Role::class, $r['id'])->getName(), $roles);
        foreach (['owner', 'manager', 'employee', 'terminal', 'shopping_lists_manager'] as $auth) {
            $this->assertNotContains($auth, $names);
        }
        $this->assertContains('waiter', $names);
        $this->assertSame(['id', 'label'], array_keys($roles[0]));
    }

    public function test_repository_helpers(): void
    {
        $schedulable = $this->container->get(RolesRepository::class)->schedulable();
        $this->assertNotEmpty($schedulable);
        $this->assertNotContains('owner', array_map(fn(Role $r) => $r->getName(), $schedulable));

        $inactive = $this->user('Rota Inactive Helper', 9.0, false);
        $active = $this->user('Rota Active Helper', 9.0, true);
        $ids = array_map(fn(User $u) => $u->getId(), $this->container->get(UsersRepository::class)->activeWithRoles());
        $this->assertContains($active->getId(), $ids);
        $this->assertNotContains($inactive->getId(), $ids);
    }

    public function test_a_bad_date_opens_today_and_a_future_date_is_honoured(): void
    {
        foreach (['not-a-date', '0000-00-00', "2026-11-09\0x", '2026-02-30', '', '2026-1-9'] as $bad) {
            $this->assertSame(self::TODAY, $this->payload($bad)['date']['key'], var_export($bad, true));
        }
        $this->assertSame(self::TODAY, $this->payload(null)['date']['key']);
        $this->assertTrue($this->payload(null)['date']['today']);

        $future = $this->payload('2099-01-02');
        $this->assertSame('2099-01-02', $future['date']['key']);
        $this->assertFalse($future['date']['today']);
        $this->assertSame('2000-01-01', $this->payload('2000-01-01')['date']['key']);
    }

    public function test_navigation_is_unbounded_both_ways(): void
    {
        foreach ([null, self::TODAY, '2099-01-02', '2000-01-01'] as $day) {
            $date = $this->payload($day)['date'];
            $this->assertTrue($date['hasPrev']);
            $this->assertTrue($date['hasNext']);
        }
        $date = $this->payload(self::DAY)['date'];
        $this->assertSame('Τρίτη 6 Μαΐου 2031', $date['label']);
        $this->assertArrayHasKey('min', $date);
        $this->assertArrayHasKey('max', $date);
    }

    public function test_server_now_is_iso_with_offset(): void
    {
        $this->assertSame('2026-11-09T12:00:00+02:00', $this->payload(self::DAY)['serverNow']);
    }

    public function test_an_inactive_assigned_user_appears_with_their_rate_and_the_shift_keeps_the_user(): void
    {
        $gone = $this->user('Γιώργος Παπάς', 11.5, false);
        $this->shift($gone, self::DAY . ' 18:00', self::DAY . ' 22:00');

        $payload = $this->payload(self::DAY);
        $person = $this->person($payload, $gone);
        $this->assertFalse($person['isActive']);
        $this->assertSame(11.5, $person['rate']);
        $this->assertSame('ΓΠ', $person['initials']);
        $this->assertSame('Γιώργος Παπάς', $person['name']);
        $this->assertSame([], $person['roleIds']);

        $this->assertCount(1, $payload['shifts']);
        $row = $payload['shifts'][0];
        $this->assertSame($gone->getId(), $row['userId']);
        $this->assertSame($this->role('waiter')->getId(), $row['roleId']);
        $this->assertSame('2031-05-06T18:00:00+03:00', $row['startAt']);
        $this->assertSame('2031-05-06T22:00:00+03:00', $row['endAt']);

        // The same person is listed once, even though they are also referenced by a shift.
        $this->assertCount(1, array_filter($payload['people'], fn(array $p) => $p['id'] === $gone->getId()));
        // A day without that shift does not list the inactive user.
        $this->assertSame([], array_filter($this->payload('2031-05-07')['people'], fn(array $p) => $p['id'] === $gone->getId()));
    }

    public function test_active_people_carry_their_role_ids_and_initials(): void
    {
        $waiter = $this->role('waiter');
        $user = $this->user('anna', 10.0);
        $user->setRoles([$waiter]);
        $this->em->flush();

        $person = $this->person($this->payload(self::DAY), $user);
        $this->assertTrue($person['isActive']);
        $this->assertSame([$waiter->getId()], $person['roleIds']);
        $this->assertSame('A', $person['initials']);
    }

    public function test_a_null_rate_contributes_zero_wage_and_does_not_error(): void
    {
        $unpaid = $this->user('No Rate', null);
        $paid = $this->user('Has Rate', 10.0);
        $this->shift($unpaid, self::DAY . ' 12:00', self::DAY . ' 14:00');
        $this->shift($paid, self::DAY . ' 12:00', self::DAY . ' 14:00');

        $payload = $this->payload(self::DAY);
        $this->assertNull($this->person($payload, $unpaid)['rate']);
        $this->assertSame(240, $payload['totals']['scheduledMinutes']);
        $this->assertSame(20.0, $payload['totals']['wage']);
    }

    public function test_a_double_booked_person_is_paid_once_for_the_overlap(): void
    {
        $user = $this->user('Double Booked', 12.0);
        $this->shift($user, self::DAY . ' 12:00', self::DAY . ' 14:00');
        $this->shift($user, self::DAY . ' 13:00', self::DAY . ' 15:00');
        $this->shift(null, self::DAY . ' 16:00', self::DAY . ' 18:00');

        $totals = $this->payload(self::DAY)['totals'];
        $this->assertSame(360, $totals['scheduledMinutes']);   // 120 + 120 + the open 120
        $this->assertSame(36.0, $totals['wage']);              // 180 min x 12 / 60
        $this->assertSame(60, $totals['doubledMinutes']);
        $this->assertSame(1, $totals['openCount']);
    }

    public function test_touching_shifts_are_not_double_booked(): void
    {
        $user = $this->user('Back To Back', 10.0);
        $this->shift($user, self::DAY . ' 12:00', self::DAY . ' 14:00');
        $this->shift($user, self::DAY . ' 14:00', self::DAY . ' 16:00');

        $totals = $this->payload(self::DAY)['totals'];
        $this->assertSame(0, $totals['doubledMinutes']);
        $this->assertSame(40.0, $totals['wage']);
    }

    public function test_an_empty_day_has_zero_totals_and_the_default_window(): void
    {
        $payload = $this->payload('2031-06-01');
        $this->assertSame([], $payload['shifts']);
        $this->assertSame(['scheduledMinutes' => 0, 'wage' => 0.0, 'openCount' => 0, 'doubledMinutes' => 0], $payload['totals']);
        $this->assertSame(['startMinute' => 720, 'endMinute' => 1500], $payload['window']);
    }

    public function test_the_window_widens_to_the_earliest_start_and_the_latest_end(): void
    {
        $this->shift(null, self::DAY . ' 11:00', self::DAY . ' 15:00');
        $this->assertSame(['startMinute' => 660, 'endMinute' => 1500], $this->payload(self::DAY)['window']);

        // 18:00 -> 02:30 next day ends at minute 1590, past the 01:00 default.
        $this->shift(null, self::DAY . ' 18:00', '2031-05-07 02:30');
        $this->assertSame(['startMinute' => 660, 'endMinute' => 1590], $this->payload(self::DAY)['window']);
    }

    public function test_a_shift_after_noon_leaves_the_window_start_at_noon(): void
    {
        $this->shift(null, self::DAY . ' 13:00', self::DAY . ' 17:00');
        $this->assertSame(720, $this->payload(self::DAY)['window']['startMinute']);
    }

    public function test_the_invokable_answers_json_and_ignores_a_non_string_date(): void
    {
        $action = $this->container->get(ListData::class);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/api/rota');

        $ok = $action($request->withQueryParams(['date' => '2031-05-06']), new Response());
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('2031-05-06', json_decode((string) $ok->getBody(), true)['date']['key']);

        $weird = $action($request->withQueryParams(['date' => ['2031-05-06']]), new Response());
        $this->assertSame(HoursSupport::now()->format('Y-m-d'), json_decode((string) $weird->getBody(), true)['date']['key']);
    }

    public function test_the_page_and_api_routes_resolve(): void
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../../../../app/routes.php')($app, $this->container);
        $resolver = $app->getRouteResolver();

        foreach (['/admin/rota' => Rota::class, '/admin/api/rota' => ListData::class] as $path => $class) {
            $found = $resolver->computeRoutingResults($path, 'GET');
            $this->assertSame(RoutingResults::FOUND, $found->getRouteStatus(), $path);
            $this->assertSame($class, $resolver->resolveRoute($found->getRouteIdentifier())->getCallable(), $path);
        }
    }
}
