<?php

declare(strict_types=1);

namespace Application\Services;

use Domain\Entities\Role;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Domain\Repositories\UserPermissionsRepository;

/**
 * The one rule that says which roles may reach a path, lifted verbatim out of `Middleware\Authorization` so the
 * middleware and anything that has to ask the same question (the employee home's launcher) cannot hold two copies.
 *
 * The rule is deliberately the middleware's, quirks included: a stored path is a REGEX with its `/` escaped and
 * NO anchors (`/orders-app/*` is the pattern `\/orders-app\/*`, which also matches `/orders-app`; `/admin/printers`
 * also matches `/admin/printers/7`), matched against the request path exactly as the router receives it. A path no
 * row matches is reachable by nobody but an `owner` or a `manager` (`Role::ALL_ACCESS`), who bypass every row.
 *
 * `migrations/lib/permission_roles.php` is the migration-only copy (a migration has no autoloader); the
 * `PermissionRolesRuleTest` holds the two together.
 */
final class PermissionRule
{
    public const OWNER = Role::OWNER;

    public function __construct(private UserPermissionsRepository $permissions)
    {
    }

    /**
     * The roles any matching row allows, in row order, with repeats removed.
     *
     * @param iterable<UserPermission> $permissionRows
     * @return list<string>
     */
    public function rolesAllowedOn(string $path, iterable $permissionRows): array
    {
        $roles = [];
        foreach ($permissionRows as $permission) {
            $pattern = str_replace('/', '\/', $permission->getPath());
            $pattern = sprintf("/%s/", $pattern);
            if (preg_match($pattern, $path)) {
                foreach ($permission->getAllowedRoles() as $role) {
                    $roles[$role] = $role;
                }
            }
        }

        return array_values($roles);
    }

    /** Whether the user's roles reach the path: an owner or a manager always, anybody else only through a matching row. */
    public function userMayOpen(User $user, string $path): bool
    {
        return $this->openable($user, [$path]) !== [];
    }

    /**
     * Which of the paths the user may open, keys kept: userMayOpen() for many paths over ONE read of the rows.
     *
     * @param array<array-key, string> $paths
     * @return array<array-key, string>
     */
    public function openable(User $user, array $paths): array
    {
        $userRoleNames = array_map(fn($r) => $r->getName(), $user->getRoles());

        if (array_intersect(Role::ALL_ACCESS, $userRoleNames) !== []) {
            return $paths;
        }

        $rows = $this->permissions->findAll();

        return array_filter($paths, function (string $path) use ($rows, $userRoleNames): bool {
            return count(array_intersect($this->rolesAllowedOn($path, $rows), $userRoleNames)) > 0;
        });
    }
}
