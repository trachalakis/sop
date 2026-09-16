<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\ApiTokenService;
use DateTimeImmutable;
use Domain\Repositories\UsersRepository;
use Middleware\TokenAuthentication;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

final class TokenAuthenticationTest extends DatabaseTestCase
{
    private function handlerCapturingUser(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write('handled:' . ($_SESSION['user']?->getId() ?? 'none'));
                return $response;
            }
        };
    }

    public function test_missing_header_returns_401(): void
    {
        $middleware = new TokenAuthentication($this->container->get(ApiTokenService::class));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/graph-ql');

        $response = $middleware->process($request, $this->handlerCapturingUser());

        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_valid_token_sets_session_user_and_calls_handler(): void
    {
        $users = $this->container->get(UsersRepository::class)->findBy(['isActive' => true]);
        if (count($users) === 0) {
            $this->markTestSkipped('No active users to test with.');
        }
        $user = $users[0];

        $raw = $this->container->get(ApiTokenService::class)
            ->createForUser($user, 'test', new DateTimeImmutable());

        $middleware = new TokenAuthentication($this->container->get(ApiTokenService::class));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/graph-ql')
            ->withHeader('Authorization', 'Bearer ' . $raw);

        $response = $middleware->process($request, $this->handlerCapturingUser());
        $response->getBody()->rewind();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('handled:' . $user->getId(), $response->getBody()->getContents());
    }
}
