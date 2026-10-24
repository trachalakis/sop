<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Staff;

use Application\Http\JsonResponse;
use Application\Serializers\PermissionRowSerializer;
use Application\Serializers\PersonSerializer;
use Application\Serializers\RoleRefSerializer;
use Application\Services\PermissionCatalog;
use Domain\Entities\Role;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ListStaff
{
    public function __construct(private StaffApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    /** Everything the staff page needs; also the page action's `data` prop. */
    public function payload(): array
    {
        // Fetch-join so every person's roles come with the people in one query.
        /** @var User[] $users */
        $users = $this->support->em()
            ->createQuery('SELECT u, r FROM ' . User::class . ' u LEFT JOIN u.roles r')
            ->getResult();
        $activity = $this->support->activity();
        $blockers = $this->support->blockersByUser();
        $none = ['scans' => 0, 'shifts' => 0, 'orders' => 0, 'tokens' => 0];

        $people = array_map(
            fn(User $u) => PersonSerializer::toArray($u, $activity[$u->getId()] ?? null, $blockers[$u->getId()] ?? $none),
            $users
        );
        // Names and labels are Greek: compare with the el_GR collation so an accented capital (Άννα) sorts with
        // its unaccented letter instead of after every plain one.
        $text = $this->textComparison();

        // Active people first, then by name (id breaks ties so the order is stable).
        usort($people, fn(array $a, array $b) => ($b['isActive'] <=> $a['isActive'])
            ?: $text($a['name'], $b['name'])
            ?: $a['id'] <=> $b['id']);

        $counts = $this->support->peopleCounts();
        $roles = array_map(
            fn(Role $r) => RoleRefSerializer::toArray($r, $counts[$r->getId()] ?? 0),
            $this->support->roles()->findAll()
        );
        usort($roles, fn(array $a, array $b) => $text($a['label'], $b['label']) ?: $a['id'] <=> $b['id']);

        $groupOrder = array_flip(PermissionCatalog::groups());
        $groupRank = fn(array $row) => $groupOrder[$row['group']] ?? count($groupOrder);
        $permissions = array_map(
            fn(UserPermission $p) => PermissionRowSerializer::toArray($p),
            $this->support->permissions()->findAll()
        );
        usort($permissions, fn(array $a, array $b) => ($groupRank($a) <=> $groupRank($b))
            ?: $text($a['label'], $b['label'])
            ?: $a['id'] <=> $b['id']);

        $active = count(array_filter($people, fn(array $p) => $p['isActive']));
        $onShift = count(array_filter($people, fn(array $p) => $p['isActive'] && $p['lastActive']['onShift']));

        return [
            'people' => $people,
            'roles' => $roles,
            'permissions' => $permissions,
            'summary' => ['active' => $active, 'onShift' => $onShift, 'inactive' => count($people) - $active],
        ];
    }

    /** @return callable(string, string): int */
    private function textComparison(): callable
    {
        $collator = class_exists(\Collator::class) ? \Collator::create('el_GR') : null;
        if ($collator === null) {
            // Without intl: byte order on the lower-cased text, so Greek accents sort apart, but it still runs.
            return fn(string $a, string $b): int => strcmp(mb_strtolower($a), mb_strtolower($b));
        }
        return fn(string $a, string $b): int => (int) $collator->compare($a, $b);
    }
}
