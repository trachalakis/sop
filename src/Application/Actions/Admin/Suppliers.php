<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Suppliers now live on the Supplies page; keep the old URL working. */
final class Suppliers
{
    public function __invoke(Request $request, Response $response): Response
    {
        return $response->withHeader('Location', '/admin/supplies?tab=suppliers')->withStatus(302);
    }
}
