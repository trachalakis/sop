<?php

declare(strict_types=1);

namespace Middleware;

use Application\Services\ApiTokenService;
use DateTimeImmutable;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response;

final class TokenAuthentication implements MiddlewareInterface
{
    public function __construct(private ApiTokenService $apiTokenService)
    {
    }

    public function process(Request $request, RequestHandler $handler): \Psr\Http\Message\ResponseInterface
    {
        $header = $request->getHeaderLine('Authorization');

        if (!str_starts_with($header, 'Bearer ')) {
            return $this->unauthorized();
        }

        $rawToken = substr($header, 7);
        $apiToken = $this->apiTokenService->resolveValidToken($rawToken, new DateTimeImmutable());

        if ($apiToken === null) {
            return $this->unauthorized();
        }

        $user = $apiToken->getUser();
        $authorizer = new \Application\Services\RoleAuthorizer();
        if (!$authorizer->hasAnyRole($user, \Application\Services\RoleAuthorizer::ORDERS_ROLES)) {
            return $this->forbidden();
        }

        // Make the token's user available to resolvers/actions that read $_SESSION['user'].
        $_SESSION['user'] = $user;
        $_SESSION['apiToken'] = $apiToken;

        return $handler->handle($request);
    }

    private function unauthorized(): \Psr\Http\Message\ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write(json_encode(['error' => 'Unauthorized']));
        return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
    }

    private function forbidden(): \Psr\Http\Message\ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write(json_encode(['error' => 'Forbidden']));
        return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
    }
}
