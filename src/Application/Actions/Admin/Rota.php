<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Rota\ListData;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Rota page: the Vue shell, with the read API's own payload embedded as props so the day is on screen at first
 * paint and the first fetch cannot disagree with it ({@see ListData::payload()} is the one builder).
 *
 * `?date=` chooses the figures, so it is sanitised on the way in and never refused: a non-string is no date, and the
 * builder itself opens today on any date it cannot use.
 */
final class Rota
{
    public function __construct(
        private Twig $twig,
        private ListData $listData
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $date = $request->getQueryParams()['date'] ?? null;

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'rota',
            'pageTitle' => 'Πρόγραμμα βάρδιας',
            'activeNavLink' => 'rota',
            'props' => $this->listData->payload(is_string($date) ? $date : null),
        ]);
    }
}
