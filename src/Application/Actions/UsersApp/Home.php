<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp;

use Application\Actions\UsersApp\Api\HomeData;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The employee's front door (`GET /users-app/`): the lean phone skeleton with `GET /users-app/api/home`'s own payload
 * as its props, so first paint, any later re-read and the API cannot disagree.
 *
 * The user is the session user, re-read; nothing in the query string names one.
 */
final class Home
{
    public function __construct(
        private Twig $twig,
        private HomeData $home,
        private UsersRepository $users
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $user = $this->users->find($_SESSION['user']->getId());
        if ($user === null) {
            return $response->withHeader('Location', '/logout')->withStatus(302);
        }

        return $this->twig->render($response, 'users_app/app_skeleton.twig', [
            'section' => 'home',
            'pageTitle' => 'Αρχική',
            'props' => $this->home->payload($user),
        ]);
    }
}
