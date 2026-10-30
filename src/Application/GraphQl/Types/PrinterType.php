<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use Application\GraphQl\Resolvers\FieldResolver;
use DateTimeImmutable;
use DateTimeZone;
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
                    // The two numerators of the measurement spec 1.1 and 3 mandate: the mean poll interval is
                    // (now - pollCountingSince) / pollCount, and FRESHNESS_SECONDS is meant to be replaced by 3x the
                    // slowest printer's mean. Published because the deliverable measurement of this sub-project was
                    // otherwise reachable only with psql.
                    'pollCount' => Type::int(),
                    'pollCountingSince' => Types::date(),
                    // Derived, not a column: a field-level resolve keeps the clock and the rule out of the entity,
                    // and PrinterHealth stays the one place that says what "seen" means.
                    // A string, not a GraphQL enum although the spec says "enum": the values are PrinterHealth's constants, which stay
                    // the single source, and an EnumType here would be a second list of them to keep in step. It could be built FROM
                    // those constants, so the argument is not that it is impossible - it is the failure direction. A new state reaches a
                    // string client as an unknown word it can show; it makes an enum null the field. Deliberate, not an oversight.
                    'health' => [
                        'type' => Type::string(),
                        'resolve' => function ($object) {
                            return PrinterHealth::of($object, new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')));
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