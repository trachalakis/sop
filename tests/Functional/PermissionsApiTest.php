<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Permissions\SetPermissionRoles;
use Application\Actions\Admin\Api\Roles\DeleteRole;
use Application\Actions\Admin\Api\Staff\ListStaff;
use Domain\Entities\UserPermission;
use Domain\Repositories\UserPermissionsRepository;
use Middleware\Authorization;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\ApiTestCase;
use Tests\Support\RecordingHandler;

final class PermissionsApiTest extends ApiTestCase
{
    private const OWNER_REFUSAL = 'Ο ιδιοκτήτης έχει πρόσβαση πάντα';

    /** A valid, unique role name (roles.name is unique and the live database already holds thirteen). */
    private function slug(string $prefix = 't'): string
    {
        return $prefix . '_' . bin2hex(random_bytes(4));
    }

    /** A persisted role with a unique name; returns the name. */
    private function role(): string
    {
        $name = $this->slug('perm');
        StaffEntitiesTest::makeRole($this->em, $name, 'Δοκιμή');
        return $name;
    }

    /** A new permission row on a path no other row matches, allowing the given role names. */
    private function permission(array $roleNames): UserPermission
    {
        $permission = new UserPermission();
        $permission->setPath('/zz-perm-test/' . bin2hex(random_bytes(4)));
        $permission->setAllowedRoles($roleNames);
        $this->em->persist($permission);
        $this->em->flush();
        return $permission;
    }

    /**
     * @param int|string $id
     * @param mixed $body
     */
    private function put($id, $body): ResponseInterface
    {
        return $this->call(SetPermissionRoles::class, 'PUT', '/admin/api/permissions/' . $id, $body, ['id' => (string) $id]);
    }

    private function listPayload(): array
    {
        return $this->json($this->call(ListStaff::class, 'GET', '/admin/api/staff'));
    }

    /** Every permission row, read straight from the database. */
    private function snapshot(): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT * FROM user_permissions ORDER BY id');
    }

    private function storedRoles(UserPermission $permission): ?string
    {
        $stored = $this->em->getConnection()->fetchOne('SELECT allowed_roles FROM user_permissions WHERE id = ?', [$permission->getId()]);
        return $stored === false ? null : $stored;
    }

    private function assertRefused(ResponseInterface $response, string $field = 'roleNames'): array
    {
        $this->assertSame(422, $response->getStatusCode());
        $error = $this->json($response)['error'];
        $this->assertSame('validation', $error['code']);
        $this->assertSame([$field], array_keys($error['fields']));
        return $error;
    }

    public function test_setting_the_roles_of_a_path_replaces_them(): void
    {
        $first = $this->role();
        $second = $this->role();
        $permission = $this->permission(['employee', $first]);

        // Padding is trimmed before storage: no row may ever get a leading-space name again.
        $response = $this->put($permission->getId(), ['roleNames' => ["  $second", "$first  "]]);

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame(['permission'], array_keys($body));
        $this->assertSame(['id', 'path', 'group', 'label', 'description', 'roleNames'], array_keys($body['permission']));
        $this->assertSame($permission->getId(), $body['permission']['id']);
        $this->assertSame([$second, $first], $body['permission']['roleNames']);
        $this->assertSame("$second,$first", $this->storedRoles($permission));
    }

    public function test_the_same_role_sent_twice_is_stored_once(): void
    {
        $name = $this->role();
        $permission = $this->permission([]);

        $response = $this->put($permission->getId(), ['roleNames' => [$name, " $name"]]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([$name], $this->json($response)['permission']['roleNames']);
        $this->assertSame($name, $this->storedRoles($permission));
    }

    public function test_an_empty_list_denies_everyone_but_owner(): void
    {
        $name = $this->role();
        $permission = $this->permission([$name]);
        $path = $permission->getPath();
        $holder = StaffEntitiesTest::makeUser(
            $this->em,
            'Holder',
            'perm-' . bin2hex(random_bytes(4)) . '@example.test',
            [$this->em->getRepository(\Domain\Entities\Role::class)->findOneBy(['name' => $name])]
        );
        $owner = StaffEntitiesTest::makeUser(
            $this->em,
            'Boss',
            'perm-' . bin2hex(random_bytes(4)) . '@example.test',
            [$this->em->getRepository(\Domain\Entities\Role::class)->findOneBy(['name' => 'owner'])]
        );
        $middleware = new Authorization($this->container->get(UserPermissionsRepository::class));
        $reach = function (object $user) use ($middleware, $path): bool {
            $_SESSION['user'] = $user;
            $handler = new RecordingHandler();
            $middleware->process((new ServerRequestFactory())->createServerRequest('GET', $path), $handler);
            return $handler->called;
        };
        $this->assertTrue($reach($holder), 'before: the role grants access');

        $response = $this->put($permission->getId(), ['roleNames' => []]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->json($response)['permission']['roleNames']);
        // Read the row back from the database, not from the identity map, and let the real middleware judge it.
        $this->em->clear();
        $holder = $this->em->find(\Domain\Entities\User::class, $holder->getId());
        $owner = $this->em->find(\Domain\Entities\User::class, $owner->getId());
        $this->assertFalse($reach($holder), 'after: nobody but owner gets in');
        $this->assertTrue($reach($owner), 'owner bypasses every row');
        // The row stays, so the path stays visible on the page.
        $row = array_values(array_filter($this->listPayload()['permissions'], fn(array $p) => $p['path'] === $path));
        $this->assertCount(1, $row);
        $this->assertSame([], $row[0]['roleNames']);
    }

    public function test_a_row_with_no_roles_reads_back_as_an_empty_list_whether_null_or_blank(): void
    {
        $nulled = $this->permission(['employee']);
        $blank = $this->permission(['employee']);
        $conn = $this->em->getConnection();
        $conn->executeStatement('UPDATE user_permissions SET allowed_roles = NULL WHERE id = ?', [$nulled->getId()]);
        // A hand-written empty string: SimpleArrayType alone would read it as the one phantom name ''.
        $conn->executeStatement("UPDATE user_permissions SET allowed_roles = '' WHERE id = ?", [$blank->getId()]);
        $this->em->clear();

        $rows = [];
        foreach ($this->listPayload()['permissions'] as $row) {
            $rows[$row['id']] = $row['roleNames'];
        }

        $this->assertSame([], $rows[$nulled->getId()]);
        $this->assertSame([], $rows[$blank->getId()]);
    }

    public function test_a_role_cleared_from_the_matrix_can_then_be_deleted(): void
    {
        $name = $this->role();
        $permission = $this->permission([$name]);
        $role = $this->em->getRepository(\Domain\Entities\Role::class)->findOneBy(['name' => $name]);
        $delete = fn() => $this->call(DeleteRole::class, 'DELETE', '/admin/api/roles/' . $role->getId(), null, ['id' => (string) $role->getId()]);
        $this->assertSame(409, $delete()->getStatusCode(), 'a permission row names it');

        $this->assertSame(200, $this->put($permission->getId(), ['roleNames' => []])->getStatusCode());

        $response = $delete();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['roles', 'permissions'], array_keys($this->json($response)));
    }

    public function test_owner_and_manager_are_refused(): void
    {
        $name = $this->role();
        $permission = $this->permission([$name]);
        $before = $this->snapshot();

        foreach ([['owner'], [$name, 'owner'], [' owner '], ['owner', 'no_such_role_' . bin2hex(random_bytes(3))]] as $list) {
            $response = $this->put($permission->getId(), ['roleNames' => $list]);
            $error = $this->assertRefused($response);
            $this->assertSame(self::OWNER_REFUSAL, $error['message'], json_encode($list));
            $this->assertSame(self::OWNER_REFUSAL, $error['fields']['roleNames'], json_encode($list));
        }
        // The manager bypasses every row just the same, so its name is refused in a list too.
        foreach ([['manager'], [$name, 'manager'], [' manager ']] as $list) {
            $error = $this->assertRefused($this->put($permission->getId(), ['roleNames' => $list]));
            $this->assertSame('Ο διαχειριστής έχει πρόσβαση πάντα', $error['message'], json_encode($list));
            $this->assertSame('Ο διαχειριστής έχει πρόσβαση πάντα', $error['fields']['roleNames'], json_encode($list));
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_unknown_role_name_is_refused(): void
    {
        $name = $this->role();
        $permission = $this->permission([$name]);
        $before = $this->snapshot();

        // Names are exact: wrong case, a comma-joined pair, and a plain miss are all unknown roles.
        foreach ([['no_such_role_' . bin2hex(random_bytes(3))], [$name, 'ghost'], [strtoupper($name)], ["$name,$name"]] as $list) {
            $error = $this->assertRefused($this->put($permission->getId(), ['roleNames' => $list]));
            $this->assertStringContainsString($list[count($list) - 1], $error['fields']['roleNames'], json_encode($list));
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_stored_name_that_no_longer_exists_still_renders_and_is_not_silently_dropped(): void
    {
        $name = $this->role();
        $permission = $this->permission([$name, 'ghost_role']);

        $rows = array_column($this->listPayload()['permissions'], 'roleNames', 'id');
        $this->assertSame([$name, 'ghost_role'], $rows[$permission->getId()], 'the list shows the name');

        // The matrix has no column for the ghost, so the page sends it back with the others: that is kept.
        $response = $this->put($permission->getId(), ['roleNames' => [$name, 'ghost_role']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame("$name,ghost_role", $this->storedRoles($permission));

        // A ghost that this row does not already hold is a typo, not a keep.
        $before = $this->snapshot();
        $this->assertRefused($this->put($permission->getId(), ['roleNames' => [$name, 'ghost_role', 'other_ghost']]));
        $this->assertSame($before, $this->snapshot());

        // Dropping it takes it out, because the caller submitted the list that way.
        $response = $this->put($permission->getId(), ['roleNames' => [$name]]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([$name], $this->json($response)['permission']['roleNames']);
        $this->assertSame($name, $this->storedRoles($permission));
    }

    public function test_the_body_must_carry_roleNames(): void
    {
        $name = $this->role();
        $permission = $this->permission([$name]);
        $before = $this->snapshot();

        $bad = [
            'missing' => [],
            'another key only' => ['roles' => [$name]],
            'a bare string' => ['roleNames' => $name],
            'null' => ['roleNames' => null],
            'a number' => ['roleNames' => 5],
            'an object, not a list' => ['roleNames' => ['a' => $name]],
            'a number inside' => ['roleNames' => [$name, 5]],
            'null inside' => ['roleNames' => [null]],
            'a list inside' => ['roleNames' => [[$name]]],
            'a blank string' => ['roleNames' => ['   ']],
            'an empty string' => ['roleNames' => [$name, '']],
            'the string zero' => ['roleNames' => ['0']],
        ];
        foreach ($bad as $label => $body) {
            $this->assertRefused($this->put($permission->getId(), $body));
            $this->assertSame($before, $this->snapshot(), $label);
        }

        $response = $this->put($permission->getId(), null);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_out_of_range_permission_id_is_not_found(): void
    {
        $name = $this->role();
        $this->permission([$name]);
        $before = $this->snapshot();

        foreach (['999999', '3000000000', '0', '99999999999999999999'] as $id) {
            $response = $this->put($id, ['roleNames' => [$name]]);
            $this->assertSame(404, $response->getStatusCode(), $id);
            $this->assertSame('not_found', $this->json($response)['error']['code'], $id);
        }
        $this->assertSame($before, $this->snapshot());
    }
}
