<?php

declare(strict_types=1);

namespace Application\Serializers;

use Application\Actions\UsersApp\Api\HoursSupport;
use DateTimeImmutable;
use Domain\Entities\Role;
use Domain\Entities\RotaShift;
use Domain\Entities\User;

/**
 * The Rota payload's shapes (spec 2026-11-09-rota-design): one rota date, every planned shift on it. Planned, not
 * worked, so nothing here touches `scans`. Every figure is derived from the shifts' two instants, never stored.
 *
 *  - `roles`   the schedulable ones only, as the repository returns them (id ASC).
 *  - `people`  the active users UNION every user a shift of the day names, so an assignment to someone who has since
 *              been deactivated still renders (`isActive: false`) instead of vanishing from the grid.
 *  - `window`  the grid's bounds, in minutes from the rota date's Athens midnight: 12:00 to 01:00 next day by default,
 *              widened to the earliest start and the latest end of the day's shifts, so no block is ever clipped.
 *  - `totals`  `scheduledMinutes` sums every shift, open or assigned. `wage` prices each PERSON's union of time
 *              (overlapping shifts are paid once) at their current rate, a null rate being 0; `doubledMinutes` is the
 *              time a person is booked twice (sum of their shift minutes minus their union). Open shifts have nobody
 *              to price, so they add minutes and `openCount` but no wage.
 */
final class RotaSerializer
{
    /** 12:00, the default left edge of the grid. */
    public const DEFAULT_START_MINUTE = 720;
    /** 01:00 the next day, the default right edge. */
    public const DEFAULT_END_MINUTE = 1500;

    /**
     * @param list<RotaShift> $shifts the day's shifts, in the order they should be listed
     * @param list<User>      $activeUsers every active person
     * @param list<Role>      $roles the schedulable roles
     * @return array{roles: list<array>, people: list<array>, shifts: list<array>, window: array, totals: array}
     */
    public static function build(array $shifts, array $activeUsers, array $roles, DateTimeImmutable $dayStart): array
    {
        return [
            'roles' => self::roles($roles),
            'people' => self::people($activeUsers, $shifts),
            'shifts' => self::shifts($shifts),
            'window' => self::window($shifts, $dayStart),
            'totals' => self::totals($shifts),
        ];
    }

    /** @param list<Role> $roles */
    public static function roles(array $roles): array
    {
        return array_map(static fn(Role $role): array => ['id' => $role->getId(), 'label' => $role->getLabel()], $roles);
    }

    /**
     * @param list<User>      $activeUsers
     * @param list<RotaShift> $shifts
     */
    public static function people(array $activeUsers, array $shifts): array
    {
        $byId = [];
        foreach ($activeUsers as $user) {
            $byId[$user->getId()] = $user;
        }
        foreach ($shifts as $shift) {
            $user = $shift->getUser();
            if ($user !== null && !isset($byId[$user->getId()])) {
                $byId[$user->getId()] = $user;
            }
        }

        return array_values(array_map(static fn(User $user): array => [
            'id' => $user->getId(),
            'name' => $user->getFullName(),
            'initials' => self::initials($user->getFullName()),
            'roleIds' => array_values(array_map(static fn(Role $role): int => $role->getId(), $user->getRoles())),
            'rate' => $user->getHourlyRate(),
            'isActive' => $user->getIsActive(),
        ], $byId));
    }

    /** The first letters of the first two words of the name (upper-cased), `?` for a blank one. */
    public static function initials(string $name): string
    {
        return AttendanceSerializer::initials($name);
    }

    /** @param list<RotaShift> $shifts */
    public static function shifts(array $shifts): array
    {
        return array_map(static fn(RotaShift $shift): array => [
            'id' => $shift->getId(),
            'userId' => $shift->getUser()?->getId(),
            'roleId' => $shift->getRole()->getId(),
            'startAt' => HoursSupport::iso($shift->getStartAt()),
            'endAt' => HoursSupport::iso($shift->getEndAt()),
        ], $shifts);
    }

    /**
     * Minutes from `$dayStart` (the rota date's Athens midnight) to an instant. Measured on timestamps, so a clock
     * change inside the day counts real minutes; floored, so it can only err towards the wider window.
     */
    private static function minuteOf(DateTimeImmutable $at, DateTimeImmutable $dayStart): int
    {
        return intdiv($at->getTimestamp() - $dayStart->getTimestamp(), 60);
    }

    /** @param list<RotaShift> $shifts */
    public static function window(array $shifts, DateTimeImmutable $dayStart): array
    {
        $start = self::DEFAULT_START_MINUTE;
        $end = self::DEFAULT_END_MINUTE;
        foreach ($shifts as $shift) {
            $start = min($start, self::minuteOf($shift->getStartAt(), $dayStart));
            // Ceiling: an end that is not on a minute boundary still needs the minute it falls in.
            $endSeconds = $shift->getEndAt()->getTimestamp() - $dayStart->getTimestamp();
            $end = max($end, intdiv($endSeconds + 59, 60));
        }

        return ['startMinute' => $start, 'endMinute' => $end];
    }

    /** @param list<RotaShift> $shifts */
    public static function totals(array $shifts): array
    {
        $scheduled = 0;
        $open = 0;
        /** @var array<int, array{user: User, intervals: list<array{int, int}>, sum: int}> $perUser */
        $perUser = [];
        foreach ($shifts as $shift) {
            $scheduled += $shift->getMinutes();
            $user = $shift->getUser();
            if ($user === null) {
                $open++;
                continue;
            }
            $perUser[$user->getId()] ??= ['user' => $user, 'intervals' => [], 'sum' => 0];
            $perUser[$user->getId()]['intervals'][] = [$shift->getStartAt()->getTimestamp(), $shift->getEndAt()->getTimestamp()];
            $perUser[$user->getId()]['sum'] += $shift->getMinutes();
        }

        $wage = 0.0;
        $doubled = 0;
        foreach ($perUser as $entry) {
            $union = intdiv(self::unionSeconds($entry['intervals']), 60);
            $wage += ($union / 60) * ($entry['user']->getHourlyRate() ?? 0.0);
            $doubled += max(0, $entry['sum'] - $union);
        }

        return [
            'scheduledMinutes' => $scheduled,
            'wage' => HoursSerializer::money($wage),
            'openCount' => $open,
            'doubledMinutes' => $doubled,
        ];
    }

    /**
     * Total seconds covered by a set of `[start, end)` instants, overlaps counted once (sort, then merge).
     *
     * @param list<array{int, int}> $intervals
     */
    private static function unionSeconds(array $intervals): int
    {
        usort($intervals, static fn(array $a, array $b): int => $a <=> $b);
        $total = 0;
        $curStart = null;
        $curEnd = null;
        foreach ($intervals as [$from, $to]) {
            if ($to <= $from) {
                continue;
            }
            if ($curEnd === null || $from > $curEnd) {
                if ($curEnd !== null) {
                    $total += $curEnd - $curStart;
                }
                [$curStart, $curEnd] = [$from, $to];
            } else {
                $curEnd = max($curEnd, $to);
            }
        }

        return $curEnd === null ? $total : $total + ($curEnd - $curStart);
    }
}
