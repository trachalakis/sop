<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\RoleAuthorizer;
use Domain\Entities\Role;
use Domain\Entities\User;
use PHPUnit\Framework\TestCase;

final class RoleAuthorizerTest extends TestCase
{
    private function userWithRoles(bool $active, array $roleNames): User
    {
        $roles = array_map(function (string $name) {
            $role = $this->createMock(Role::class);
            $role->method('getName')->willReturn($name);
            return $role;
        }, $roleNames);

        $user = $this->createMock(User::class);
        $user->method('getIsActive')->willReturn($active);
        $user->method('getRoles')->willReturn($roles);

        return $user;
    }

    public function test_active_user_with_matching_role_is_authorized(): void
    {
        $authorizer = new RoleAuthorizer();
        $user = $this->userWithRoles(true, ['terminal']);

        $this->assertTrue($authorizer->hasAnyRole($user, RoleAuthorizer::ORDERS_ROLES));
    }

    public function test_inactive_user_is_not_authorized(): void
    {
        $authorizer = new RoleAuthorizer();
        $user = $this->userWithRoles(false, ['terminal']);

        $this->assertFalse($authorizer->hasAnyRole($user, RoleAuthorizer::ORDERS_ROLES));
    }

    public function test_user_without_matching_role_is_not_authorized(): void
    {
        $authorizer = new RoleAuthorizer();
        $user = $this->userWithRoles(true, ['employee']);

        $this->assertFalse($authorizer->hasAnyRole($user, RoleAuthorizer::ORDERS_ROLES));
    }
}
