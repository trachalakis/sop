<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use Application\GraphQl\Resolvers\FieldResolver;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

class OptionGroupType extends ObjectType
{
    public function __construct()
    {
        parent::__construct([
            'name' => 'OptionGroup',
            'fields' => function () {
                return [
                    'id' => Type::id(),
                    'title' => Type::string(),
                    'isRequired' => Type::boolean(),
                    'maxChoices' => Type::int(),
                    'position' => Type::int(),
                    'choices' => Type::listOf(Types::extra()),
                ];
            },
            'resolveField' => function ($object, $args, $context, $info) {
                return (new FieldResolver)($object, $args, $context, $info);
            },
        ]);
    }
}
