<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Table;

final class TableSerializer
{
    /** @return array{id:int,name:string,isActive:bool,position:int} */
    public static function toArray(Table $table): array
    {
        return [
            'id' => (int) $table->getId(),
            'name' => $table->getName(),
            'isActive' => $table->getIsActive(),
            'position' => $table->getPosition(),
        ];
    }

    /** @param Table[] $tables */
    public static function collection(array $tables): array
    {
        return array_map([self::class, 'toArray'], array_values($tables));
    }
}
