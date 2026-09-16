<?php

declare(strict_types=1);

namespace Application\Actions\Api;

use Application\GraphQl\Types\AdminQueryType;
use Application\GraphQl\Types\MutationType;
use GraphQL\Error\DebugFlag;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ApiGraphQl
{
    public function __construct(private ContainerInterface $container)
    {
    }

    public function __invoke(Request $request, Response $response)
    {
        $input = json_decode($request->getBody()->__toString(), true);
        $query = $input['query'] ?? '';
        $variables = $input['variables'] ?? null;

        $schema = new Schema([
            'query' => new AdminQueryType(),
            'mutation' => new MutationType(),
        ]);

        $result = GraphQL::executeQuery(
            $schema,
            $query,
            null,
            $this->container,
            $variables
        );

        $debug = $this->container->get('settings')['appMode'] === 'development'
            ? DebugFlag::INCLUDE_DEBUG_MESSAGE | DebugFlag::INCLUDE_TRACE
            : DebugFlag::NONE;

        $response->getBody()->write(json_encode($result->toArray($debug)));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
