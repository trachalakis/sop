<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** A person's editor is now the drawer on the Staff page; keep old ?id= bookmarks working. */
final class UpdateUser
{
    public function __invoke(Request $request, Response $response): Response
    {
        $id = $request->getQueryParams()['id'] ?? null;
        // Anything but a plain positive integer (missing, array, "7abc", "0") lands on the list.
        $person = is_string($id) && ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
        $location = $person === null ? '/admin/staff' : '/admin/staff?person=' . $person;

        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
