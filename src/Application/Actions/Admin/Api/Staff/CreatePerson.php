<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Staff;

use Application\Actions\Admin\Api\Staff\Input\PersonInput;
use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreatePerson
{
    public function __construct(private StaffApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        ['data' => $data, 'errors' => $errors] = PersonInput::parse($body, true);
        // Look up only what parsed cleanly, then report every field problem in one answer.
        ['rolesById' => $rolesById, 'errors' => $lookupErrors] = StaffGuards::lookupErrors($data, null, $this->support);
        // parse() keeps a key out of `data` when it errored, so a lookup error never collides with a parse error.
        $errors += $lookupErrors;
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        $refusal = StaffGuards::refuseManagerWrite(null, $data, $this->support);
        if ($refusal !== null) {
            return JsonResponse::error($response, 409, 'conflict', $refusal);
        }

        $user = PersonInput::create($data, $rolesById);
        $this->support->em()->persist($user);
        $this->support->flush();
        return JsonResponse::ok($response, $this->support->personResponse($user), 201);
    }
}
