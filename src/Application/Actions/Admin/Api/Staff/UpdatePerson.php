<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Staff;

use Application\Actions\Admin\Api\Staff\Input\PersonInput;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdatePerson
{
    public function __construct(private StaffApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $user = $this->support->users()->find(RouteId::of($args));
        if ($user === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το άτομο δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        ['data' => $data, 'errors' => $errors] = PersonInput::parse($body, false);
        ['rolesById' => $rolesById, 'errors' => $lookupErrors, 'data' => $data] = StaffGuards::lookupErrors($data, $user, $this->support);
        // parse() keeps a key out of `data` when it errored, so a lookup error never collides with a parse error.
        $errors += $lookupErrors;
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $refusal = StaffGuards::refuseOnSave($user, $data, $this->support);
        if ($refusal !== null) {
            return JsonResponse::error($response, 409, 'conflict', $refusal);
        }

        PersonInput::apply($user, $data, $rolesById);
        $this->support->flush();
        return JsonResponse::ok($response, $this->support->personResponse($user));
    }
}
