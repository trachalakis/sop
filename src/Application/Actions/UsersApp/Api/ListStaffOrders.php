<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp\Api;

use Application\Http\JsonResponse;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** `GET /users-app/api/orders`: {@see StaffOrdersData::payload()} for the session user. No parameter is read. */
final class ListStaffOrders
{
    public function __construct(
        private StaffOrdersData $data,
        private UsersRepository $users,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $user = isset($_SESSION['user']) ? $this->users->find($_SESSION['user']->getId()) : null;
        if ($user === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Ο χρήστης δεν βρέθηκε');
        }

        return JsonResponse::ok($response, $this->data->payload($user));
    }
}
