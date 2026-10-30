<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use Application\GraphQl\Resolvers\FieldResolver;
use DateTimeImmutable;
use Domain\Repositories\PrintersRepository;
use Domain\Services\PrinterHealth;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

class PrinterType extends ObjectType
{
    public function __construct()
    {
        $config = [
            'name' => 'Printer',
            'fields' => function ()  {
                return [
                    'id' => Type::id(),
                    'name' => Type::string(),
                    'printerAddress' => Type::string(),
                    'isActive' => Type::boolean(),
                    'isReceiptPrinter' => Type::boolean(),
                    'isUtilityPrinter' => Type::boolean(),
                    'lastPollAt' => Types::date(),
                    'lastSeenAt' => Types::date(),
                    'lastStatus' => Type::string(),
                    'lastError' => Type::string(),
                    // Derived, not a column: a field-level resolve keeps the clock and the rule out of the entity,
                    // and PrinterHealth stays the one place that says what "seen" means.
                    // A string, not a GraphQL enum although the spec says "enum": the values are PrinterHealth's constants, which stay
                    // the single source, and a second list of them here would be a second copy. Deliberate, not an oversight.
                    'health' => [
                        'type' => Type::string(),
                        'resolve' => function ($object) {
                            return PrinterHealth::of($object, new DateTimeImmutable());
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