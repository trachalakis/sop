<?php

declare(strict_types=1);

namespace Application\Http;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Helpers for the JSON endpoints (/admin/api, /users-app/api, /shopping-lists-app/api, /reservations-app/api and /take-out/api). One body shape for every error. */
final class JsonResponse
{
    /**
     * The path prefixes that are JSON APIs, not pages. `Middleware\Authentication` and `Middleware\Authorization`
     * answer these with JSON 401/403 instead of a redirect, and `Authentication` demands `X-Requested-With` on
     * their writes. A new API namespace joins here and is then covered by every middleware at once; the Hours app's
     * toggle (a POST that writes payroll) was the first outside /admin; the Shopping Lists save was the second; the Reservations app's reads (and Task 3's writes) are the third; the Take-away app is the fourth; the waiter Orders app is the fifth.
     */
    public const API_PREFIXES = ['/admin/api/', '/users-app/api/', '/shopping-lists-app/api/', '/reservations-app/api/', '/take-out/api/', '/orders-app/api/'];

    public static function ok(Response $response, ?array $data, int $status = 200): Response
    {
        if ($status === 204) {
            return $response->withStatus(204);
        }

        $response->getBody()->write(self::encode($data ?? []));

        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }

    public static function error(Response $response, int $status, string $code, string $message, array $fields = []): Response
    {
        $error = ['code' => $code, 'message' => $message];
        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        $response->getBody()->write(self::encode(['error' => $error]));

        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }

    public static function isApiRequest(Request $request): bool
    {
        // Slim routes on the DECODED path (RouteResolver rawurldecode()s it), so this must test the same string:
        // /users-app/%61pi/hours/toggle reaches the toggle, and must not slip past the API guards as a "page".
        $path = rawurldecode($request->getUri()->getPath());
        foreach (self::API_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
