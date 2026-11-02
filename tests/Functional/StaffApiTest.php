<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Staff\CreatePerson;
use Application\Actions\Admin\Api\Staff\DeletePerson;
use Application\Actions\Admin\Api\Staff\ListStaff;
use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use Application\Actions\Admin\Api\Staff\UpdatePerson;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\DailyRoleSlot;
use Domain\Entities\Order;
use Domain\Entities\Role;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Domain\Entities\WorkShift;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\ApiTestCase;
use Tests\Support\QueryLog;

final class StaffApiTest extends ApiTestCase
{
    /** Added to a person's id to get a session user id that is not the person being saved. */
    private const NOT_THE_TARGET = 1_000_000;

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
            (new DateTimeImmutable('2030-01-01 09:00:00'))->getTimestamp(),
            (new DateTimeImmutable($person['lastActive']['at']))->getTimestamp(),
            'the same instant, whatever zone the string is spelled in'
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
        $this->assertSame(['webmaster', 'employee', 'terminal', 'waiter', 'shopping_lists_manager'], Role::RESERVED_NAMES);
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

    // ---- Task 5: create and update a person ------------------------------------------------------------------

    /** Actions are built by hand so a test can say who is logged in. */
    /**
     * The 2026-11-04 split: the PIN and the password are separate columns. Changing one from the drawer must never
     * move the other -- /login accepts the password only, the users-app PIN paths the PIN only.
     */
    public function test_a_pin_change_touches_only_the_pin_column(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Split Pin', $this->email());
        $user->setPin('1234');
        $this->em->flush();
        $passwordHashBefore = $user->getPasswordHash();

        $this->assertSame(200, $this->update($user->getId(), ['pin' => '555666'])->getStatusCode());

        $this->assertSame($passwordHashBefore, $user->getPasswordHash(), 'the password hash must not move on a PIN change');
        $this->assertTrue(password_verify('555666', $user->getPinHash()));
        $this->assertFalse(password_verify('555666', $user->getPasswordHash()), 'the new PIN must not sign in at /login');
    }

    public function test_a_password_change_touches_only_the_password_column(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Split Pass', $this->email());
        $user->setPin('1234');
        $this->em->flush();
        $pinHashBefore = $user->getPinHash();

        $this->assertSame(200, $this->update($user->getId(), ['password' => 'καινούριος8'])->getStatusCode());

        $this->assertSame($pinHashBefore, $user->getPinHash(), 'the pin hash must not move on a password change');
        $this->assertTrue(password_verify('καινούριος8', $user->getPasswordHash()));
        $this->assertFalse(password_verify('καινούριος8', $user->getPinHash()));
    }

    /** Empty means unchanged, for both: a body without the keys leaves both hashes byte-identical. */
    public function test_absent_credential_keys_keep_both_hashes(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Keeps Both', $this->email());
        $user->setPin('4321');
        $this->em->flush();
        $password = $user->getPasswordHash();
        $pin = $user->getPinHash();

        $this->assertSame(200, $this->update($user->getId(), ['name' => 'Keeps Both Renamed'])->getStatusCode());

        $this->assertSame($password, $user->getPasswordHash());
        $this->assertSame($pin, $user->getPinHash());
    }

    public function test_a_short_or_non_string_password_is_refused(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Short Pass', $this->email());
        $hash = $user->getPasswordHash();

        $short = $this->update($user->getId(), ['password' => 'μικρός7']);
        $this->assertSame(422, $short->getStatusCode());
        $this->assertSame('Ο κωδικός πρέπει να έχει τουλάχιστον 8 χαρακτήρες', $this->json($short)['error']['fields']['password']);

        $this->assertSame(422, $this->update($user->getId(), ['password' => 12345678])->getStatusCode());
        $this->assertSame($hash, $user->getPasswordHash(), 'a refused password writes nothing');
    }

    /**
     * A person created PIN-only can still sign in at /login with it -- the same copy-to-both rule the split
     * migration applied to existing rows. Created with both, the two secrets are apart from the first moment.
     */
    public function test_create_seeds_the_password_from_the_pin_only_when_no_password_is_given(): void
    {
        $pinOnly = $this->json($this->create(['name' => 'Pin Only', 'email' => $this->email(), 'pin' => '2468']))['person'];
        $stored = $this->support()->users()->find($pinOnly['id']);
        $this->assertTrue(password_verify('2468', $stored->getPinHash()));
        $this->assertTrue(password_verify('2468', $stored->getPasswordHash()), 'PIN-only create: the PIN seeds the password too');

        $both = $this->json($this->create(['name' => 'Both Secrets', 'email' => $this->email(), 'pin' => '1357', 'password' => 'ασφαλής123']))['person'];
        $storedBoth = $this->support()->users()->find($both['id']);
        $this->assertTrue(password_verify('1357', $storedBoth->getPinHash()));
        $this->assertTrue(password_verify('ασφαλής123', $storedBoth->getPasswordHash()));
        $this->assertFalse(password_verify('1357', $storedBoth->getPasswordHash()), 'created with both, the PIN does not sign in');
    }

    private function create(?array $body, ?int $sessionUserId = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/api/staff');
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        return (new CreatePerson($this->support($sessionUserId)))($request, new Response());
    }

    private function update(int|string $id, ?array $body, ?int $sessionUserId = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/admin/api/staff/' . $id);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        return (new UpdatePerson($this->support($sessionUserId)))($request, new Response(), ['id' => (string) $id]);
    }

    private function newPerson(array $overrides = []): array
    {
        return $overrides + ['name' => 'New Person', 'email' => $this->email(), 'pin' => '4420'];
    }

    /** Re-reads the row from the database, so a test sees what was really written. */
    private function fresh(User $user): User
    {
        $this->em->refresh($user);
        return $user;
    }

    /** Switches off every webmaster already in the (live) database for this test, so a test controls who is the last. */
    private function retireWebmasters(): Role
    {
        $support = $this->support();
        foreach ($support->webmasterIds(true) as $id) {
            $support->users()->find($id)->setIsActive(false);
        }
        $this->em->flush();
        return $this->roleNamed('webmaster', 'Webmaster');
    }

    public function test_create_requires_name_email_and_pin(): void
    {
        $before = $this->support()->users()->count([]);
        $response = $this->create([]);

        $this->assertSame(422, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('validation', $error['code']);
        $this->assertEqualsCanonicalizing(['name', 'email', 'pin'], array_keys($error['fields']));
        $this->assertSame($before, $this->support()->users()->count([]));

        $this->assertSame(400, $this->create(null)->getStatusCode());
    }

    public function test_create_saves_a_person_and_their_roles(): void
    {
        $cook = StaffEntitiesTest::makeRole($this->em, $this->unique('cook'), 'Cook');
        $host = StaffEntitiesTest::makeRole($this->em, $this->unique('host'), 'Host');
        $before = $this->listPayload()['summary'];
        $email = $this->email();

        $response = $this->create([
            'name' => '  Maria Papa  ', 'email' => " $email ", 'pin' => '4420', 'roleIds' => [$cook->getId(), $host->getId()],
            'hourlyRate' => 11.5, 'phone' => '6900000000', 'notes' => 'opens on Fridays',
        ]);

        $this->assertSame(201, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame(['person', 'summary'], array_keys($body));
        $person = $body['person'];
        $this->assertSame(['Maria Papa', $email, '6900000000', 11.5, 'opens on Fridays', true], [
            $person['name'], $person['email'], $person['phone'], $person['hourlyRate'], $person['notes'], $person['isActive'],
        ]);
        $this->assertSame([$cook->getId(), $host->getId()], $person['roleIds']);
        $this->assertSame(['scans' => 0, 'shifts' => 0, 'orders' => 0, 'tokens' => 0], $person['blockers']);
        $this->assertSame(['at' => null, 'onShift' => false], $person['lastActive']);
        $this->assertSame($before['active'] + 1, $body['summary']['active']);
        $this->assertSame($before['inactive'], $body['summary']['inactive']);

        // What reached the database, read back from it.
        $stored = $this->fresh($this->support()->users()->find($person['id']));
        $this->assertTrue(password_verify('4420', $stored->getPasswordHash()));
        $this->assertSame('Maria Papa', $stored->getFullName());
        $this->assertEqualsCanonicalizing([$cook->getId(), $host->getId()], array_map(fn(Role $r) => $r->getId(), $stored->getRoles()));
        $this->assertSame(
            [$person['id']],
            array_column(array_filter($this->listPayload()['people'], fn($p) => $p['email'] === $email), 'id')
        );
    }

    public function test_create_defaults_what_is_absent_and_never_echoes_the_pin(): void
    {
        $response = $this->create($this->newPerson(['pin' => '90210']));

        $this->assertSame(201, $response->getStatusCode());
        $raw = (string) $response->getBody();
        $person = $this->json($response)['person'];
        $this->assertSame([[], 0, null, null, true], [$person['roleIds'], $person['hourlyRate'], $person['phone'], $person['notes'], $person['isActive']]);
        foreach (['pin', 'password', 'passwordHash', 'password_hash'] as $key) {
            $this->assertArrayNotHasKey($key, $person);
        }
        $this->assertStringNotContainsString('90210', $raw);
        $this->assertStringNotContainsString($this->support()->users()->find($person['id'])->getPasswordHash(), $raw);

        $inactive = $this->create($this->newPerson(['isActive' => false, 'hourlyRate' => 0]));
        $this->assertFalse($this->json($inactive)['person']['isActive']);
        $this->assertSame(0, $this->json($inactive)['person']['hourlyRate']);
    }

    public function test_create_accepts_an_empty_role_list(): void
    {
        $response = $this->create($this->newPerson(['roleIds' => []]));

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame([], $this->json($response)['person']['roleIds']);
    }

    public function test_pin_must_be_four_to_eight_digits(): void
    {
        foreach (['12a4', '123', '123456789', '', ' 4420', "4420\n", '٤٤٢٠', 4420, null, ['4420']] as $bad) {
            $response = $this->create($this->newPerson(['pin' => $bad]));
            $this->assertSame(422, $response->getStatusCode(), json_encode($bad));
            $this->assertSame(['pin'], array_keys($this->json($response)['error']['fields']), json_encode($bad));
        }
        foreach (['0000', '12345678'] as $good) {
            $this->assertSame(201, $this->create($this->newPerson(['pin' => $good]))->getStatusCode(), $good);
        }

        $user = StaffEntitiesTest::makeUser($this->em, 'Pin Holder', $this->email(), [], true, '1111');
        foreach (['12a4', '123', '', 7777, null] as $bad) {
            $this->assertSame(422, $this->update($user->getId(), ['pin' => $bad])->getStatusCode(), json_encode($bad));
        }
        $this->assertTrue(password_verify('1111', $this->fresh($user)->getPasswordHash()));
    }

    public function test_a_duplicate_email_is_a_field_error(): void
    {
        $email = $this->email();
        StaffEntitiesTest::makeUser($this->em, 'First Holder', $email);
        $before = $this->support()->users()->count([]);

        $response = $this->create($this->newPerson(['email' => '  ' . strtoupper($email) . ' ']));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['email'], array_keys($this->json($response)['error']['fields']));
        $this->assertSame($before, $this->support()->users()->count([]));
    }

    public function test_update_checks_email_uniqueness_only_when_the_address_changes(): void
    {
        $shared = $this->email();
        $a = StaffEntitiesTest::makeUser($this->em, 'Legacy A', $shared);
        $b = StaffEntitiesTest::makeUser($this->em, 'Legacy B', $shared);
        $other = StaffEntitiesTest::makeUser($this->em, 'Other', $this->email());

        // The live data already holds such pairs: saving the same address, or another field, must still work.
        $this->assertSame(200, $this->update($a->getId(), ['email' => $shared])->getStatusCode());
        $this->assertSame(200, $this->update($a->getId(), ['email' => strtoupper($shared)])->getStatusCode());
        // "Unchanged" is decided case-insensitively but nothing is validated then, so nothing may be written:
        // Login matches email_address exactly, and a case-only resend must not rename the sign-in username.
        $this->assertSame($shared, $this->fresh($a)->getEmailAddress());
        $this->assertSame(200, $this->update($a->getId(), ['email' => ' ' . $shared . ' '])->getStatusCode());
        $this->assertSame($shared, $this->fresh($a)->getEmailAddress());
        $this->assertSame(200, $this->update($b->getId(), ['name' => 'Legacy B2'])->getStatusCode());

        $taken = $this->update($a->getId(), ['email' => ' ' . strtoupper($other->getEmailAddress())]);
        $this->assertSame(422, $taken->getStatusCode());
        $this->assertSame(['email'], array_keys($this->json($taken)['error']['fields']));
        // The stored address is untouched by the case-only resends and by the refused change.
        $this->assertSame($shared, $this->fresh($a)->getEmailAddress());

        $free = $this->email();
        $moved = $this->update($a->getId(), ['email' => $free]);
        $this->assertSame(200, $moved->getStatusCode());
        $this->assertSame($free, $this->json($moved)['person']['email']);
    }

    public function test_update_validates_present_keys_and_leaves_the_rest(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->unique('keep'), 'Keep');
        $user = StaffEntitiesTest::makeUser($this->em, 'Untouched', $this->email(), [$role]);
        $user->setPhone('6911111111');
        $user->setNotes('note');
        $this->em->flush();
        $email = $user->getEmailAddress();

        $response = $this->update($user->getId(), ['hourlyRate' => 9.5]);
        $this->assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame(['person', 'summary'], array_keys($body));
        $this->assertSame(['Untouched', $email, 9.5, '6911111111', 'note', [$role->getId()]], [
            $body['person']['name'], $body['person']['email'], $body['person']['hourlyRate'],
            $body['person']['phone'], $body['person']['notes'], $body['person']['roleIds'],
        ]);
        $this->assertSame(9.5, $this->fresh($user)->getHourlyRate());

        // Every present key must validate; each bad body leaves the person exactly as it was.
        $bad = [
            'hourlyRate' => [9999, -1, 200.01, null, '9.5', true, []],
            'name' => ['', '   ', null, 7, str_repeat('n', 161)],
            'email' => ['', 'not-an-email', null, 7, 'a@b c', str_repeat('e', 130) . '@x.gr'],
            'phone' => [str_repeat('1', 33), 123, true, []],
            'notes' => [str_repeat('n', 2001), 5, false],
            'isActive' => ['false', 0, 1, null, 'yes'],
            'roleIds' => ['1', null, 7, [[1]], ['a'], [1.5], [true], ['k' => 1], [0], [-1]],
        ];
        foreach ($bad as $key => $values) {
            foreach ($values as $value) {
                $response = $this->update($user->getId(), [$key => $value]);
                $this->assertSame(422, $response->getStatusCode(), $key . ' = ' . json_encode($value));
                $this->assertSame([$key], array_keys($this->json($response)['error']['fields']), $key . ' = ' . json_encode($value));
            }
        }
        $fresh = $this->fresh($user);
        $this->assertSame(['Untouched', $email, 9.5, '6911111111', 'note', true], [
            $fresh->getFullName(), $fresh->getEmailAddress(), $fresh->getHourlyRate(), $fresh->getPhone(), $fresh->getNotes(), $fresh->getIsActive(),
        ]);

        $response = $this->update($user->getId(), ['name' => '']);
        $this->assertSame(422, $response->getStatusCode());

        $cleared = $this->update($user->getId(), ['phone' => null, 'notes' => '   ']);
        $this->assertSame(200, $cleared->getStatusCode());
        $this->assertSame([null, null], [$this->json($cleared)['person']['phone'], $this->json($cleared)['person']['notes']]);
        $this->assertSame(['Untouched', $email], [$this->fresh($user)->getFullName(), $this->fresh($user)->getEmailAddress()]);

        $this->assertSame(200, $this->update($user->getId(), ['email' => $email])->getStatusCode());
        $zero = $this->update($user->getId(), ['hourlyRate' => 0]);
        $this->assertSame([200, 0], [$zero->getStatusCode(), $this->json($zero)['person']['hourlyRate']]);
        $this->assertSame(200, $this->update($user->getId(), [])->getStatusCode());
        $this->assertSame(400, $this->update($user->getId(), null)->getStatusCode());
    }

    public function test_update_reports_every_field_error_at_once_and_writes_nothing(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Stays', $this->email());

        $response = $this->update($user->getId(), ['name' => '', 'pin' => '1', 'roleIds' => [999999], 'phone' => 5]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertEqualsCanonicalizing(['name', 'pin', 'roleIds', 'phone'], array_keys($this->json($response)['error']['fields']));
        $this->assertSame('Stays', $this->fresh($user)->getFullName());
    }

    public function test_update_can_change_the_pin(): void
    {
        // Reversed with the 2026-11-04 split: a PIN change writes pin_hash, never password_hash. The old version of
        // this test pinned the single-secret behaviour (the PIN WAS the password); the no-leak assertions stay.
        $user = StaffEntitiesTest::makeUser($this->em, 'Pin Changer', $this->email(), [], true, '1111');

        $response = $this->update($user->getId(), ['pin' => '7777']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('7777', (string) $response->getBody());
        $this->assertArrayNotHasKey('pin', $this->json($response)['person']);
        $hash = $this->fresh($user)->getPinHash();
        $this->assertTrue(password_verify('7777', $hash));
        $this->assertFalse(password_verify('1111', $hash));
        $this->assertStringNotContainsString($hash, (string) $response->getBody());
        $this->assertTrue(password_verify('1111', $this->fresh($user)->getPasswordHash()), 'the password keeps the pre-split secret');
    }

    public function test_update_replaces_the_role_list(): void
    {
        $a = StaffEntitiesTest::makeRole($this->em, $this->unique('a'), 'A');
        $b = StaffEntitiesTest::makeRole($this->em, $this->unique('b'), 'B');
        $user = StaffEntitiesTest::makeUser($this->em, 'Role Holder', $this->email(), [$a]);

        $response = $this->update($user->getId(), ['roleIds' => [$b->getId(), $b->getId()]]);
        $this->assertSame([$b->getId()], $this->json($response)['person']['roleIds']);
        $this->assertSame([$b->getId()], array_map(fn(Role $r) => $r->getId(), $this->fresh($user)->getRoles()));

        $response = $this->update($user->getId(), ['roleIds' => []]);
        $this->assertSame([], $this->json($response)['person']['roleIds']);
        $this->assertSame([], $this->fresh($user)->getRoles());
    }

    public function test_unknown_or_out_of_range_role_ids_are_rejected(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Role Shopper', $this->email());
        $role = StaffEntitiesTest::makeRole($this->em, $this->unique('real'), 'Real');

        foreach ([[999999], [3000000000], [$role->getId(), 999999], ['3000000000']] as $ids) {
            $update = $this->update($user->getId(), ['roleIds' => $ids]);
            $this->assertSame(422, $update->getStatusCode(), json_encode($ids));
            $this->assertSame(['roleIds'], array_keys($this->json($update)['error']['fields']));

            $before = $this->support()->users()->count([]);
            $create = $this->create($this->newPerson(['roleIds' => $ids]));
            $this->assertSame(422, $create->getStatusCode(), json_encode($ids));
            $this->assertSame(['roleIds'], array_keys($this->json($create)['error']['fields']));
            $this->assertSame($before, $this->support()->users()->count([]));
        }
        $this->assertSame([], $this->fresh($user)->getRoles());
    }

    public function test_out_of_range_or_unknown_person_id_is_not_found(): void
    {
        foreach ([3000000000, 2147483647, 0, '99999999999999999999'] as $id) {
            $response = $this->update($id, ['name' => 'Ghost']);
            $this->assertSame(404, $response->getStatusCode(), (string) $id);
            $this->assertSame('not_found', $this->json($response)['error']['code']);
        }
        // The 404 comes before the body is looked at.
        $this->assertSame(404, $this->update(3000000000, null)->getStatusCode());
    }

    public function test_you_cannot_lock_yourself_out(): void
    {
        $webmaster = $this->retireWebmasters();
        $me = StaffEntitiesTest::makeUser($this->em, 'Me Owner', $this->email(), [$webmaster]);
        // A second active webmaster exists, so only the self rule can be what refuses.
        StaffEntitiesTest::makeUser($this->em, 'Other Owner', $this->email(), [$webmaster]);
        $other = StaffEntitiesTest::makeRole($this->em, $this->unique('other'), 'Other');

        $deactivate = $this->update($me->getId(), ['isActive' => false], $me->getId());
        $this->assertSame(409, $deactivate->getStatusCode());
        $this->assertSame('conflict', $this->json($deactivate)['error']['code']);
        $this->assertStringContainsString('δικό σας', $this->json($deactivate)['error']['message']);

        $drop = $this->update($me->getId(), ['roleIds' => [$other->getId()]], $me->getId());
        $this->assertSame(409, $drop->getStatusCode());
        $this->assertStringContainsString('webmaster', $this->json($drop)['error']['message']);
        $this->assertSame(409, $this->update($me->getId(), ['roleIds' => []], $me->getId())->getStatusCode());

        $me = $this->fresh($me);
        $this->assertTrue($me->getIsActive());
        $this->assertTrue($me->hasRole('webmaster'));

        // Everything else about yourself is fine, including keeping the role among others.
        $this->assertSame(200, $this->update($me->getId(), ['name' => 'Me Renamed', 'isActive' => true], $me->getId())->getStatusCode());
        $keep = $this->update($me->getId(), ['roleIds' => [$webmaster->getId(), $other->getId()]], $me->getId());
        $this->assertSame(200, $keep->getStatusCode());
        // Someone else's account is not covered by the self rule.
        $someone = StaffEntitiesTest::makeUser($this->em, 'Someone', $this->email(), [$webmaster]);
        $this->assertSame(200, $this->update($someone->getId(), ['isActive' => false], $me->getId())->getStatusCode());
    }

    public function test_a_person_without_webmaster_cannot_deactivate_themselves_either(): void
    {
        // A non-webmaster is locked out by deactivating themselves just the same.
        $this->retireWebmasters();
        $me = StaffEntitiesTest::makeUser($this->em, 'Plain Me', $this->email());

        $this->assertSame(409, $this->update($me->getId(), ['isActive' => false], $me->getId())->getStatusCode());
        $this->assertTrue($this->fresh($me)->getIsActive());
    }

    public function test_the_last_webmaster_keeps_the_role(): void
    {
        $webmaster = $this->retireWebmasters();
        $last = StaffEntitiesTest::makeUser($this->em, 'Last Owner', $this->email(), [$webmaster]);
        $cook = StaffEntitiesTest::makeRole($this->em, $this->unique('cook'), 'Cook');
        // Someone else is logged in, so the self rule is out of the picture.
        $session = $last->getId() + self::NOT_THE_TARGET;

        $drop = $this->update($last->getId(), ['roleIds' => [$cook->getId()]], $session);
        $this->assertSame(409, $drop->getStatusCode());
        $this->assertStringContainsString('τελευταίος', $this->json($drop)['error']['message']);
        $deactivate = $this->update($last->getId(), ['isActive' => false], $session);
        $this->assertSame(409, $deactivate->getStatusCode());
        $this->assertStringContainsString('τελευταίος', $this->json($deactivate)['error']['message']);
        $last = $this->fresh($last);
        $this->assertTrue($last->getIsActive());
        $this->assertTrue($last->hasRole('webmaster'));

        // Edits that keep them an active webmaster go through.
        $this->assertSame(200, $this->update($last->getId(), ['name' => 'Last Renamed', 'isActive' => true], $session)->getStatusCode());
        $this->assertSame(200, $this->update($last->getId(), ['roleIds' => [$webmaster->getId(), $cook->getId()]], $session)->getStatusCode());

        // An inactive webmaster cannot sign in, so does not count as a second one.
        $inactive = StaffEntitiesTest::makeUser($this->em, 'Retired Owner', $this->email(), [$webmaster], false);
        $this->assertSame(409, $this->update($last->getId(), ['isActive' => false], $session)->getStatusCode());
        $this->assertSame(409, $this->update($last->getId(), ['roleIds' => []], $session)->getStatusCode());
        // ...and losing that role costs nothing.
        $this->assertSame(200, $this->update($inactive->getId(), ['roleIds' => []], $session)->getStatusCode());
    }

    public function test_with_a_second_active_webmaster_both_changes_succeed(): void
    {
        $webmaster = $this->retireWebmasters();
        $first = StaffEntitiesTest::makeUser($this->em, 'First Owner', $this->email(), [$webmaster]);
        $second = StaffEntitiesTest::makeUser($this->em, 'Second Owner', $this->email(), [$webmaster]);
        $session = $first->getId() + self::NOT_THE_TARGET;

        $drop = $this->update($first->getId(), ['roleIds' => []], $session);
        $this->assertSame(200, $drop->getStatusCode());
        $this->assertSame([], $this->json($drop)['person']['roleIds']);

        $deactivate = $this->update($second->getId(), ['isActive' => false], $session);
        $this->assertSame(409, $deactivate->getStatusCode(), 'now the second is the last one');
        // Put the first back, and then either can go.
        $this->assertSame(200, $this->update($first->getId(), ['roleIds' => [$webmaster->getId()]], $session)->getStatusCode());
        $deactivate = $this->update($second->getId(), ['isActive' => false], $session);
        $this->assertSame(200, $deactivate->getStatusCode());
        $this->assertFalse($this->json($deactivate)['person']['isActive']);
    }

    public function test_the_write_summary_matches_the_list_summary(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Counted Worker', $this->email());
        StaffEntitiesTest::makeScan($this->em, $user, '2030-02-01 09:00:00', null);
        $before = $this->listPayload()['summary'];

        $response = $this->update($user->getId(), ['isActive' => false]);

        $this->assertSame(200, $response->getStatusCode());
        $summary = $this->json($response)['summary'];
        $this->assertSame($this->listPayload()['summary'], $summary);
        $this->assertSame(
            ['active' => $before['active'] - 1, 'onShift' => $before['onShift'] - 1, 'inactive' => $before['inactive'] + 1],
            $summary
        );
        $this->assertTrue($this->json($response)['person']['lastActive']['onShift']);
    }

    public function test_a_stored_email_that_is_not_an_address_can_be_resent_but_not_replaced_by_another(): void
    {
        // The live data holds '' and bare words like "menia"; a form that PUTs the whole person sends them back.
        foreach (['', 'menia'] as $stored) {
            $user = StaffEntitiesTest::makeUser($this->em, 'Legacy Mail', $stored, [], false);

            $resent = $this->update($user->getId(), ['name' => 'Legacy Mail 2', 'email' => $stored, 'isActive' => true]);
            $this->assertSame(200, $resent->getStatusCode(), "resending '$stored'");
            $this->assertSame([$stored, 'Legacy Mail 2', true], [
                $this->json($resent)['person']['email'], $this->fresh($user)->getFullName(), $this->fresh($user)->getIsActive(),
            ]);
            $this->assertSame($stored, $this->fresh($user)->getEmailAddress());

            foreach (['', 'also-not-an-address', 'a@b c'] as $bad) {
                if ($bad === $stored) {
                    continue;
                }
                $changed = $this->update($user->getId(), ['email' => $bad]);
                $this->assertSame(422, $changed->getStatusCode(), "'$stored' -> '$bad'");
                $this->assertSame(['email'], array_keys($this->json($changed)['error']['fields']));
            }
            $this->assertSame($stored, $this->fresh($user)->getEmailAddress());

            // A real address is still accepted, and then the old value is no longer exempt.
            $fixed = $this->email();
            $this->assertSame(200, $this->update($user->getId(), ['email' => $fixed])->getStatusCode());
            $this->assertSame(422, $this->update($user->getId(), ['email' => $stored])->getStatusCode(), "back to '$stored'");
        }
        // On create there is no stored value to resend: the format always applies.
        $this->assertSame(422, $this->create($this->newPerson(['email' => 'menia']))->getStatusCode());
        $this->assertSame(422, $this->create($this->newPerson(['email' => '']))->getStatusCode());
    }

    public function test_resending_the_state_a_person_already_has_is_not_a_lock_out(): void
    {
        $this->retireWebmasters();
        $me = StaffEntitiesTest::makeUser($this->em, 'Inactive Me', $this->email(), [], false);

        // The self rule is about the transition: an already-inactive self staying inactive changes nothing.
        $this->assertSame(200, $this->update($me->getId(), ['isActive' => false, 'name' => 'Still Inactive'], $me->getId())->getStatusCode());
    }

    // ---- Task 6: delete a person -------------------------------------------------------------------------------

    private function delete(int|string $id, ?int $sessionUserId = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('DELETE', '/admin/api/staff/' . $id);
        return (new DeletePerson($this->support($sessionUserId)))($request, new Response(), ['id' => (string) $id]);
    }

    private function rowCount(string $table, int $userId, string $column = 'user_id'): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM $table WHERE $column = ?", [$userId]);
    }

    private function exists(int $userId): bool
    {
        return $this->rowCount('users', $userId, 'id') === 1;
    }

    private function makeToken(User $user): void
    {
        $this->em->getConnection()->executeStatement(
            "INSERT INTO api_tokens (user_id, token_hash, created_at, expires_at) VALUES (?, ?, now(), now() + interval '1 day')",
            [$user->getId(), bin2hex(random_bytes(16))]
        );
    }

    private function makeShift(User $user): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->unique('shift'), 'Shift role');
        $slot = new DailyRoleSlot(new DateTime('2026-10-03'), $role);
        $this->em->persist($slot);
        $this->em->persist(new WorkShift($user, $slot, new DateTime('2026-10-03 09:00'), new DateTime('2026-10-03 17:00')));
        $this->em->flush();
    }

    /** Asserts a refused delete: 409 conflict, and the person is still there. */
    private function assertRefused(ResponseInterface $response, User $user): string
    {
        $this->assertSame(409, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('conflict', $error['code']);
        $this->assertTrue($this->exists($user->getId()), 'a refused delete leaves the row');
        return $error['message'];
    }

    public function test_a_person_with_no_history_is_deleted(): void
    {
        $webmaster = $this->roleNamed('webmaster', 'Webmaster');
        $cook = StaffEntitiesTest::makeRole($this->em, $this->unique('cook'), 'Cook');
        $leaver = StaffEntitiesTest::makeUser($this->em, 'Leaving Person', $this->email(), [$cook, $webmaster]);
        $bystander = StaffEntitiesTest::makeUser($this->em, 'Staying Person', $this->email(), [$cook]);
        $id = $leaver->getId();
        $before = $this->listPayload()['summary'];
        $session = $id + self::NOT_THE_TARGET;

        $response = $this->delete($id, $session);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $this->json($response);
        $this->assertSame(['summary'], array_keys($payload));
        $this->assertSame(
            ['active' => $before['active'] - 1, 'onShift' => $before['onShift'], 'inactive' => $before['inactive']],
            $payload['summary']
        );
        $this->assertSame($this->listPayload()['summary'], $payload['summary']);
        $this->assertSame(0, $this->rowCount('users', $id, 'id'));
        $this->assertSame(0, $this->rowCount('user_roles', $id), 'the role links went with the person');
        $this->assertSame(1, $this->rowCount('users', $bystander->getId(), 'id'));
        $this->assertSame(1, $this->rowCount('user_roles', $bystander->getId()), 'nobody else lost a role');
        $this->assertStringNotContainsString('pin', strtolower((string) $response->getBody()));
        $this->assertNull($this->byId($this->listPayload()['people'], $id));
    }

    public function test_deleting_an_inactive_person_lowers_only_the_inactive_count(): void
    {
        $gone = StaffEntitiesTest::makeUser($this->em, 'Retired Person', $this->email(), [], false);
        $before = $this->listPayload()['summary'];

        $response = $this->delete($gone->getId(), $gone->getId() + self::NOT_THE_TARGET);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['active' => $before['active'], 'onShift' => $before['onShift'], 'inactive' => $before['inactive'] - 1],
            $this->json($response)['summary']
        );
    }

    public function test_a_person_with_scans_cannot_be_deleted(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Scanned Person', $this->email());
        StaffEntitiesTest::makeScan($this->em, $user, '2026-10-01 09:00:00', '2026-10-01 17:00:00');
        StaffEntitiesTest::makeScan($this->em, $user, '2026-10-02 09:00:00', null);

        $message = $this->assertRefused($this->delete($user->getId(), $user->getId() + self::NOT_THE_TARGET), $user);

        $this->assertSame('Έχει 2 καταγεγραμμένα ωράρια — απενεργοποιήστε τον/την αντί να διαγραφεί', $message);
        $this->assertSame(2, $this->rowCount('scans', $user->getId()));
    }

    public function test_a_person_with_a_work_shift_cannot_be_deleted(): void
    {
        // work_shifts.user_id cascades in the schema, so only this check stands between the delete and the shift.
        $user = StaffEntitiesTest::makeUser($this->em, 'Rostered Person', $this->email());
        $this->makeShift($user);

        $message = $this->assertRefused($this->delete($user->getId(), $user->getId() + self::NOT_THE_TARGET), $user);

        $this->assertSame('Έχει 1 βάρδια — απενεργοποιήστε τον/την αντί να διαγραφεί', $message);
        $this->assertSame(1, $this->rowCount('work_shifts', $user->getId()), 'the shift was not cascaded away');
    }

    public function test_a_person_who_waited_an_order_cannot_be_deleted(): void
    {
        // orders.user_id has no foreign key, so a delete would leave the order pointing at nobody.
        $user = StaffEntitiesTest::makeUser($this->em, 'Waiter Person', $this->email());
        $order = $this->makeOrder($user, null);

        $message = $this->assertRefused($this->delete($user->getId(), $user->getId() + self::NOT_THE_TARGET), $user);

        $this->assertSame('Έχει 1 παραγγελία — απενεργοποιήστε τον/την αντί να διαγραφεί', $message);
        $this->assertSame($user->getId(), (int) $this->em->getConnection()->fetchOne('SELECT user_id FROM orders WHERE id = ?', [$order->getId()]));
    }

    public function test_a_person_named_as_an_orders_employee_cannot_be_deleted(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Employee Person', $this->email());
        $order = $this->makeOrder(null, $user);

        $message = $this->assertRefused($this->delete($user->getId(), $user->getId() + self::NOT_THE_TARGET), $user);

        $this->assertSame('Έχει 1 παραγγελία — απενεργοποιήστε τον/την αντί να διαγραφεί', $message);
        $this->assertSame($user->getId(), (int) $this->em->getConnection()->fetchOne('SELECT employee_id FROM orders WHERE id = ?', [$order->getId()]));
    }

    public function test_a_person_with_a_device_token_cannot_be_deleted(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Phone Person', $this->email());
        $this->makeToken($user);

        $message = $this->assertRefused($this->delete($user->getId(), $user->getId() + self::NOT_THE_TARGET), $user);

        $this->assertSame('Έχει 1 συνδεδεμένη συσκευή — απενεργοποιήστε τον/την αντί να διαγραφεί', $message);
        $this->assertSame(1, $this->rowCount('api_tokens', $user->getId()));
    }

    public function test_the_refusal_names_every_non_zero_count_with_greek_plurals(): void
    {
        $session = 5_000_000;
        $role = StaffEntitiesTest::makeRole($this->em, $this->unique('shift'), 'Shift role');
        $slot = new DailyRoleSlot(new DateTime('2026-10-03'), $role);
        $this->em->persist($slot);

        // Two kinds: "A and B".
        $two = StaffEntitiesTest::makeUser($this->em, 'Two Kinds', $this->email());
        for ($i = 0; $i < 12; $i++) {
            $this->em->persist(new WorkShift($two, $slot, new DateTime(sprintf('2026-10-03 %02d:00', $i)), new DateTime('2026-10-04 00:00')));
        }
        $this->em->flush();
        for ($i = 0; $i < 3; $i++) {
            $this->makeOrder($two, null);
        }
        $this->assertSame(
            'Έχει 12 βάρδιες και 3 παραγγελίες — απενεργοποιήστε τον/την αντί να διαγραφεί',
            $this->assertRefused($this->delete($two->getId(), $session), $two)
        );

        // All four kinds: "A, B, C and D", singular and plural nouns in one sentence.
        $four = StaffEntitiesTest::makeUser($this->em, 'Four Kinds', $this->email());
        StaffEntitiesTest::makeScan($this->em, $four, '2026-10-01 09:00:00', '2026-10-01 17:00:00');
        $this->makeShift($four);
        $this->makeOrder($four, $four);   // both columns, one order
        $this->makeToken($four);
        $this->makeToken($four);
        $this->assertSame(
            'Έχει 1 καταγεγραμμένο ωράριο, 1 βάρδια, 1 παραγγελία και 2 συνδεδεμένες συσκευές — απενεργοποιήστε τον/την αντί να διαγραφεί',
            $this->assertRefused($this->delete($four->getId(), $session), $four)
        );

        // Three kinds, plural first, the zero kind skipped.
        $three = StaffEntitiesTest::makeUser($this->em, 'Three Kinds', $this->email());
        StaffEntitiesTest::makeScan($this->em, $three, '2026-10-01 09:00:00', '2026-10-01 17:00:00');
        StaffEntitiesTest::makeScan($this->em, $three, '2026-10-02 09:00:00', '2026-10-02 17:00:00');
        $this->makeOrder($three, null);
        $this->makeToken($three);
        $this->assertSame(
            'Έχει 2 καταγεγραμμένα ωράρια, 1 παραγγελία και 1 συνδεδεμένη συσκευή — απενεργοποιήστε τον/την αντί να διαγραφεί',
            $this->assertRefused($this->delete($three->getId(), $session), $three)
        );
    }

    public function test_an_order_naming_the_person_in_both_columns_counts_once(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Double Role', $this->email());
        $this->makeOrder($user, $user);

        $message = $this->assertRefused($this->delete($user->getId(), $user->getId() + self::NOT_THE_TARGET), $user);

        $this->assertStringContainsString('Έχει 1 παραγγελία —', $message);
    }

    public function test_you_cannot_delete_yourself(): void
    {
        // Nothing references this person and others exist, so only the self rule can be what refuses.
        $webmaster = $this->retireWebmasters();
        $me = StaffEntitiesTest::makeUser($this->em, 'Me Plain', $this->email());
        StaffEntitiesTest::makeUser($this->em, 'Other Owner', $this->email(), [$webmaster]);

        $message = $this->assertRefused($this->delete($me->getId(), $me->getId()), $me);

        $this->assertStringContainsString('δικό σας', $message);
        // Someone else's account is not covered by the self rule.
        $someone = StaffEntitiesTest::makeUser($this->em, 'Someone Else', $this->email());
        $this->assertSame(200, $this->delete($someone->getId(), $me->getId())->getStatusCode());
    }

    public function test_the_delete_rules_are_applied_in_order_self_then_last_webmaster_then_history(): void
    {
        $webmaster = $this->retireWebmasters();

        // Self AND history: the person is told about the self rule, not about their shift.
        $me = StaffEntitiesTest::makeUser($this->em, 'Me With Shift', $this->email());
        $this->makeShift($me);
        $message = $this->assertRefused($this->delete($me->getId(), $me->getId()), $me);
        $this->assertSame('Δεν μπορείτε να διαγράψετε τον δικό σας λογαριασμό', $message);

        // Last webmaster AND history (someone else is logged in): the webmaster rule wins over the history one.
        $last = StaffEntitiesTest::makeUser($this->em, 'Owner With Shift', $this->email(), [$webmaster]);
        $this->makeShift($last);
        $message = $this->assertRefused($this->delete($last->getId(), $last->getId() + self::NOT_THE_TARGET), $last);
        $this->assertSame('Το άτομο είναι ο τελευταίος ενεργός webmaster — δεν μπορεί να διαγραφεί', $message);

        // Self AND last webmaster: the self rule is first.
        $message = $this->assertRefused($this->delete($last->getId(), $last->getId()), $last);
        $this->assertSame('Δεν μπορείτε να διαγράψετε τον δικό σας λογαριασμό', $message);
    }

    public function test_the_last_webmaster_cannot_be_deleted(): void
    {
        $webmaster = $this->retireWebmasters();
        $last = StaffEntitiesTest::makeUser($this->em, 'Last Owner', $this->email(), [$webmaster]);
        $session = $last->getId() + self::NOT_THE_TARGET;

        $message = $this->assertRefused($this->delete($last->getId(), $session), $last);
        $this->assertStringContainsString('τελευταίος ενεργός webmaster', $message);
        $this->assertSame(1, $this->rowCount('user_roles', $last->getId()));

        // An inactive webmaster cannot sign in, so does not count as a second one...
        $inactive = StaffEntitiesTest::makeUser($this->em, 'Retired Owner', $this->email(), [$webmaster], false);
        $this->assertRefused($this->delete($last->getId(), $session), $last);
        // ...and may itself be deleted, since it is not the account that keeps the owner in.
        $inactiveId = $inactive->getId();
        $this->assertSame(200, $this->delete($inactiveId, $session)->getStatusCode());
        $this->assertFalse($this->exists($inactiveId));
    }

    public function test_with_a_second_active_webmaster_either_can_be_deleted(): void
    {
        $webmaster = $this->retireWebmasters();
        $first = StaffEntitiesTest::makeUser($this->em, 'First Owner', $this->email(), [$webmaster]);
        $second = StaffEntitiesTest::makeUser($this->em, 'Second Owner', $this->email(), [$webmaster]);
        $session = $first->getId() + self::NOT_THE_TARGET;

        $firstId = $first->getId();
        $this->assertSame(200, $this->delete($firstId, $session)->getStatusCode());
        $this->assertFalse($this->exists($firstId));
        // Now the second is the last one.
        $this->assertRefused($this->delete($second->getId(), $session), $second);
    }

    public function test_deleting_an_unknown_person_is_not_found(): void
    {
        foreach ([999999, 3000000000, 2147483647, 0] as $id) {
            $response = $this->delete($id);
            $this->assertSame(404, $response->getStatusCode(), (string) $id);
            $this->assertSame('not_found', $this->json($response)['error']['code']);
        }
    }
}
