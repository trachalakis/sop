<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Staff;

use Application\Http\JsonResponse;
use Application\Serializers\PersonSerializer;
use Domain\Entities\User;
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
        $text = StaffApiSupport::textComparison();

        // Active people first, then by name (id breaks ties so the order is stable).
        usort($people, fn(array $a, array $b) => ($b['isActive'] <=> $a['isActive'])
            ?: $text($a['name'], $b['name'])
            ?: $a['id'] <=> $b['id']);

        return [
            'people' => $people,
            'roles' => $this->support->rolesPayload(),
            'permissions' => $this->support->permissionsPayload(),
            'summary' => StaffApiSupport::summary($users, $activity),
        ];
    }
}
