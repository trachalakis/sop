<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `/users-app/scans` was the employee's month table; the Hours page replaced it. Kept as a redirect because the
 * homepage card and phone bookmarks point at it.
 */
final class ScansRedirect
{
    public function __invoke(Request $request, Response $response): Response
    {
        return $response->withHeader('Location', '/users-app/hours')->withStatus(302);
    }
}
