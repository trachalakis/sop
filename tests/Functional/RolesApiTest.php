<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Roles\CreateRole;
use Application\Actions\Admin\Api\Roles\DeleteRole;
use Application\Actions\Admin\Api\Roles\UpdateRole;
use Application\Actions\Admin\Api\Staff\ListStaff;
use DateTime;
use Domain\Entities\DailyRoleSlot;
use Domain\Entities\Role;
use Domain\Entities\UserPermission;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\ApiTestCase;

final class RolesApiTest extends ApiTestCase
{
    /** A valid, unique role name (roles.name is unique and the live database already holds thirteen). */
    private function slug(string $prefix = 't'): string
    {
        return $prefix . '_' . bin2hex(random_bytes(4));
    }

    private function email(): string
    {
        return 'roles-' . bin2hex(random_bytes(4)) . '@example.test';
    }

    private function create(?array $body): ResponseInterface
    {
        return $this->call(CreateRole::class, 'POST', '/admin/api/roles', $body);
    }

    /** @param int|string $id */
    private function update($id, ?array $body): ResponseInterface
    {
        return $this->call(UpdateRole::class, 'PUT', '/admin/api/roles/' . $id, $body, ['id' => (string) $id]);
    }

    /** @param int|string $id */
    private function delete($id): ResponseInterface
    {
        return $this->call(DeleteRole::class, 'DELETE', '/admin/api/roles/' . $id, null, ['id' => (string) $id]);
    }

    private function listPayload(): array
    {
        return $this->json($this->call(ListStaff::class, 'GET', '/admin/api/staff'));
    }

    /** Every table a role action could touch, read straight from the database. */
    private function snapshot(): array
    {
        $conn = $this->em->getConnection();
        return [
            'roles' => $conn->fetchAllAssociative('SELECT * FROM roles ORDER BY id'),
            'permissions' => $conn->fetchAllAssociative('SELECT * FROM user_permissions ORDER BY id'),
            'slots' => $conn->fetchAllAssociative('SELECT * FROM daily_role_slots ORDER BY id'),
            'userRoles' => $conn->fetchAllAssociative('SELECT * FROM user_roles ORDER BY user_id, role_id'),
        ];
    }

    private function realRole(string $name): Role
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => $name]);
        $this->assertNotNull($role, "the live database is expected to hold the role $name");
        return $role;
    }

    private function permissionNaming(string ...$roleNames): UserPermission
    {
        $permission = new UserPermission();
        $permission->setPath('/zz-roles-test/' . bin2hex(random_bytes(4)));
        $permission->setAllowedRoles(['webmaster', ...$roleNames]);
        $this->em->persist($permission);
        $this->em->flush();
        return $permission;
    }

    public function test_create_requires_a_name_and_a_label(): void
    {
        $before = $this->snapshot();

        $response = $this->create([]);

        $this->assertSame(422, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('validation', $error['code']);
        $this->assertSame(['name', 'label'], array_keys($error['fields']));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_create_answers_201_with_the_role_and_the_sorted_list(): void
    {
        $name = $this->slug('prep');

        $response = $this->create(['name' => $name, 'label' => '  Προετοιμασία  ', 'minimumManHours' => 12.5]);

        $this->assertSame(201, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame(['role', 'roles'], array_keys($body));
        $this->assertSame(['id', 'name', 'label', 'minimumManHours', 'peopleCount', 'reserved'], array_keys($body['role']));
        $this->assertSame([$name, 'Προετοιμασία', 12.5, 0, false], [
            $body['role']['name'], $body['role']['label'], $body['role']['minimumManHours'],
            $body['role']['peopleCount'], $body['role']['reserved'],
        ]);
        $this->assertContains($body['role'], $body['roles']);
        // The list is the one ListStaff answers, in the same order.
        $this->assertSame($this->listPayload()['roles'], $body['roles']);
        $this->assertSame($name, $this->realRole($name)->getName());
    }

    public function test_the_hours_are_optional_on_create(): void
    {
        $response = $this->create(['name' => $this->slug(), 'label' => 'No target']);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertNull($this->json($response)['role']['minimumManHours']);
    }

    public function test_the_name_must_be_a_slug(): void
    {
        $before = $this->snapshot();
        // A trailing newline is the classic `$` hole; a lone letter is under the 2-character minimum.
        $bad = ['Bar Manager', '1bar', 'bar-manager', 'Bar', '_bar', 'a', "bar\n", ' bar', 'bar ', 'μπαρ', str_repeat('a', 42), 5, null, ['bar'], true];
        foreach ($bad as $name) {
            $response = $this->create(['name' => $name, 'label' => 'Bar']);
            $this->assertSame(422, $response->getStatusCode(), 'name ' . json_encode($name));
            $this->assertSame(['name'], array_keys($this->json($response)['error']['fields']), 'name ' . json_encode($name));
        }
        $this->assertSame($before, $this->snapshot());

        $this->assertSame(201, $this->create(['name' => $this->slug('bar_manager'), 'label' => 'Bar'])->getStatusCode());
        $this->assertSame(201, $this->create(['name' => 'q' . bin2hex(random_bytes(1)) . str_repeat('z', 38), 'label' => 'Longest'])->getStatusCode(), '41 characters is the longest');
        $this->assertSame(201, $this->create(['name' => 'z' . bin2hex(random_bytes(1))[0], 'label' => 'Shortest'])->getStatusCode(), '2 characters is the shortest');
    }

    public function test_the_label_is_one_to_eighty_characters(): void
    {
        $before = $this->snapshot();
        foreach (['', '   ', str_repeat('ά', 81), 5, null, ['x']] as $label) {
            $response = $this->create(['name' => $this->slug(), 'label' => $label]);
            $this->assertSame(422, $response->getStatusCode(), 'label ' . json_encode($label));
            $this->assertSame(['label'], array_keys($this->json($response)['error']['fields']));
        }
        $this->assertSame($before, $this->snapshot());

        $response = $this->create(['name' => $this->slug(), 'label' => str_repeat('ά', 80)]);
        $this->assertSame(201, $response->getStatusCode(), '80 characters is the longest');
    }

    public function test_a_duplicate_name_is_a_field_error(): void
    {
        $existing = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Existing');
        $other = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Other');
        $before = $this->snapshot();

        $create = $this->create(['name' => $existing->getName(), 'label' => 'Again']);
        $this->assertSame(422, $create->getStatusCode());
        $this->assertSame(['name'], array_keys($this->json($create)['error']['fields']));

        $rename = $this->update($other->getId(), ['name' => $existing->getName()]);
        $this->assertSame(422, $rename->getStatusCode());
        $this->assertSame(['name'], array_keys($this->json($rename)['error']['fields']));

        // A real, live name counts too.
        $this->assertSame(422, $this->create(['name' => 'bar_manager', 'label' => 'Again'])->getStatusCode());
        $this->assertSame($before, $this->snapshot());

        // Resending a role's own name is not a duplicate.
        $this->assertSame(200, $this->update($existing->getId(), ['name' => $existing->getName()])->getStatusCode());
    }

    public function test_minimum_man_hours_accepts_null_and_a_number_in_range(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Hours', 8.0);
        $before = $this->snapshot();

        foreach ([1001, -1, -0.5, 1000.5, '5', true, [], 'null'] as $bad) {
            $response = $this->update($role->getId(), ['minimumManHours' => $bad]);
            $this->assertSame(422, $response->getStatusCode(), 'hours ' . json_encode($bad));
            $this->assertSame(['minimumManHours'], array_keys($this->json($response)['error']['fields']));
        }
        $this->assertSame($before, $this->snapshot());

        $zero = $this->update($role->getId(), ['minimumManHours' => 0]);
        $this->assertSame([200, 0], [$zero->getStatusCode(), $this->json($zero)['role']['minimumManHours']]);
        $top = $this->update($role->getId(), ['minimumManHours' => 1000]);
        $this->assertSame([200, 1000], [$top->getStatusCode(), $this->json($top)['role']['minimumManHours']]);
        $cleared = $this->update($role->getId(), ['minimumManHours' => null]);
        $this->assertSame(200, $cleared->getStatusCode());
        $this->assertNull($this->json($cleared)['role']['minimumManHours']);
        $this->em->clear();
        $this->assertNull($this->em->find(Role::class, $role->getId())->getMinimumManHours());

        // Absent on update means unchanged.
        $this->update($role->getId(), ['minimumManHours' => 6.5]);
        $this->update($role->getId(), ['label' => 'Renamed label']);
        $this->em->clear();
        $this->assertSame(6.5, $this->em->find(Role::class, $role->getId())->getMinimumManHours());

        $null = $this->create(['name' => $this->slug(), 'label' => 'Null on create', 'minimumManHours' => null]);
        $this->assertNull($this->json($null)['role']['minimumManHours']);
    }

    public function test_update_changes_only_the_keys_it_carries_and_answers_the_role_and_list(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Before', 4.0);
        $holder = StaffEntitiesTest::makeUser($this->em, 'Role Holder', $this->email(), [$role], false);
        $newName = $this->slug('after');

        $response = $this->update($role->getId(), ['name' => $newName, 'label' => ' After ']);

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame(['role', 'roles'], array_keys($body));
        $this->assertSame([$role->getId(), $newName, 'After', 4, 1, false], [
            $body['role']['id'], $body['role']['name'], $body['role']['label'], $body['role']['minimumManHours'],
            $body['role']['peopleCount'], $body['role']['reserved'],
        ]);
        $this->assertSame($this->listPayload()['roles'], $body['roles']);
        $this->em->clear();
        $stored = $this->em->find(Role::class, $role->getId());
        $this->assertSame([$newName, 'After', 4.0], [$stored->getName(), $stored->getLabel(), $stored->getMinimumManHours()]);
        $this->assertNotNull($holder->getId());

        $noop = $this->update($role->getId(), []);
        $this->assertSame(200, $noop->getStatusCode());
        $this->assertSame('After', $this->json($noop)['role']['label']);
    }

    public function test_a_body_that_is_not_json_is_a_bad_request(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Body');

        $this->assertSame(400, $this->create(null)->getStatusCode());
        $this->assertSame(400, $this->update($role->getId(), null)->getStatusCode());
    }

    public function test_a_reserved_role_cannot_be_renamed_or_deleted(): void
    {
        foreach (Role::RESERVED_NAMES as $name) {
            $role = $this->realRole($name);
            $before = $this->snapshot();

            // 'x' is not even a slug; the role refuses any other name before the name is judged on its merits.
            foreach (['x', $this->slug('renamed'), 5, null] as $newName) {
                $rename = $this->update($role->getId(), ['name' => $newName]);
                $this->assertSame(409, $rename->getStatusCode(), "$name -> " . json_encode($newName));
                $this->assertSame('conflict', $this->json($rename)['error']['code']);
                $this->assertStringContainsString($name, $this->json($rename)['error']['message']);
            }
            $delete = $this->delete($role->getId());
            $this->assertSame(409, $delete->getStatusCode(), $name);
            $this->assertStringContainsString($name, $this->json($delete)['error']['message']);
            $this->assertSame($before, $this->snapshot(), $name);
        }
    }

    public function test_a_reserved_role_is_refused_even_when_nothing_uses_it(): void
    {
        $conn = $this->em->getConnection();
        foreach (Role::RESERVED_NAMES as $name) {
            $id = $this->realRole($name)->getId();
            // Clear every blocker inside the test's transaction, so the reserved name is the only reason left.
            $conn->executeStatement('DELETE FROM user_roles WHERE role_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM daily_role_slots WHERE role_id = ?', [$id]);
            $conn->executeStatement(
                "UPDATE user_permissions SET allowed_roles = array_to_string(array_remove(string_to_array(allowed_roles, ','), ?), ',')",
                [$name]
            );
            $this->em->clear();
            $this->assertSame(['people' => 0, 'slots' => 0, 'permissions' => 0], $this->container
                ->get(\Application\Actions\Admin\Api\Staff\StaffApiSupport::class)->roleBlockers($this->realRole($name)), $name);
            $before = $this->snapshot();

            $delete = $this->delete($id);
            $this->assertSame(409, $delete->getStatusCode(), $name);
            $this->assertStringContainsString('από την ίδια την εφαρμογή', $this->json($delete)['error']['message'], $name);
            $rename = $this->update($id, ['name' => $this->slug('free')]);
            $this->assertSame(409, $rename->getStatusCode(), $name);
            $this->assertStringContainsString('από την ίδια την εφαρμογή', $this->json($rename)['error']['message'], $name);
            $this->assertSame($before, $this->snapshot(), $name);
        }
    }

    public function test_shopping_lists_manager_is_protected_because_a_template_names_it(): void
    {
        // users_app/homepage.twig shows its "Ψώνια" link with hasRole('shopping_lists_manager'). The in-use guard is
        // no protection: clearing the role's permission rows from the matrix (see PermissionsApiTest) releases it.
        $conn = $this->em->getConnection();
        $role = $this->realRole('shopping_lists_manager');
        $id = $role->getId();
        $conn->executeStatement('DELETE FROM user_roles WHERE role_id = ?', [$id]);
        $conn->executeStatement('DELETE FROM daily_role_slots WHERE role_id = ?', [$id]);
        $conn->executeStatement(
            "UPDATE user_permissions SET allowed_roles = array_to_string(array_remove(string_to_array(allowed_roles, ','), ?), ',')",
            ['shopping_lists_manager']
        );
        $this->em->clear();
        $this->assertSame(['people' => 0, 'slots' => 0, 'permissions' => 0], $this->container
            ->get(\Application\Actions\Admin\Api\Staff\StaffApiSupport::class)->roleBlockers($this->realRole('shopping_lists_manager')));
        $before = $this->snapshot();

        $delete = $this->delete($id);
        $this->assertSame(409, $delete->getStatusCode());
        $this->assertStringContainsString('από την ίδια την εφαρμογή', $this->json($delete)['error']['message']);
        $rename = $this->update($id, ['name' => $this->slug('free')]);
        $this->assertSame(409, $rename->getStatusCode());
        $this->assertStringContainsString('από την ίδια την εφαρμογή', $this->json($rename)['error']['message']);
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue($this->realRole('shopping_lists_manager')->isReserved());
    }

    public function test_a_reserved_role_keeps_its_label_and_hours_editable(): void
    {
        $waiter = $this->realRole('waiter');

        $label = $this->update($waiter->getId(), ['label' => 'Σερβιτόρος']);
        $this->assertSame(200, $label->getStatusCode());
        $this->assertSame(['waiter', 'Σερβιτόρος', true], [
            $this->json($label)['role']['name'], $this->json($label)['role']['label'], $this->json($label)['role']['reserved'],
        ]);

        $hours = $this->update($waiter->getId(), ['minimumManHours' => 16.5]);
        $this->assertSame([200, 16.5], [$hours->getStatusCode(), $this->json($hours)['role']['minimumManHours']]);
        $cleared = $this->update($waiter->getId(), ['minimumManHours' => null]);
        $this->assertSame(200, $cleared->getStatusCode());

        // Resending the unchanged name alongside is not a rename.
        $same = $this->update($waiter->getId(), ['name' => 'waiter', 'label' => 'Waiter']);
        $this->assertSame(200, $same->getStatusCode());
        $this->em->clear();
        $this->assertSame(['waiter', 'Waiter'], [$this->realRole('waiter')->getName(), $this->realRole('waiter')->getLabel()]);
    }

    public function test_a_role_with_people_cannot_be_deleted(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Held');
        StaffEntitiesTest::makeUser($this->em, 'Active Holder', $this->email(), [$role]);
        StaffEntitiesTest::makeUser($this->em, 'Former Holder', $this->email(), [$role], false);
        $before = $this->snapshot();

        $response = $this->delete($role->getId());

        $this->assertSame(409, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('conflict', $error['code']);
        // Both people count, the inactive one included, and the sentence says so.
        $this->assertStringContainsString('2 άτομα', $error['message']);
        $this->assertStringContainsString('ανενεργά', $error['message']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_role_held_only_by_an_inactive_person_still_cannot_be_deleted(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Former only');
        StaffEntitiesTest::makeUser($this->em, 'Former Holder', $this->email(), [$role], false);
        $before = $this->snapshot();

        $response = $this->delete($role->getId());

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('1 άτομο', $this->json($response)['error']['message']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_role_with_a_daily_slot_cannot_be_deleted(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Scheduled');
        $this->em->persist(new DailyRoleSlot(new DateTime('2030-03-01'), $role));
        $this->em->persist(new DailyRoleSlot(new DateTime('2030-03-02'), $role));
        $this->em->flush();
        $before = $this->snapshot();

        $response = $this->delete($role->getId());

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('2 ημερήσιες θέσεις', $this->json($response)['error']['message']);
        $this->assertSame($before, $this->snapshot());
        $this->assertCount(2, $this->em->getRepository(DailyRoleSlot::class)->findBy(['role' => $role]));
    }

    public function test_a_role_named_in_a_permission_cannot_be_deleted(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Permitted');
        $this->permissionNaming($role->getName());
        $before = $this->snapshot();

        $response = $this->delete($role->getId());

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('1 δικαίωμα πρόσβασης', $this->json($response)['error']['message']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_every_blocker_is_named_in_one_sentence(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Everything');
        StaffEntitiesTest::makeUser($this->em, 'Holder', $this->email(), [$role]);
        $this->em->persist(new DailyRoleSlot(new DateTime('2030-04-01'), $role));
        $this->em->flush();
        $this->permissionNaming($role->getName());
        $this->permissionNaming($role->getName());

        $message = $this->json($this->delete($role->getId()))['error']['message'];

        $this->assertStringContainsString('1 άτομο', $message);
        $this->assertStringContainsString('1 ημερήσια θέση', $message);
        $this->assertStringContainsString('2 δικαιώματα πρόσβασης', $message);
    }

    public function test_a_role_named_in_a_permission_cannot_be_renamed(): void
    {
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Named');
        $this->permissionNaming($role->getName());
        $before = $this->snapshot();

        $response = $this->update($role->getId(), ['name' => $this->slug('moved')]);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('1 δικαίωμα πρόσβασης', $this->json($response)['error']['message']);
        $this->assertSame($before, $this->snapshot());

        // The label and the hours are not what permissions are keyed on.
        $this->assertSame(200, $this->update($role->getId(), ['label' => 'Still editable', 'minimumManHours' => 3])->getStatusCode());
        $this->assertSame(200, $this->update($role->getId(), ['name' => $role->getName()])->getStatusCode());
    }

    public function test_an_unused_role_is_deleted_and_the_payload_comes_back(): void
    {
        $keep = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Keep');
        $role = StaffEntitiesTest::makeRole($this->em, $this->slug(), 'Unused');
        $id = $role->getId();
        $before = $this->snapshot();

        $response = $this->delete($id);

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame(['roles', 'permissions'], array_keys($body));
        $this->assertNotContains($id, array_column($body['roles'], 'id'));
        $this->assertContains($keep->getId(), array_column($body['roles'], 'id'));
        $this->assertCount(count($before['roles']) - 1, $body['roles']);
        $this->assertSame($this->listPayload()['roles'], $body['roles']);
        $this->assertSame($this->listPayload()['permissions'], $body['permissions']);
        $this->assertCount(count($before['permissions']), $body['permissions']);
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM roles WHERE id = ?', [$id]));
        $this->assertSame($before['permissions'], $this->snapshot()['permissions']);
    }

    public function test_an_out_of_range_role_id_is_not_found(): void
    {
        $before = $this->snapshot();

        foreach (['999999', '3000000000', '0', '99999999999999999999'] as $id) {
            $update = $this->update($id, ['label' => 'Nobody']);
            $this->assertSame(404, $update->getStatusCode(), "PUT $id");
            $this->assertSame('not_found', $this->json($update)['error']['code']);
            $this->assertSame(404, $this->delete($id)->getStatusCode(), "DELETE $id");
        }
        $this->assertSame($before, $this->snapshot());
    }
}
