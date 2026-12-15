<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Staff;

use Application\Http\RouteId;
use Application\Serializers\PermissionRowSerializer;
use Application\Serializers\PersonSerializer;
use Application\Serializers\RoleRefSerializer;
use Application\Services\PermissionCatalog;
use Application\Services\PermissionRule;
use Closure;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Role;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Domain\Repositories\RolesRepository;
use Domain\Repositories\ScansRepository;
use Domain\Repositories\UserPermissionsRepository;
use Domain\Repositories\UsersRepository;

/**
 * Repositories, lookups and the flush+cache-clear step shared by the staff API actions.
 *
 * **The owner is not staff** (2026-12-15): the `owner` role is hard-wired — held by the account the install was
 * set up with, never granted or taken away from a screen. So this API does not know the role or the people holding
 * it: they are absent from every list and count it answers, a write naming one of them is a 404, and a person's
 * `roleIds` naming the role is an unknown role. `people()`, `findPerson()`, `findRole()` and `rolesById()` are the
 * four places that say so; every action reads through them.
 */
final class StaffApiSupport
{
    /** The hard-wired role this API hides. */
    public const OWNER = PermissionRule::OWNER;

    /** The blocker counts of a person nothing points at: the one shape, shared by every caller that needs it. */
    public const NO_BLOCKERS = ['scans' => 0, 'orders' => 0, 'tokens' => 0];

    /** @var Closure(): ?int */
    private Closure $sessionUserId;

    /**
     * @param (callable(): ?int)|null $sessionUserId the logged-in user's id; app/dependencies.php passes the
     *        'SessionUser' container entry. Without one (a test, a CLI script) nobody is logged in.
     */
    public function __construct(
        private UsersRepository $users,
        private RolesRepository $roles,
        private UserPermissionsRepository $permissions,
        private ScansRepository $scans,
        private EntityManager $em,
        ?callable $sessionUserId = null
    ) {
        $this->sessionUserId = $sessionUserId === null ? fn() => null : Closure::fromCallable($sessionUserId);
    }

    public function users(): UsersRepository
    {
        return $this->users;
    }

    public function roles(): RolesRepository
    {
        return $this->roles;
    }

    public function permissions(): UserPermissionsRepository
    {
        return $this->permissions;
    }

    public function em(): EntityManager
    {
        return $this->em;
    }

    public function flush(): void
    {
        $this->em->flush();
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }

    /**
     * Each person's most recent scan; people with no scan are absent. Read it as `$activity[$id] ?? null`.
     *
     * @return array<int, array{at: \DateTimeImmutable, onShift: bool}> keyed by user id
     */
    public function activity(): array
    {
        return $this->scans->activityByUser();
    }

    /**
     * @param int[] $ids
     * @return array<int, Role>|null keyed by id, in first-seen order; null when any id is not a role
     */
    public function rolesById(array $ids): ?array
    {
        // An id outside int4 reaches the column as SQLSTATE 22003 (a 500); it cannot name a role, so no id set
        // containing one resolves. Guarded here so no caller has to remember to.
        foreach ($ids as $id) {
            if (RouteId::from($id) === null) {
                return null;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach ($this->roles->findBy(['id' => $ids]) as $role) {
            $found[$role->getId()] = $role;
        }
        if (count($found) !== count($ids)) {
            return null;
        }
        foreach ($found as $role) {
            // The owner role is never handed out here, so to this API it is not a role at all.
            if ($role->getName() === self::OWNER) {
                return null;
            }
        }
        $byId = [];
        foreach ($ids as $id) {
            $byId[$id] = $found[$id];
        }
        return $byId;
    }

    /**
     * Everybody the Staff page knows: every user except the owner, roles fetch-joined in the one query.
     *
     * @return User[]
     */
    public function people(): array
    {
        $users = $this->em
            ->createQuery('SELECT u, r FROM ' . User::class . ' u LEFT JOIN u.roles r')
            ->getResult();
        return array_values(array_filter($users, fn(User $u) => !self::isOwner($u)));
    }

    /** The person with this id as the Staff page knows them: null when there is none, or it is the owner. */
    public function findPerson(?int $id): ?User
    {
        $user = $id === null ? null : $this->users->find($id);
        return $user === null || self::isOwner($user) ? null : $user;
    }

    /** The role with this id as the Staff page knows it: null when there is none, or it is the owner role. */
    public function findRole(?int $id): ?Role
    {
        $role = $id === null ? null : $this->roles->find($id);
        return $role === null || $role->getName() === self::OWNER ? null : $role;
    }

    public static function isOwner(User $user): bool
    {
        return self::holds($user->getRoles(), self::OWNER);
    }

    public static function isManager(User $user): bool
    {
        return self::holds($user->getRoles(), Role::MANAGER);
    }

    /** @param iterable<Role> $roles */
    public static function holds(iterable $roles, string $name): bool
    {
        foreach ($roles as $role) {
            if ($role->getName() === $name) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the signed-in person is the owner — the only one who may create, change or delete a manager, or
     * give or take away the manager role. Read from the database, not the session copy, so it is today's truth.
     */
    public function sessionIsOwner(): bool
    {
        $id = $this->sessionUserId();
        $user = $id === null ? null : $this->users->find($id);
        return $user !== null && self::isOwner($user);
    }

    /**
     * How many people hold each role, active or not, in one query. Roles nobody holds are absent.
     *
     * @return array<int, int> role id => people
     */
    public function peopleCounts(): array
    {
        $rows = $this->em
            ->createQuery('SELECT r.id AS id, COUNT(u.id) AS people FROM ' . User::class . ' u JOIN u.roles r GROUP BY r.id')
            ->getScalarResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['id']] = (int) $row['people'];
        }
        return $counts;
    }

    /**
     * What still points at this role, for the delete guard: the people holding it (active or not) and the
     * permission rows naming it. `user_roles` cascades, so a delete without this check would silently strip
     * the role from people.
     *
     * @return array{people: int, permissions: int}
     */
    public function roleBlockers(Role $role): array
    {
        return [
            'people' => $this->peopleCounts()[$role->getId()] ?? 0,
            'permissions' => $this->permissionsNaming($role->getName()),
        ];
    }

    /** How many `user_permissions` rows list this role name in `allowed_roles`. */
    public function permissionsNaming(string $roleName): int
    {
        return count(array_filter(
            $this->permissions->findAll(),
            fn(UserPermission $p) => in_array($roleName, $p->getAllowedRoles(), true)
        ));
    }

    /**
     * Greek text compared with the el_GR collation, so an accented capital (Άννα) sorts with its unaccented
     * letter instead of after every plain one. Without intl it falls back to byte order on the lower-cased text.
     *
     * @return callable(string, string): int
     */
    public static function textComparison(): callable
    {
        $collator = class_exists(\Collator::class) ? \Collator::create('el_GR') : null;
        if ($collator === null) {
            return fn(string $a, string $b): int => strcmp(mb_strtolower($a), mb_strtolower($b));
        }
        return fn(string $a, string $b): int => (int) $collator->compare($a, $b);
    }

    /**
     * Every role as the page shows it — the owner role is not one of them — sorted by label (id breaks ties). The one list ListStaff and the role
     * write endpoints answer with.
     *
     * @param array<int, int>|null $counts from peopleCounts(); read here when the caller has none
     * @return array<int, array>
     */
    public function rolesPayload(?array $counts = null): array
    {
        $counts ??= $this->peopleCounts();
        $roles = array_map(
            fn(Role $r) => RoleRefSerializer::toArray($r, $counts[$r->getId()] ?? 0),
            array_values(array_filter($this->roles->findAll(), fn(Role $r) => $r->getName() !== self::OWNER))
        );
        $text = self::textComparison();
        usort($roles, fn(array $a, array $b) => $text($a['label'], $b['label']) ?: $a['id'] <=> $b['id']);
        return $roles;
    }

    /**
     * Every permission row as the page shows it: grouped in the catalog's order, then by label.
     *
     * @return array<int, array>
     */
    public function permissionsPayload(): array
    {
        $text = self::textComparison();
        $groupOrder = array_flip(PermissionCatalog::groups());
        $groupRank = fn(array $row) => $groupOrder[$row['group']] ?? count($groupOrder);
        $permissions = array_map(
            fn(UserPermission $p) => PermissionRowSerializer::toArray($p),
            $this->permissions->findAll()
        );
        usort($permissions, fn(array $a, array $b) => ($groupRank($a) <=> $groupRank($b))
            ?: $text($a['label'], $b['label'])
            ?: $a['id'] <=> $b['id']);
        return $permissions;
    }

    /** What the role write endpoints answer: the saved role and the refreshed role list. */
    public function roleResponse(Role $role): array
    {
        $counts = $this->peopleCounts();
        return [
            'role' => RoleRefSerializer::toArray($role, $counts[$role->getId()] ?? 0),
            'roles' => $this->rolesPayload($counts),
        ];
    }

    /**
     * The rows that still point at this user and that no foreign key would stop a delete from orphaning.
     * `orders` counts each order once, whichever of its two user columns (waiter `user_id`, employee
     * `employee_id`) names the user.
     *
     * @return array{scans: int, orders: int, tokens: int}
     */
    public function blockers(User $user): array
    {
        return $this->blockerRows($user->getId())[$user->getId()] ?? self::NO_BLOCKERS;
    }

    /**
     * The same counts for everyone in one query; people with nothing pointing at them are absent.
     *
     * @return array<int, array{scans: int, orders: int, tokens: int}> keyed by user id
     */
    public function blockersByUser(): array
    {
        return $this->blockerRows(null);
    }

    /** The logged-in user's id, or null when nobody is (or the session holds no user). */
    public function sessionUserId(): ?int
    {
        try {
            $id = ($this->sessionUserId)();
        } catch (\Throwable) {
            // A container miss or a stale serialized user: nobody usable is logged in.
            return null;
        }
        return is_int($id) ? $id : null;
    }

    /**
     * The header counts: active people, active people on shift, and inactive people. The one rule the list
     * and the write endpoints share. An inactive person with an open scan is not counted as on shift.
     *
     * @param User[] $users everyone on the page, from people()
     * @param array<int, array{at: \DateTimeImmutable, onShift: bool}> $activity from activity()
     * @return array{active: int, onShift: int, inactive: int}
     */
    public static function summary(array $users, array $activity): array
    {
        $active = 0;
        $onShift = 0;
        foreach ($users as $user) {
            if ($user->getIsActive()) {
                $active++;
                if ($activity[$user->getId()]['onShift'] ?? false) {
                    $onShift++;
                }
            }
        }
        return ['active' => $active, 'onShift' => $onShift, 'inactive' => count($users) - $active];
    }

    /** What the write endpoints answer: the saved person and the refreshed header counts. */
    public function personResponse(User $user): array
    {
        $activity = $this->activity();
        return [
            'person' => PersonSerializer::toArray($user, $activity[$user->getId()] ?? null, $this->blockers($user)),
            'summary' => self::summary($this->people(), $activity),
        ];
    }

    /** Whether any person already has this address, compared trimmed and case-insensitively. */
    public function emailInUse(string $email): bool
    {
        $count = $this->em
            ->createQuery('SELECT COUNT(u.id) FROM ' . User::class . ' u WHERE LOWER(TRIM(u.emailAddress)) = :email')
            ->setParameter('email', mb_strtolower(trim($email)))
            ->getSingleScalarResult();
        return (int) $count > 0;
    }

    /** @return array<int, array{scans: int, orders: int, tokens: int}> */
    private function blockerRows(?int $userId): array
    {
        $only = $userId === null ? '' : ' AND uid = :id';
        // Orders: a (order, user) pair per column, de-duplicated, so an order naming the user twice counts once.
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT uid, kind, n FROM (
                SELECT user_id AS uid, 'scans' AS kind, COUNT(*) AS n FROM scans GROUP BY user_id
                UNION ALL SELECT user_id, 'tokens', COUNT(*) FROM api_tokens GROUP BY user_id
                UNION ALL SELECT uid, 'orders', COUNT(*) FROM (
                    SELECT id, user_id AS uid FROM orders WHERE user_id IS NOT NULL
                    UNION SELECT id, employee_id FROM orders WHERE employee_id IS NOT NULL
                ) o GROUP BY uid
            ) b WHERE uid IS NOT NULL" . $only,
            $userId === null ? [] : ['id' => $userId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['uid']] ??= self::NO_BLOCKERS;
            $out[(int) $row['uid']][$row['kind']] = (int) $row['n'];
        }
        return $out;
    }
}
