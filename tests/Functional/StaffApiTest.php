<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Staff\ListStaff;
use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\DailyRoleSlot;
use Domain\Entities\Order;
use Domain\Entities\Role;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Domain\Entities\WorkShift;
use Tests\Support\ApiTestCase;
use Tests\Support\QueryLog;

final class StaffApiTest extends ApiTestCase
{
    private function email(): string
    {
        return 'staff-' . bin2hex(random_bytes(4)) . '@example.test';
    }

    private function listPayload(): array
    {
        $response = $this->call(ListStaff::class, 'GET', '/admin/api/staff');
        $this->assertSame(200, $response->getStatusCode());
        return $this->json($response);
    }

    /** @param array<int, array> $rows @return array|null the row with this id */
    private function byId(array $rows, int $id): ?array
    {
        foreach ($rows as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    private function support(?int $sessionUserId = null): StaffApiSupport
    {
        return new StaffApiSupport(
            $this->container->get(\Domain\Repositories\UsersRepository::class),
            $this->container->get(\Domain\Repositories\RolesRepository::class),
            $this->container->get(\Domain\Repositories\UserPermissionsRepository::class),
            $this->container->get(\Domain\Repositories\ScansRepository::class),
            $this->em,
            fn() => $sessionUserId
        );
    }

    private function makeOrder(?User $waiter, ?User $employee): Order
    {
        $order = new Order();
        $order->setUuid(bin2hex(random_bytes(16)));
        $order->setTable(null);
        $order->setAdults(0);
        $order->setMinors(0);
        $order->setNotes('');
        $order->setCreatedAt(new DateTimeImmutable());
        $order->setWaiter($waiter);
        $order->setEmployee($employee);
        $order->setReservation(null);
        $order->setStatus('CLOSED');
        $this->em->persist($order);
        $this->em->flush();
        return $order;
    }

    public function test_list_returns_people_roles_permissions_and_summary(): void
    {
        $cook = StaffEntitiesTest::makeRole($this->em, $this->unique('cook'), 'Zeta cook', 20.0);
        $host = StaffEntitiesTest::makeRole($this->em, $this->unique('host'), 'Alpha host');
        $roleless = StaffEntitiesTest::makeUser($this->em, 'Zz Roleless', $this->email());
        $inactive = StaffEntitiesTest::makeUser($this->em, 'Aa Inactive', $this->email(), [$cook], false);
        $onShift = StaffEntitiesTest::makeUser($this->em, 'Mm OnShift', $this->email(), [$cook, $host]);
        $scan = StaffEntitiesTest::makeScan($this->em, $onShift, '2030-01-01 09:00:00', null);
        $inactive->setPhone('6940000002');
        $inactive->setNotes('left in May');
        $this->em->flush();

        $before = $this->support()->users()->count([]);
        $payload = $this->listPayload();

        $this->assertSame(['people', 'roles', 'permissions', 'summary'], array_keys($payload));
        $this->assertCount($before, $payload['people']);

        $person = $this->byId($payload['people'], $onShift->getId());
        $this->assertSame(
            ['id', 'name', 'email', 'phone', 'hourlyRate', 'notes', 'isActive', 'roleIds', 'lastActive', 'blockers'],
            array_keys($person)
        );
        $this->assertSame('Mm OnShift', $person['name']);
        $this->assertEqualsCanonicalizing([$cook->getId(), $host->getId()], $person['roleIds']);
        $this->assertSame(['at', 'onShift'], array_keys($person['lastActive']));
        $this->assertTrue($person['lastActive']['onShift']);
        $this->assertSame(
            (new DateTimeImmutable('2030-01-01 09:00:00'))->format(DATE_ATOM),
            (new DateTimeImmutable($person['lastActive']['at']))->format(DATE_ATOM)
        );
        $this->assertSame(['scans' => 1, 'shifts' => 0, 'orders' => 0, 'tokens' => 0], $person['blockers']);

        $gone = $this->byId($payload['people'], $inactive->getId());
        $this->assertFalse($gone['isActive']);
        $this->assertSame([$cook->getId()], $gone['roleIds']);
        $this->assertSame('6940000002', $gone['phone']);
        $this->assertSame('left in May', $gone['notes']);
        $this->assertSame(['at' => null, 'onShift' => false], $gone['lastActive']);
        $this->assertSame(['scans' => 0, 'shifts' => 0, 'orders' => 0, 'tokens' => 0], $gone['blockers']);

        $none = $this->byId($payload['people'], $roleless->getId());
        $this->assertSame([], $none['roleIds']);
        $this->assertTrue($none['isActive']);

        // Active people first, then by name; the inactive person sorts after the active ones despite "Aa".
        $order = array_column($payload['people'], 'id');
        $this->assertLessThan(array_search($inactive->getId(), $order, true), array_search($onShift->getId(), $order, true));
        $this->assertLessThan(array_search($inactive->getId(), $order, true), array_search($roleless->getId(), $order, true));
        $this->assertLessThan(array_search($roleless->getId(), $order, true), array_search($onShift->getId(), $order, true));

        $roleRow = $this->byId($payload['roles'], $cook->getId());
        $this->assertSame(['id', 'name', 'label', 'minimumManHours', 'peopleCount', 'reserved'], array_keys($roleRow));
        // JSON writes 20.0 as 20.
        $this->assertSame(['Zeta cook', 20, 2, false], [$roleRow['label'], $roleRow['minimumManHours'], $roleRow['peopleCount'], $roleRow['reserved']]);
        $hostRow = $this->byId($payload['roles'], $host->getId());
        $this->assertSame([1, null], [$hostRow['peopleCount'], $hostRow['minimumManHours']]);
        $labels = array_column($payload['roles'], 'label');
        $this->assertLessThan(array_search('Zeta cook', $labels, true), array_search('Alpha host', $labels, true));

        $active = count(array_filter($payload['people'], fn($p) => $p['isActive']));
        $this->assertSame(['active', 'onShift', 'inactive'], array_keys($payload['summary']));
        $this->assertSame($active, $payload['summary']['active']);
        $this->assertSame(count($payload['people']) - $active, $payload['summary']['inactive']);
        $this->assertSame(
            count(array_filter($payload['people'], fn($p) => $p['isActive'] && $p['lastActive']['onShift'])),
            $payload['summary']['onShift']
        );
        $this->assertGreaterThanOrEqual(1, $payload['summary']['onShift']);
        $this->assertGreaterThanOrEqual(1, $payload['summary']['inactive']);
    }

    public function test_people_and_roles_sort_by_greek_alphabet_ignoring_accents(): void
    {
        $names = ['Βασιλική', 'Άννα', 'Αλέξης'];
        $users = [];
        $roles = [];
        foreach ($names as $name) {
            $users[$name] = StaffEntitiesTest::makeUser($this->em, $name, $this->email());
            $roles[$name] = StaffEntitiesTest::makeRole($this->em, $this->unique('greek'), $name);
        }
        $payload = $this->listPayload();

        $order = fn(array $rows, array $byName) => array_values(array_filter(
            array_column($rows, 'id'),
            fn(int $id) => in_array($id, array_map(fn($e) => $e->getId(), $byName), true)
        ));
        $expect = fn(array $byName) => array_map(fn(string $n) => $byName[$n]->getId(), ['Αλέξης', 'Άννα', 'Βασιλική']);

        $this->assertSame($expect($users), $order($payload['people'], $users));
        $this->assertSame($expect($roles), $order($payload['roles'], $roles));
    }

    public function test_an_inactive_person_with_an_open_scan_is_on_shift_on_the_wire(): void
    {
        $before = $this->listPayload()['summary'];
        $user = StaffEntitiesTest::makeUser($this->em, 'Forgot Clockout', $this->email(), [], false);
        StaffEntitiesTest::makeScan($this->em, $user, '2024-09-30 09:00:00', null);

        $payload = $this->listPayload();
        $person = $this->byId($payload['people'], $user->getId());

        // What the time clock says; "Ανενεργός" beating "Στη βάρδια" is a front-end precedence, not decided here.
        $this->assertTrue($person['lastActive']['onShift']);
        $this->assertFalse($person['isActive']);
        // The summary's onShift counts active people only, so this person is just one more inactive.
        $this->assertSame($before['onShift'], $payload['summary']['onShift']);
        $this->assertSame($before['inactive'] + 1, $payload['summary']['inactive']);
    }

    public function test_no_endpoint_returns_a_pin(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Secret Keeper', $this->email(), [], true, '987654');

        $response = $this->call(ListStaff::class, 'GET', '/admin/api/staff');
        $body = (string) $response->getBody();
        $person = $this->byId($this->json($response)['people'], $user->getId());

        foreach (['pin', 'password', 'passwordHash', 'password_hash'] as $key) {
            $this->assertArrayNotHasKey($key, $person);
        }
        $this->assertStringNotContainsString('987654', $body);
        $this->assertStringNotContainsString($user->getPasswordHash(), $body);
    }

    public function test_a_reserved_role_is_flagged(): void
    {
        $this->assertSame(['webmaster', 'employee', 'terminal', 'waiter'], Role::RESERVED_NAMES);
        $prep = $this->roleNamed('prep', 'Prep');
        $waiter = $this->roleNamed('waiter', 'Waiter');

        $roles = $this->listPayload()['roles'];

        $this->assertTrue($this->byId($roles, $waiter->getId())['reserved']);
        $this->assertFalse($this->byId($roles, $prep->getId())['reserved']);
        $this->assertTrue($waiter->isReserved());
        $this->assertFalse($prep->isReserved());
    }

    public function test_permission_rows_carry_their_catalog_label(): void
    {
        $known = $this->permission('/orders-app/*');
        $unknown = $this->permission('/zz-unknown/' . bin2hex(random_bytes(3)));
        $known->setAllowedRoles(['waiter', 'webmaster']);
        $this->em->flush();

        $rows = $this->listPayload()['permissions'];

        $row = $this->byId($rows, $known->getId());
        $this->assertSame(['id', 'path', 'group', 'label', 'description', 'roleNames'], array_keys($row));
        $this->assertSame(['Εφαρμογές', 'Παραγγελίες'], [$row['group'], $row['label']]);
        $this->assertSame(['waiter', 'webmaster'], $row['roleNames']);
        $other = $this->byId($rows, $unknown->getId());
        $this->assertSame(['Άλλα', $unknown->getPath(), ['webmaster']], [$other['group'], $other['label'], $other['roleNames']]);

        // Group order first, then label within a group.
        $groups = array_values(array_unique(array_column($rows, 'group')));
        $expected = array_values(array_intersect(\Application\Services\PermissionCatalog::groups(), $groups));
        $this->assertSame($expected, $groups);
        $this->assertLessThan(
            array_search($unknown->getId(), array_column($rows, 'id'), true),
            array_search($known->getId(), array_column($rows, 'id'), true)
        );
    }

    /** roles.name is unique and the live database already holds these names, so reuse a row when there is one. */
    private function roleNamed(string $name, string $label): Role
    {
        return $this->em->getRepository(Role::class)->findOneBy(['name' => $name])
            ?? StaffEntitiesTest::makeRole($this->em, $name, $label);
    }

    private function permission(string $path): UserPermission
    {
        $existing = $this->em->getRepository(UserPermission::class)->findOneBy(['path' => $path]);
        if ($existing !== null) {
            return $existing;
        }
        $permission = new UserPermission();
        $permission->setPath($path);
        // allowed_roles is NOT NULL and an empty simple_array is stored as NULL, so a row always names a role.
        $permission->setAllowedRoles(['webmaster']);
        $this->em->persist($permission);
        $this->em->flush();
        return $permission;
    }

    public function test_blockers_count_scans_shifts_tokens_and_orders_through_both_columns(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->unique('shift'), 'Shift role');
        $user = StaffEntitiesTest::makeUser($this->em, 'Busy Person', $this->email());
        $other = StaffEntitiesTest::makeUser($this->em, 'Other Person', $this->email());
        StaffEntitiesTest::makeScan($this->em, $user, '2026-10-01 09:00:00', '2026-10-01 17:00:00');
        StaffEntitiesTest::makeScan($this->em, $user, '2026-10-02 09:00:00', null);
        $slot = new DailyRoleSlot(new DateTime('2026-10-03'), $role);
        $this->em->persist($slot);
        $this->em->persist(new WorkShift($user, $slot, new DateTime('2026-10-03 09:00'), new DateTime('2026-10-03 17:00')));
        $this->em->flush();
        $conn = $this->em->getConnection();
        foreach (['a', 'b', 'c'] as $suffix) {
            $conn->executeStatement(
                "INSERT INTO api_tokens (user_id, token_hash, created_at, expires_at) VALUES (?, ?, now(), now() + interval '1 day')",
                [$user->getId(), bin2hex(random_bytes(16)) . $suffix]
            );
        }
        $this->makeOrder($user, null);          // waiter only
        $this->makeOrder(null, $user);          // employee only
        $this->makeOrder($user, $user);         // both columns: still one order
        $this->makeOrder($other, null);         // someone else's

        $support = $this->support();
        $this->assertSame(['scans' => 2, 'shifts' => 1, 'orders' => 3, 'tokens' => 3], $support->blockers($user));
        $this->assertSame(['scans' => 0, 'shifts' => 0, 'orders' => 1, 'tokens' => 0], $support->blockers($other));

        $person = $this->byId($this->listPayload()['people'], $user->getId());
        $this->assertSame(['scans' => 2, 'shifts' => 1, 'orders' => 3, 'tokens' => 3], $person['blockers']);
    }

    public function test_support_lookups(): void
    {
        $a = StaffEntitiesTest::makeRole($this->em, $this->unique('a'), 'A');
        $b = StaffEntitiesTest::makeRole($this->em, $this->unique('b'), 'B');
        $user = StaffEntitiesTest::makeUser($this->em, 'Counted', $this->email(), [$a], false);
        StaffEntitiesTest::makeUser($this->em, 'Counted Too', $this->email(), [$a, $b]);
        $support = $this->support(null);

        $byId = $support->rolesById([$a->getId(), $b->getId(), $a->getId()]);
        $this->assertSame([$a->getId(), $b->getId()], array_keys($byId));
        $this->assertNull($support->rolesById([$a->getId(), 2147483647]));
        $this->assertSame([], $support->rolesById([]));
        // Ids outside int4 (or not positive) can never name a role; they must not reach the query (SQLSTATE 22003).
        foreach ([2147483648, 0, -1] as $bad) {
            $this->assertNull($support->rolesById([$a->getId(), $bad]), "id $bad");
        }

        $counts = $support->peopleCounts();
        $this->assertSame([2, 1], [$counts[$a->getId()], $counts[$b->getId()]]);
        $this->assertSame(0, $counts[StaffEntitiesTest::makeRole($this->em, $this->unique('c'), 'C')->getId()] ?? 0);

        $this->assertNull($support->sessionUserId());
        $this->assertSame(7, $this->support(7)->sessionUserId());
        // A provider that throws (a container miss, a stale serialized user) means nobody is logged in.
        $throwing = new StaffApiSupport(
            $support->users(),
            $support->roles(),
            $support->permissions(),
            $this->container->get(\Domain\Repositories\ScansRepository::class),
            $this->em,
            function (): ?int {
                throw new \RuntimeException('no session');
            }
        );
        $this->assertNull($throwing->sessionUserId());

        $webmaster = $this->roleNamed('webmaster', 'Webmaster');
        $admin = StaffEntitiesTest::makeUser($this->em, 'Admin Person', $this->email(), [$webmaster], false);
        $ids = $support->webmasterIds();
        $this->assertContains($admin->getId(), $ids);
        $this->assertNotContains($user->getId(), $ids);
        // An inactive webmaster cannot sign in, so the active-only list leaves them out.
        $this->assertNotContains($admin->getId(), $support->webmasterIds(true));
        $activeAdmin = StaffEntitiesTest::makeUser($this->em, 'Active Admin', $this->email(), [$webmaster], true);
        $this->assertContains($activeAdmin->getId(), $support->webmasterIds(true));
        $this->assertContains($activeAdmin->getId(), $support->webmasterIds());

    }

    public function test_the_page_load_runs_a_fixed_number_of_queries(): void
    {
        // Several people with roles, scans, orders and tokens, so a per-person query would push the count up.
        $role = StaffEntitiesTest::makeRole($this->em, $this->unique('q'), 'Q');
        for ($i = 0; $i < 5; $i++) {
            $user = StaffEntitiesTest::makeUser($this->em, 'Query Person ' . $i, $this->email(), [$role], $i % 2 === 0);
            StaffEntitiesTest::makeScan($this->em, $user, '2026-10-01 09:00:00', null);
            $this->makeOrder($user, $user);
        }

        $log = new QueryLog($this->em);
        $em = $log->em();
        $support = new StaffApiSupport(
            $em->getRepository(User::class),
            $em->getRepository(Role::class),
            $em->getRepository(UserPermission::class),
            $em->getRepository(Scan::class),
            $em
        );

        $payload = (new ListStaff($support))->payload();

        $this->assertGreaterThanOrEqual(5, count($payload['people']));
        // people + their roles (fetch-join), roles, people per role, permissions, last scans, blockers.
        $this->assertCount(6, $log->selects(), $log->dump());
        $this->assertCount(6, $log->sql, 'the page load only reads');
    }
}
