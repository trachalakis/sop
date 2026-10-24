<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Role;

final class RoleRefSerializer
{
    /** @param int $peopleCount everyone holding the role, active or not (StaffApiSupport::peopleCounts()) */
    public static function toArray(Role $role, int $peopleCount): array
    {
        return [
            'id' => $role->getId(),
            'name' => $role->getName(),
            'label' => $role->getLabel(),
            'minimumManHours' => $role->getMinimumManHours(),
            'peopleCount' => $peopleCount,
            'reserved' => $role->isReserved(),
        ];
    }
}
