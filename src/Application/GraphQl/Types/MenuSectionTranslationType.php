<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use Application\GraphQl\Resolvers\FieldResolver;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

class MenuSectionTranslationType extends ObjectType
{
    public function __construct()
    {
        $config = [
            'name' => 'MenuSectionTranslation',
            'fields' => function ()  {
                return [
                    'id' => Type::id(),
                    'name' => Type::string(),
                    // Two-letter code, kept because the ordering screens and the iOS app match on it. Several rows can
                    // share one code (pt_PT, pt_BR): anything that must name one language uses languageId.
                    'language' => Type::string(),
                    'languageId' => Type::id(),
                    'locale' => Type::string(),
                ];
            },
            'resolveField' => function ($object, $args, $context, $info) {
                switch ($info->fieldName) {
                	case 'language': return $object->getLanguage()->getIsoCode();
                	case 'languageId': return (string) $object->getLanguage()->getId();
                	case 'locale': return $object->getLanguage()->getLocale();
                	default: return (new FieldResolver)($object, $args, $context, $info);
                }
                //return (new FieldResolver)($object, $args, $context, $info);
            }
        ];
        parent::__construct($config);
    }
}