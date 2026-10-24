<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Roles;

use Application\Actions\Admin\Api\Roles\Input\RoleInput;
use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateRole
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
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $refusal = RoleGuards::refuseReservedRename($role, $body);
        if ($refusal !== null) {
            return JsonResponse::error($response, 409, 'conflict', $refusal);
        }
        ['data' => $data, 'errors' => $errors] = RoleInput::parse($body, false);
        // parse() keeps a key out of `data` when it errored, so a duplicate-name error never collides with a parse error.
        $errors += RoleGuards::nameErrors($data, $role, $this->support);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $refusal = RoleGuards::refuseOnSave($role, $data, $this->support);
        if ($refusal !== null) {
            return JsonResponse::error($response, 409, 'conflict', $refusal);
        }

        RoleInput::apply($role, $data);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            // Two requests raced past the name check; the unique index on roles.name has the last word.
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['name' => RoleGuards::NAME_TAKEN]);
        }
        return JsonResponse::ok($response, $this->support->roleResponse($role));
    }
}
