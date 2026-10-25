<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Roles;

use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteRole
{
    public function __construct(private StaffApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $role = $this->support->roles()->find(RouteId::of($args));
        if ($role === null) {
            return JsonResponse::error($response, 404, 'not_found', RoleGuards::NOT_FOUND);
        }
        $refusal = RoleGuards::refuseOnDelete($role, $this->support->roleBlockers($role));
        if ($refusal !== null) {
            return JsonResponse::error($response, 409, 'conflict', $refusal);
        }

        // No permission row names the role (the guard above refused otherwise), so no allowed_roles needs
        // stripping: the permission matrix comes back as it already stands.
        //
        // Unlike DeletePerson there is no race backstop, and that is deliberate: both foreign keys on roles
        // (user_roles, daily_role_slots) cascade, so nothing throws. A person or a slot given the role between the
        // count above and this flush is cascade-deleted silently, and no exception exists to catch and turn into a 409.
        $this->support->em()->remove($role);
        $this->support->flush();
        return JsonResponse::ok($response, [
            'roles' => $this->support->rolesPayload(),
            'permissions' => $this->support->permissionsPayload(),
        ]);
    }
}
