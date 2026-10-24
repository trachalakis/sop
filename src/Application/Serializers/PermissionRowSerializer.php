<?php

declare(strict_types=1);

namespace Application\Serializers;

use Application\Services\PermissionCatalog;
use Domain\Entities\UserPermission;

final class PermissionRowSerializer
{
    public static function toArray(UserPermission $permission): array
    {
        $catalog = PermissionCatalog::describe($permission->getPath());

        return [
            'id' => $permission->getId(),
            'path' => $permission->getPath(),
            'group' => $catalog['group'],
            'label' => $catalog['label'],
            'description' => $catalog['description'],
            'roleNames' => array_values($permission->getAllowedRoles()),
        ];
    }
}
