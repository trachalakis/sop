<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\ShoppingLists\ListData;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The back-office Shopping Lists page (read-only): the Vue shell with the API's own payload for `?date=` as props
 * (today by default), so first paint and the first fetch cannot disagree. One day's list from the buying app.
 */
final class ShoppingLists
{
    public function __construct(
        private Twig $twig,
        private ListData $data
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'shopping-lists',
            'pageTitle' => 'Λίστες αγορών',
            'activeNavLink' => 'shopping-lists',
            'props' => $this->data->payloadFromQuery($request->getQueryParams()),
        ]);
    }
}
