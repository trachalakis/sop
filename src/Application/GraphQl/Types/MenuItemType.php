<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use Application\GraphQl\Resolvers\FieldResolver;
use Domain\Repositories\MenuItemsRepository;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

class MenuItemType extends ObjectType
{
    public function __construct()
    {
        $config = [
            'name' => 'MenuItem',
            'fields' => function ()  {
                return [
                    'id' => Type::id(),
                    'barcode' => Type::string(),
                    'availableQuantity' => Type::int(),
                    'trackAvailableQuantity' => Type::boolean(),
                    'isActive' => Type::boolean(),
                    'isDrink' => Type::boolean(),
                    'price' => Type::float(),
                    'priceUnit' => Type::string(),
                    'menuPosition' => Type::int(),
                    'translations' => Type::listOf(Types::menuItemTranslation()),
                    'extras' => Type::listOf(Types::extra()),
                    'allExtras' => Type::listOf(Types::extra()),
                    'printers' => Type::listOf(Types::printer()),
                    'inStock' => Type::boolean(),
                    'optionGroups' => Type::listOf(Types::optionGroup()),
                    'effectivePrinters' => Type::listOf(Types::printer()),
                ];
            },
            'resolveField' => function ($object, $args, $context, $info) {
                return (new FieldResolver)($object, $args, $context, $info);
            }
        ];
        parent::__construct($config);
    }

    public function resolveType($rootValue, $args, $context, $info)
    {
        return $context->get(MenuItemsRepository::class)->find($args['id']);
    }
}