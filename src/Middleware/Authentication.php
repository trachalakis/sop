<?php

declare(strict_types=1);

namespace Middleware;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response;
use Application\Http\JsonResponse;
use Psr\Http\Server\MiddlewareInterface;

final class Authentication implements MiddlewareInterface
{
    public function process(Request $request, RequestHandler $handler): Response
    {
        if (!isset($_SESSION['user'])) {
            return self::deny($request);
        }

        if (
            JsonResponse::isApiRequest($request)
            && !in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)
            && $request->getHeaderLine('X-Requested-With') !== 'XMLHttpRequest'
        ) {
            return JsonResponse::error(new Response(), 403, 'forbidden', 'Μη έγκυρο αίτημα');
        }

        return $handler->handle($request);
    }

    public static function deny(Request $request): Response
    {
        if (JsonResponse::isApiRequest($request)) {
            return JsonResponse::error(new Response(), 401, 'unauthenticated', 'Απαιτείται σύνδεση');
        }

        return (new Response())->withHeader('Location', '/login')->withStatus(302);
    }
}
