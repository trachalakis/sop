<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Permissions are edited in the matrix on the Staff page's roles tab; keep the old URL working. */
final class Permissions
{
    public function __invoke(Request $request, Response $response): Response
    {
        return $response->withHeader('Location', '/admin/staff?tab=roles')->withStatus(302);
    }
}
