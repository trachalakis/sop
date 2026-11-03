<?php

declare(strict_types=1);

namespace Application\Actions\ShoppingListsApp;

use Application\Actions\ShoppingListsApp\Api\ListData;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Shopping Lists page: the lean users-app skeleton with `GET /shopping-lists-app/api/data`'s own payload as its
 * props, so first paint, the refetch after a 409 rollover and every save answer cannot disagree.
 *
 * The skeleton defaults its title to the Hours page's, so this passes its own.
 */
final class ShoppingApp
{
    public function __construct(
        private Twig $twig,
        private ListData $data
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'users_app/app_skeleton.twig', [
            'section' => 'shopping',
            'pageTitle' => 'Ψώνια',
            'props' => $this->data->payload(),
        ]);
    }
}
