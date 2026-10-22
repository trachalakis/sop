<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

abstract class ApiTestCase extends DatabaseTestCase
{
    protected function call(string $actionClass, string $method, string $path, ?array $body = null, array $args = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        return $this->container->get($actionClass)($request, new Response(), $args);
    }

    protected function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true) ?? [];
    }

    protected function unique(string $prefix): string
    {
        return $prefix . ' ' . bin2hex(random_bytes(3));
    }
}
