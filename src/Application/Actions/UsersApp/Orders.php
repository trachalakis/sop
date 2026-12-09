<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp;

use Application\Actions\UsersApp\Api\StaffOrdersData;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * `GET /users-app/orders`: the My orders page - the users-app skeleton with `GET /users-app/api/orders`' own payload
 * as props. The user is the session user, re-read.
 */
final class Orders
{
    public function __construct(
        private Twig $twig,
        private StaffOrdersData $data,
        private UsersRepository $users,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $user = isset($_SESSION['user']) ? $this->users->find($_SESSION['user']->getId()) : null;
        if ($user === null) {
            return $response->withHeader('Location', '/logout')->withStatus(302);
        }

        return $this->twig->render($response, 'users_app/app_skeleton.twig', [
            'section' => 'staff-orders',
            'pageTitle' => 'Οι παραγγελίες μου',
            'props' => $this->data->payload($user),
        ]);
    }
}
