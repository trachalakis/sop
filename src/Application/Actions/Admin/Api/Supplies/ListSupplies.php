<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Http\JsonResponse;
use Application\Serializers\SupplierSerializer;
use Application\Serializers\SupplyGroupSerializer;
use Application\Serializers\SupplySerializer;
use Domain\Entities\Supplier;
use Domain\Entities\Supply;
use Domain\Entities\SupplyGroup;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ListSupplies
{
    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    /** Everything the supplies page needs; also the page action's `data` prop. */
    public function payload(): array
    {
        $groups = $this->support->groups()->findBy([], ['position' => 'asc', 'name' => 'asc']);
        $counts = $this->support->groups()->countsByGroup();
        $previousPrices = $this->support->supplies()->previousPrices();
        $suppliers = $this->support->suppliers()->findBy([], ['name' => 'asc']);
        $stats = $this->support->suppliers()->statsByPreferred();
        $none = ['preferred' => 0, 'backup' => 0, 'invoices' => 0];

        // Fetch-join so each supply's back-up suppliers come with the supplies in one query.
        $supplies = $this->support->em()
            ->createQuery('SELECT s, b FROM ' . Supply::class . ' s LEFT JOIN s.backupSuppliers b ORDER BY s.name ASC')
            ->getResult();

        return [
            'groups' => array_map(fn(SupplyGroup $g) => SupplyGroupSerializer::toArray($g, $counts[$g->getId()] ?? 0), $groups),
            'supplies' => array_map(fn(Supply $s) => SupplySerializer::toArray($s, $previousPrices[$s->getId()] ?? null), $supplies),
            'suppliers' => array_map(fn(Supplier $s) => SupplierSerializer::toArray($s, $stats[$s->getId()] ?? $none), $suppliers),
            'units' => $this->support->units(),
        ];
    }
}
