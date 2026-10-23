<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteSupply
{
    private const IN_USE = 'Η προμήθεια χρησιμοποιείται σε συνταγές ή λίστες αγορών — δεν διαγράφεται';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $supply = $this->support->supplies()->find(RouteId::of($args));
        if ($supply === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η προμήθεια δεν βρέθηκε');
        }
        // Count first: the foreign keys from ingredients and shopping_list_entries cascade, so a blind
        // delete would silently erase recipe lines and shopping-list entries.
        if (array_sum($this->support->supplies()->referenceCounts($supply->getId())) > 0) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }
        try {
            $this->support->em()->remove($supply);
            $this->support->flush();
        } catch (ForeignKeyConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }
        return JsonResponse::ok($response, null, 204);
    }
}
