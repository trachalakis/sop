<?php

declare(strict_types=1);

namespace Application\Actions\ShoppingListsApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Serializers\ShoppingListSerializer;
use DateTimeInterface;
use Domain\Entities\ShoppingListEntry;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\ShoppingListsRepository;
use Domain\Repositories\SuppliersRepository;
use Domain\Repositories\SuppliesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /shopping-lists-app/api/data` (spec 2026-11-04): everything the Shopping Lists screen draws, for the ACTIVE
 * list - today's before 12:00 Athens, tomorrow's from 12:00 ({@see ShoppingListSupport::activeDate()}).
 *
 * {@see self::payload()} is the one builder: first paint, the refetch after a 409 rollover and every save answer
 * it, so they cannot disagree. One `$now` per request decides the active date, its weekday (the delivery hints)
 * and `serverNow`. The grouping, delivery and estimate rules live in {@see ShoppingListSerializer}.
 *
 * A date with no saved list yet is an empty list (`entries: []`, `note: ''`); nothing is created by a read.
 */
final class ListData
{
    public function __construct(
        private ShoppingListsRepository $lists,
        private SuppliesRepository $supplies,
        private SuppliersRepository $suppliers,
        private PrintersRepository $printers,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    public function payload(?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? ShoppingListSupport::now());
        $date = ShoppingListSupport::activeDate($now);

        $list = $this->lists->findWithEntries($date);
        /** @var ShoppingListEntry[] $entries */
        $entries = $list === null ? [] : $list->getEntries()->toArray();
        usort($entries, fn(ShoppingListEntry $a, ShoppingListEntry $b): int => $a->getId() <=> $b->getId());
        $grouped = ShoppingListSerializer::groups($entries, $date);

        $supplies = $this->supplies->findActiveForShopping();
        $preferredCounts = [];
        foreach ($supplies as $supply) {
            $preferred = $supply->getSupplier();
            if ($preferred !== null) {
                $preferredCounts[$preferred->getId()] = ($preferredCounts[$preferred->getId()] ?? 0) + 1;
            }
        }

        return [
            'activeDate' => $date->format('Y-m-d'),
            'dateLabel' => ShoppingListSerializer::dateLabel($date),
            'relative' => ShoppingListSupport::relative($now),
            'serverNow' => HoursSupport::iso($now),
            'list' => [
                'note' => $list?->getNotes() ?? '',
                'entries' => array_map(fn(ShoppingListEntry $e): array => [
                    'supplyId' => $e->getSupply()->getId(),
                    'quantity' => $e->getQuantity(),
                ], $entries),
            ],
            'groups' => $grouped['groups'],
            'estimateTotal' => $grouped['estimateTotal'],
            'catalogue' => ShoppingListSerializer::catalogue($supplies),
            'suppliers' => ShoppingListSerializer::suppliers($this->suppliers->findAll(), $preferredCounts),
            'printers' => array_map(fn($p): array => ['id' => $p->getId(), 'name' => $p->getName()], $this->printers->findActiveUtility()),
        ];
    }
}
