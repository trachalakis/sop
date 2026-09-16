<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use GraphQL\Error\Error;
use GraphQL\Language\AST\Node;
use GraphQL\Type\Definition\ScalarType;

/**
 * Pass-through JSON scalar. Values are sent as GraphQL variables (already
 * decoded to PHP arrays by graphql-php) and returned to resolvers as-is.
 */
final class JsonType extends ScalarType
{
    public string $name = 'Json';

    public function serialize($value)
    {
        return $value;
    }

    public function parseValue($value)
    {
        return $value;
    }

    public function parseLiteral(Node $valueNode, ?array $variables = null)
    {
        throw new Error('Json scalar must be provided as a variable, not an inline literal.');
    }
}
