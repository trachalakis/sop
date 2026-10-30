<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use Application\GraphQl\Resolvers\FieldResolver;
use DateTimeImmutable;
use Domain\Repositories\PrintJobsRepository;
use Domain\Services\PrinterHealth;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

class PrintJobType extends ObjectType
{
    public function __construct()
    {
        $config = [
            'name' => 'PrintJob',
            'fields' => function ()  {
                return [
                    'id' => Type::id(),
                    'createdAt' => Types::date(),
                    'printer' => Type::string(),
                    'status' => Type::string(),
                    'xml' => Type::string(),
                    'attempts' => Type::int(),
                    'error' => Type::string(),
                    // Derived, not a column (spec 1.5): a pending job nothing ever handed out. See PrinterHealth.
                    'isStranded' => [
                        'type' => Type::boolean(),
                        'resolve' => function ($object) {
                            return PrinterHealth::isStranded($object, new DateTimeImmutable());
                        }
                    ]
                ];
            },
            'resolveField' => function ($object, $args, $context, $info) {
                return (new FieldResolver)($object, $args, $context, $info);
            }
        ];
        parent::__construct($config);
    }
}