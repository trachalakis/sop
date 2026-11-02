<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp;

use Application\Actions\UsersApp\Api\ListHours;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The employee's Hours page: the lean phone skeleton, with `GET /users-app/api/hours`'s own payload as its props, so
 * first paint, the poll and the post-toggle refresh cannot disagree.
 *
 * The user is the session user, re-read; nothing in the query string names one. `?month=` is passed through as given
 * (a string, or nothing: an array-valued month is no month) and `ListHours::payload()` is what decides that a garbled
 * or out-of-window one opens the current month, so the page and the API cannot disagree about that either.
 */
final class Hours
{
    public function __construct(
        private Twig $twig,
        private ListHours $hours,
        private UsersRepository $users
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $user = $this->users->find($_SESSION['user']->getId());
        if ($user === null) {
            return $response->withHeader('Location', '/logout')->withStatus(302);
        }

        $month = $request->getQueryParams()['month'] ?? null;

        return $this->twig->render($response, 'users_app/app_skeleton.twig', [
            'section' => 'hours',
            'props' => $this->hours->payload($user, is_string($month) ? $month : null, null),
        ]);
    }
}
