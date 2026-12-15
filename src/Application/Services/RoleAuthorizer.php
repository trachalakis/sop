<?php

declare(strict_types=1);

namespace Application\Services;

use Domain\Entities\User;

final class RoleAuthorizer
{
    public const ORDERS_ROLES = ['terminal', 'owner', 'manager'];

    public function hasAnyRole(User $user, array $roleNames): bool
    {
        if (!$user->getIsActive()) {
            return false;
        }

        foreach ($user->getRoles() as $role) {
            if (in_array($role->getName(), $roleNames, true)) {
                return true;
            }
        }

        return false;
    }
}
