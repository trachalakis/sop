<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

class AuthPayloadType extends ObjectType
{
    public function __construct()
    {
        parent::__construct([
            'name' => 'AuthPayload',
            'fields' => [
                'token' => ['type' => Type::nonNull(Type::string())],
                'user' => ['type' => Type::nonNull(Types::user())],
            ],
            // Payload is a plain associative array ['token' => ..., 'user' => ...].
            'resolveField' => function ($payload, $args, $context, $info) {
                return $payload[$info->fieldName] ?? null;
            },
        ]);
    }
}
