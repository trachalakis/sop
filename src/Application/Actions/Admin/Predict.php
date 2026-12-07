<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Predict\ListData;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The back-office Forecast page (`/admin/predict?date=`): the Vue shell with the read API's own payload as props, built
 * by the same {@see ListData::payload()} the API and both exclusion writes answer, so first paint and the first fetch
 * cannot disagree. A missing or garbled date opens today, never an error.
 */
final class Predict
{
    public function __construct(
        private Twig $twig,
        private ListData $data
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'predict',
            'pageTitle' => 'Πρόβλεψη',
            'activeNavLink' => 'predict',
            'props' => $this->data->payload(ListData::queryDate($request->getQueryParams())),
        ]);
    }
}
