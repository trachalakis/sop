<?php

declare(strict_types=1);

namespace Application\Http;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Helpers for the /admin/api JSON endpoints. One body shape for every error. */
final class JsonResponse
{
    public const API_PREFIX = '/admin/api/';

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
        return str_starts_with($request->getUri()->getPath(), self::API_PREFIX);
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
