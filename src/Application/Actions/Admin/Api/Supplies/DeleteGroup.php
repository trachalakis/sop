<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteGroup
{
    private const NOT_EMPTY = 'Η κατηγορία έχει προμήθειες — μετακινήστε ή διαγράψτε τες πρώτα';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $group = $this->support->groups()->find((int) ($args['id'] ?? 0));
        if ($group === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        // Count first, in SQL (the in-memory collection may be stale): deleting a group that still has
        // supplies would either fail on the foreign key or orphan them.
        if (($this->support->groups()->countsByGroup()[$group->getId()] ?? 0) > 0) {
            return JsonResponse::error($response, 409, 'conflict', self::NOT_EMPTY);
        }
        $this->support->em()->remove($group);
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
