<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\SupplyGroup;

final class SupplyGroupSerializer
{
    /** @param int $count number of supplies in the group (SupplyGroupsRepository::countsByGroup()) */
    public static function toArray(SupplyGroup $group, int $count): array
    {
        return [
            'id' => $group->getId(),
            'name' => $group->getName(),
            'position' => $group->getPosition(),
            'count' => $count,
        ];
    }
}
