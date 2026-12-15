<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Staff\ListStaff;
use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use Application\Http\RouteId;
use Domain\Entities\Role;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Staff page: the list payload plus the person `?person=` names, embedded as Vue props.
 *
 * `selected` is only ever an id the payload holds, so a stale or hand-edited link (`?person=3000000000`, `abc`, a
 * person since deleted) opens nothing, and the id never reaches a query. `?tab=` is read by the page itself from the
 * URL (the people-table filters — status, role and search — were removed 2026-11-12, so `?role=` and `?q=` are gone).
 */
final class Staff
{
    public function __construct(
        private Twig $twig,
        private ListStaff $list,
        private StaffApiSupport $support
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $data = $this->list->payload();
        $selected = RouteId::from($request->getQueryParams()['person'] ?? null);
        if ($selected !== null && !in_array($selected, array_column($data['people'], 'id'), true)) {
            $selected = null;
        }

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'staff',
            'pageTitle' => 'Προσωπικό',
            'activeNavLink' => 'staff',
            'props' => [
                'data' => $data,
                'selected' => $selected,
                'currentUserId' => $this->support->sessionUserId(),
                'reservedRoles' => Role::RESERVED_NAMES,
                // Only the owner appoints, changes or removes managers; the drawer locks itself for everybody else.
                'canManageManagers' => $this->support->sessionIsOwner(),
            ],
        ]);
    }
}
