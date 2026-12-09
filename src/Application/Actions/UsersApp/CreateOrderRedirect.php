<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** The legacy order form's address lives on in bookmarks: it goes to the My orders page. */
final class CreateOrderRedirect
{
    public function __invoke(Request $request, Response $response): Response
    {
        return $response->withHeader('Location', '/users-app/orders')->withStatus(302);
    }
}
