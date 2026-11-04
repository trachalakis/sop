<?php

declare(strict_types=1);

namespace Application\Actions\ReservationsApp;

use Application\Actions\ReservationsApp\Api\ListData;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Reservations page: the lean users-app skeleton, with `GET /reservations-app/api/data`'s own payload as its
 * props, so first paint and every later refresh cannot disagree about the day, the tables or the overlap flags.
 *
 * The day is the trading day `payload()` picks when it is given none; the Vue section reads further days through the
 * API, so the query string is not consulted here.
 */
final class ReservationsApp
{
    public function __construct(
        private Twig $twig,
        private ListData $data
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'users_app/app_skeleton.twig', [
            'section' => 'reservations',
            'pageTitle' => 'Κρατήσεις',
            'props' => $this->data->payload(null),
        ]);
    }
}
