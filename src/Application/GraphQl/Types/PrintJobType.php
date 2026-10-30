<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use Application\GraphQl\Resolvers\FieldResolver;
use DateTimeImmutable;
use DateTimeZone;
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
                    // `created_at` is NULLABLE in the database although the entity types it non-nullable, so Doctrine
                    // leaves the property uninitialised on such a row and the plain getter would be an Error. The page
                    // lists every pending job ever, so one such row would be a permanent 500 rather than an hour of
                    // one. There are none today; this is what it costs for there never to be one.
                    'createdAt' => [
                        'type' => Types::date(),
                        'resolve' => function ($object) {
                            return $object->hasCreatedAt() ? $object->getCreatedAt() : null;
                        }
                    ],
                    'printer' => Type::string(),
                    'status' => Type::string(),
                    'xml' => Type::string(),
                    'attempts' => Type::int(),
                    'error' => Type::string(),
                    // Derived, not a column (spec 1.5): a pending job nothing ever handed out. See PrinterHealth,
                    // which answers false for a job whose age is unknown rather than failing the query.
                    'isStranded' => [
                        'type' => Type::boolean(),
                        'resolve' => function ($object) {
                            return PrinterHealth::isStranded($object, new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')));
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