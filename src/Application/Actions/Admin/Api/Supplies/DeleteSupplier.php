<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteSupplier
{
    private const HAS_INVOICES = 'Ο προμηθευτής έχει τιμολόγια — δεν διαγράφεται';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $supplier = $this->support->suppliers()->find((int) ($args['id'] ?? 0));
        if ($supplier === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Ο προμηθευτής δεν βρέθηκε');
        }
        // Invoices reference the supplier with ON DELETE RESTRICT; refuse up front with a clear message.
        $stats = $this->support->suppliers()->statsByPreferred()[$supplier->getId()] ?? null;
        if (($stats['invoices'] ?? 0) > 0) {
            return JsonResponse::error($response, 409, 'conflict', self::HAS_INVOICES);
        }
        // The database does the rest: supplies.supplier_id is SET NULL, supply_backup_suppliers rows CASCADE.
        $this->support->em()->remove($supplier);
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
