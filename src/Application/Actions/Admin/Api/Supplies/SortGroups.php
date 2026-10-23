<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SortGroups
{
    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        if ($ids === null) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ακέραιων ids');
        }
        $byId = [];
        foreach ($this->support->groups()->findBy([], ['position' => 'ASC', 'id' => 'ASC']) as $group) {
            $byId[$group->getId()] = $group;
        }
        // Payload order first (unknown ids ignored), then every group the payload omitted in its current order,
        // so a stale client list can never drop or duplicate a group.
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        foreach ($byId as $group) {
            $ordered[] = $group;
        }
        $position = 1;
        foreach ($ordered as $group) {
            $group->setPosition($position++);
        }
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
