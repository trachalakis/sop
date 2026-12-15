<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\PermissionRule;
use Domain\Entities\Role;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Domain\Repositories\UserPermissionsRepository;
use Middleware\Authorization;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\RecordingHandler;

/**
 * `Middleware\Authorization` after its rule was extracted into `Application\Services\PermissionRule`
 * (employee home, 2026-11-05): the middleware must answer exactly as it did while the loop was inline.
 *
 * Two independent holds. (1) Literal expectations: for each case the allow / 403 / 302 outcome is written out by
 * hand. (2) An oracle: `inlineRule()` below is the PRE-extraction loop, copied from the middleware as it stood at
 * 37da147, and every case of a path x role-set x row-set matrix must get the same verdict from it and from the
 * live middleware. A mutant that flips allow/deny, drops the owner bypass or the no-row default breaks (1);
 * a mutant that changes matching (anchors, the `/` escape, role intersection) breaks (2) on some cell.
 *
 * Pure unit: no database.
 */
final class AuthorizationParityTest extends TestCase
{
    private const ALLOW = 'allow';
    private const FORBIDDEN_JSON = 'forbidden-json';
    private const REDIRECT_LOGIN = 'redirect-login';

    /** The install's own rows, plus a decoy per kind of overlap. */
    private const ROWS = [
        ['/orders-app/*', ['employee', 'terminal']],
        ['/reservations-app/*', ['employee', 'terminal']],
        ['/users-app/*', ['employee']],
        ['shopping-lists-app', ['shopping_lists_manager']],
        ['admin/api/tables', ['supervisor']],
        ['/admin/tables', ['supervisor']],
        ['/admin/printers', []],
        ['/take-out/*', ['terminal']],
    ];

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function repo(array $rows): UserPermissionsRepository
    {
        $repo = $this->createMock(UserPermissionsRepository::class);
        $repo->method('findAll')->willReturn(array_map(function (array $p) {
            $perm = $this->createMock(UserPermission::class);
            $perm->method('getPath')->willReturn($p[0]);
            $perm->method('getAllowedRoles')->willReturn($p[1]);
            return $perm;
        }, $rows));
        return $repo;
    }

    private function user(array $roleNames): User
    {
        $roles = array_map(function (string $name) {
            $role = $this->createMock(Role::class);
            $role->method('getName')->willReturn($name);
            return $role;
        }, $roleNames);
        $user = $this->createMock(User::class);
        $user->method('getRoles')->willReturn($roles);
        return $user;
    }

    /** The middleware's verdict as a word, and whether the handler ran. */
    private function verdict(array $rows, array $roleNames, string $method, string $path): string
    {
        $_SESSION['user'] = $this->user($roleNames);
        $handler = new RecordingHandler();
        $response = (new Authorization($this->repo($rows)))
            ->process((new ServerRequestFactory())->createServerRequest($method, $path), $handler);

        if ($handler->called) {
            $this->assertSame(200, $response->getStatusCode(), 'an allowed request reaches the handler untouched');
            return self::ALLOW;
        }
        if ($response->getStatusCode() === 403) {
            $this->assertSame('forbidden', json_decode((string) $response->getBody(), true)['error']['code']);
            return self::FORBIDDEN_JSON;
        }
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
        return self::REDIRECT_LOGIN;
    }

    /** The loop exactly as it stood inline in Authorization::process() before the extraction. */
    private function inlineRule(array $rows, array $userRoleNames, string $requestPath): bool
    {
        // The one deliberate change since the extraction (2026-12-15): `manager` bypasses exactly as `owner` does.
        if (in_array('owner', $userRoleNames) || in_array('manager', $userRoleNames)) {
            return true;
        }
        foreach ($rows as $row) {
            $path = str_replace('/', '\/', $row[0]);
            $path = sprintf("/%s/", $path);
            if (preg_match($path, $requestPath)) {
                if (count(array_intersect($row[1], $userRoleNames)) > 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<string, array{0: list<string>, 1: string, 2: string}> roles, path, expected */
    public static function literalCases(): array
    {
        $page = self::REDIRECT_LOGIN;
        $api = self::FORBIDDEN_JSON;
        return [
            'employee opens the orders app' => [['employee'], '/orders-app/', self::ALLOW],
            'the unanchored tail: a page under a granted prefix' => [['employee'], '/orders-app/anything/deep', self::ALLOW],
            'the star is a regex quantifier, so the bare path matches too' => [['employee'], '/orders-app', self::ALLOW],
            'a row that names another role does not grant this one (take-out is terminal-only)' => [['employee'], '/take-out/', $page],
            'the role named on the row does get it' => [['terminal'], '/take-out/', self::ALLOW],
            'a path no row matches is denied to a non-owner' => [['employee'], '/admin/', $page],
            'an owner needs no row at all' => [['owner'], '/admin/', self::ALLOW],
            'an owner among other roles still bypasses' => [['waiter', 'owner'], '/no/row/at/all', self::ALLOW],
            'a manager needs no row at all' => [['manager'], '/admin/', self::ALLOW],
            'a manager among other roles still bypasses' => [['waiter', 'manager'], '/no/row/at/all', self::ALLOW],
            'no roles: denied even where a row exists' => [[], '/orders-app/', $page],
            'a roleless row grants nobody' => [['employee', 'supervisor'], '/admin/printers', $page],
            'the row matches as a prefix of a longer path (unanchored)' => [['supervisor'], '/admin/tables/7', self::ALLOW],
            'the row matches inside the path (unanchored at the front)' => [['supervisor'], '/x/admin/tables', self::ALLOW],
            'an API path with no grant answers JSON 403' => [['employee'], '/admin/api/tables/3', $api],
            'an API path with the grant is allowed' => [['supervisor'], '/admin/api/tables/3', self::ALLOW],
            'the users-app API is an API namespace: JSON 403 without a grant' => [['waiter'], '/users-app/api/home', $api],
            'the users-app API with the wildcard row is allowed' => [['employee'], '/users-app/api/home', self::ALLOW],
            'an API path nobody matched, owner excepted' => [['supervisor'], '/admin/api/unknown', $api],
            'a page path with no grant is the login redirect, not a 403' => [['waiter'], '/admin/tables', $page],
        ];
    }

    #[DataProvider('literalCases')]
    public function test_the_middleware_answers_as_it_always_did(array $roles, string $path, string $expected): void
    {
        $this->assertSame($expected, $this->verdict(self::ROWS, $roles, 'GET', $path));
    }

    public function test_every_cell_of_the_matrix_matches_the_pre_extraction_loop(): void
    {
        $roleSets = [[], ['employee'], ['terminal'], ['supervisor'], ['shopping_lists_manager'], ['employee', 'shopping_lists_manager'], ['owner'], ['manager'], ['waiter', 'stranger']];
        $paths = [
            '/orders-app/', '/orders-app', '/orders-app/x', '/reservations-app/', '/take-out/', '/users-app/hours', '/users-app/api/home',
            '/shopping-lists-app', '/shopping-lists-app/save', '/admin/', '/admin/tables', '/admin/tables/2', '/admin/api/tables', '/admin/api/tables/9',
            '/admin/printers', '/admin/api/printers', '/', '/login', '/print-jobs/create',
        ];
        $rowSets = ['the install-like rows' => self::ROWS, 'no rows' => [], 'one roleless row' => [['/orders-app/*', []]]];

        $checked = 0;
        $allowed = 0;
        foreach ($rowSets as $label => $rows) {
            foreach ($roleSets as $roles) {
                foreach ($paths as $path) {
                    $expect = $this->inlineRule($rows, $roles, $path) ? self::ALLOW : null;
                    $got = $this->verdict($rows, $roles, 'GET', $path);
                    $cell = $label . ' / ' . json_encode($roles) . ' / ' . $path;
                    if ($expect === self::ALLOW) {
                        $this->assertSame(self::ALLOW, $got, $cell);
                        $allowed++;
                    } else {
                        $this->assertNotSame(self::ALLOW, $got, $cell);
                    }
                    $checked++;
                }
            }
        }

        $this->assertSame(3 * 9 * 19, $checked);
        // A matrix whose answers were all one word would pin nothing.
        $this->assertGreaterThan(20, $allowed);
        $this->assertLessThan($checked - 20, $allowed);
    }

    public function test_the_denial_shape_follows_the_namespace_not_the_verb(): void
    {
        $this->assertSame(self::FORBIDDEN_JSON, $this->verdict(self::ROWS, ['employee'], 'POST', '/admin/api/tables'));
        $this->assertSame(self::REDIRECT_LOGIN, $this->verdict(self::ROWS, ['employee'], 'POST', '/admin/tables'));
    }

    public function test_an_anonymous_request_never_reaches_the_rule(): void
    {
        $repo = $this->createMock(UserPermissionsRepository::class);
        $repo->expects($this->never())->method('findAll');
        $handler = new RecordingHandler();
        $response = (new Authorization($repo))->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);
        $this->assertFalse($handler->called);
        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_a_owner_does_not_even_read_the_rows(): void
    {
        $_SESSION['user'] = $this->user(['owner']);
        $repo = $this->createMock(UserPermissionsRepository::class);
        $repo->expects($this->never())->method('findAll');
        $handler = new RecordingHandler();
        (new Authorization($repo))->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/'), $handler);
        $this->assertTrue($handler->called);
    }

    // ---- the service itself -------------------------------------------------------------------------------

    public function test_roles_allowed_on_unions_every_matching_row_and_ignores_the_rest(): void
    {
        $rule = new PermissionRule($this->repo([]));
        $rows = $this->repo(self::ROWS)->findAll();

        $this->assertSame(['employee', 'terminal'], $rule->rolesAllowedOn('/orders-app/', $rows));
        $this->assertSame(['terminal'], $rule->rolesAllowedOn('/take-out/', $rows));
        $this->assertSame([], $rule->rolesAllowedOn('/admin/', $rows), 'no row matches');
        $this->assertSame([], $rule->rolesAllowedOn('/admin/printers', $rows), 'a roleless row contributes nothing');
        // two rows match one path: '/users-app/*' and a more specific one
        $two = $this->repo([['/users-app/*', ['employee']], ['/users-app/hours', ['terminal', 'employee']]])->findAll();
        $this->assertSame(['employee', 'terminal'], $rule->rolesAllowedOn('/users-app/hours', $two));
    }

    public function test_user_may_open_and_openable_agree(): void
    {
        $rule = new PermissionRule($this->repo(self::ROWS));
        $paths = ['orders' => '/orders-app/', 'takeaway' => '/take-out/', 'office' => '/admin/'];

        $employee = $this->user(['employee']);
        $this->assertTrue($rule->userMayOpen($employee, '/orders-app/'));
        $this->assertFalse($rule->userMayOpen($employee, '/take-out/'));
        $this->assertSame(['orders' => '/orders-app/'], $rule->openable($employee, $paths));

        $owner = $this->user(['owner']);
        $this->assertTrue($rule->userMayOpen($owner, '/never/granted'));
        $this->assertSame($paths, $rule->openable($owner, $paths));
        $manager = $this->user(['manager']);
        $this->assertTrue($rule->userMayOpen($manager, '/never/granted'));
        $this->assertSame($paths, $rule->openable($manager, $paths));
    }
}
