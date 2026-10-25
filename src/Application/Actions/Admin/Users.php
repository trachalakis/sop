<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** The people list now lives on the Staff page; keep the old URL working. */
final class Users
{
    public function __invoke(Request $request, Response $response): Response
    {
        return $response->withHeader('Location', '/admin/staff')->withStatus(302);
    }
}
