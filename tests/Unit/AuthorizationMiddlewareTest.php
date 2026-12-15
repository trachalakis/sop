<?php

declare(strict_types=1);

namespace Tests\Unit;

use Domain\Entities\Role;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Domain\Repositories\UserPermissionsRepository;
use Middleware\Authorization;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\RecordingHandler;

final class AuthorizationMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function middleware(array $permissions): Authorization
    {
        $repo = $this->createMock(UserPermissionsRepository::class);
        $repo->method('findAll')->willReturn(array_map(function (array $p) {
            $perm = $this->createMock(UserPermission::class);
            $perm->method('getPath')->willReturn($p[0]);
            $perm->method('getAllowedRoles')->willReturn($p[1]);
            return $perm;
        }, $permissions));
        return new Authorization($repo);
    }

    private function login(array $roleNames): void
    {
        $roles = array_map(function (string $name) {
            $role = $this->createMock(Role::class);
            $role->method('getName')->willReturn($name);
            return $role;
        }, $roleNames);
        $user = $this->createMock(User::class);
        $user->method('getRoles')->willReturn($roles);
        $_SESSION['user'] = $user;
    }

    public function test_denied_page_request_redirects_without_running_handler(): void
    {
        $this->login(['waiter']);
        $handler = new RecordingHandler();
        $response = $this->middleware([['admin/tables', ['supervisor']]])
            ->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/tables'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(302, $response->getStatusCode());
    }

    public function test_denied_api_request_gets_403_json(): void
    {
        $this->login(['waiter']);
        $handler = new RecordingHandler();
        $response = $this->middleware([['admin/api/tables', ['supervisor']]])
            ->process((new ServerRequestFactory())->createServerRequest('PUT', '/admin/api/tables/3'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('forbidden', json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_allowed_role_and_owner_run_handler(): void
    {
        $this->login(['supervisor']);
        $handler = new RecordingHandler();
        $this->middleware([['admin/api/tables', ['supervisor']]])
            ->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);
        $this->assertTrue($handler->called);

        $this->login(['owner']);
        $handler = new RecordingHandler();
        $this->middleware([])->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);
        $this->assertTrue($handler->called);
    }

    public function test_anonymous_request_is_denied_without_running_handler(): void
    {
        $handler = new RecordingHandler();
        $response = $this->middleware([])->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);
        $this->assertFalse($handler->called);
        $this->assertSame(401, $response->getStatusCode());
    }
}
