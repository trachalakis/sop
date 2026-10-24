<?php

declare(strict_types=1);

namespace Application\Serializers;

use DateTimeImmutable;
use Domain\Entities\Role;
use Domain\Entities\User;

/**
 * A staff member as the Staff page sees them. The PIN is the password in this app, so neither it nor its
 * hash is ever part of this shape.
 */
final class PersonSerializer
{
    /**
     * @param array{at: DateTimeImmutable, onShift: bool}|null $activity from ScansRepository::activityByUser();
     *        null for a person with no scan at all
     * @param array{scans: int, shifts: int, orders: int, tokens: int} $blockers from StaffApiSupport
     */
    public static function toArray(User $user, ?array $activity, array $blockers): array
    {
        return [
            'id' => $user->getId(),
            'name' => $user->getFullName(),
            'email' => $user->getEmailAddress(),
            'phone' => $user->getPhone(),
            'hourlyRate' => $user->getHourlyRate(),
            'notes' => $user->getNotes(),
            'isActive' => $user->getIsActive(),
            'roleIds' => array_map(fn(Role $role) => $role->getId(), $user->getRoles()),
            // onShift is what the time clock says (the latest scan has no check-out); it is not hidden for an
            // inactive person, the front end decides which badge wins.
            'lastActive' => [
                'at' => $activity === null ? null : $activity['at']->format(DATE_ATOM),
                'onShift' => $activity['onShift'] ?? false,
            ],
            'blockers' => $blockers,
        ];
    }
}
