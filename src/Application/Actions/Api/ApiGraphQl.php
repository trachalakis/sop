<?php

declare(strict_types=1);

namespace Application\Actions\Api;

use Application\GraphQl\Types\AdminQueryType;
use Application\GraphQl\Types\MutationType;
use GraphQL\Error\DebugFlag;
use GraphQL\GraphQL;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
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

        $loginOnly = $request->getUri()->getPath() === '/api/login';

        if ($loginOnly && !$this->isLoginOnlyQuery($query)) {
            $response->getBody()->write(json_encode([
                'errors' => [
                    ['message' => 'Only the login mutation is permitted on this endpoint.'],
                ],
            ]));
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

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

    private function isLoginOnlyQuery(string $query): bool
    {
        try {
            $doc = Parser::parse($query);
        } catch (\Throwable $e) {
            return false;
        }

        $sawOperation = false;

        foreach ($doc->definitions as $def) {
            if (!$def instanceof OperationDefinitionNode) {
                return false; // no fragments etc. on the login route
            }

            if ($def->operation !== 'mutation') {
                return false;
            }

            foreach ($def->selectionSet->selections as $sel) {
                if (!$sel instanceof FieldNode || $sel->name->value !== 'login') {
                    return false;
                }
            }

            $sawOperation = true;
        }

        return $sawOperation;
    }
}
