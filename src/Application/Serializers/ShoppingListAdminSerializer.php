<?php

declare(strict_types=1);

namespace Application\Serializers;

use DateTimeImmutable;
use Domain\Entities\ShoppingList;
use Domain\Entities\Supplier;

/**
 * The back-office (read-only) Shopping Lists payload shapes (spec 2026-12-07). The office's historical view over the
 * same `ShoppingList`/`ShoppingListEntry` data the buying app writes — but priced at the entry's RECORDED
 * `unit_cost` (the snapshot taken when the list was made), NOT the supply's current price. This is the single owner
 * of the two rules the screen leans on:
 *
 *  - **Grouping**: a line goes under its supply's PREFERRED supplier (`Supply::getSupplier()`); a supply with none
 *    goes under the single "No supplier" group (`supplierId: null`), listed last — the buying app's layout, reusing
 *    its {@see ShoppingListSerializer::NO_SUPPLIER_NAME}.
 *  - **Historical pricing & unknowns**: a line's `unitCost`/`lineTotal` are the entry's recorded `unitCost` (and
 *    `unitCost × quantity`), or **null** when the cost was never recorded. A null line is EXCLUDED from the
 *    subtotal/total (the money shown is "Σ of the known lines") and flips `hasUnknown`, so a "—" on screen is
 *    visible as a "≥" estimate.
 *
 * It reuses the buying app serializer's small pure helpers ({@see ShoppingListSerializer::money()} /
 * {@see ShoppingListSerializer::dateLabel()}) but NOT its current-price `lineEstimate`.
 */
final class ShoppingListAdminSerializer
{
    /**
     * One index row from a {@see \Domain\Repositories\ShoppingListsRepository::summaryPage()} row.
     *
     * @param array{id: int, date: string, itemCount: int, totalCost: float, hasUnknown: bool} $row
     * @return array{id: int, date: string, dateLabel: string, itemCount: int, totalCost: float, hasUnknown: bool}
     */
    public static function indexRow(array $row): array
    {
        $date = new DateTimeImmutable($row['date']);

        return [
            'id' => $row['id'],
            'date' => $date->format('Y-m-d'),
            'dateLabel' => ShoppingListSerializer::dateLabel($date),
            'itemCount' => $row['itemCount'],
            'totalCost' => ShoppingListSerializer::money($row['totalCost']),
            'hasUnknown' => $row['hasUnknown'],
        ];
    }

    /**
     * The detail of one list: its entries grouped by preferred supplier (null-preferred last), priced at the
     * recorded `unitCost`.
     *
     * @return array<string, mixed>
     */
    public static function detail(ShoppingList $list): array
    {
        /** @var array<string, array{supplier: ?Supplier, items: list<array<string, mixed>>}> $buckets */
        $buckets = [];
        foreach ($list->getEntries() as $entry) {
            $supply = $entry->getSupply();
            $supplier = $supply->getSupplier();
            $key = $supplier === null ? 'none' : 's' . $supplier->getId();
            $buckets[$key] ??= ['supplier' => $supplier, 'items' => []];

            $quantity = $entry->getQuantity();
            $unitCost = $entry->getUnitCost();
            $buckets[$key]['items'][] = [
                'supplyId' => $supply->getId(),
                'name' => $supply->getName(),
                'note' => $supply->getNote(),
                'unit' => $supply->getPriceUnit(),
                'quantity' => $quantity,
                'unitCost' => $unitCost === null ? null : ShoppingListSerializer::money($unitCost),
                'lineTotal' => $unitCost === null ? null : ShoppingListSerializer::money($unitCost * $quantity),
            ];
        }

        $groups = [];
        foreach ($buckets as $bucket) {
            $items = $bucket['items'];
            usort($items, fn(array $a, array $b): int => self::compare($a['name'], $b['name']));
            $supplier = $bucket['supplier'];
            $lineTotals = array_column($items, 'lineTotal');
            $groups[] = [
                'supplierId' => $supplier?->getId(),
                'supplierName' => $supplier?->getName() ?? ShoppingListSerializer::NO_SUPPLIER_NAME,
                'items' => $items,
                'count' => count($items),
                'subtotal' => self::sumKnown($lineTotals),
                'hasUnknown' => in_array(null, $lineTotals, true),
            ];
        }

        // Named suppliers by name, "No supplier" last.
        usort($groups, function (array $a, array $b): int {
            if (($a['supplierId'] === null) !== ($b['supplierId'] === null)) {
                return $a['supplierId'] === null ? 1 : -1;
            }

            return self::compare($a['supplierName'], $b['supplierName']);
        });

        $allLineTotals = array_merge(...array_map(fn(array $g): array => array_column($g['items'], 'lineTotal'), $groups));
        $date = $list->getDate();

        return [
            'id' => $list->getId(),
            'date' => $date->format('Y-m-d'),
            'dateLabel' => ShoppingListSerializer::dateLabel($date),
            'notes' => $list->getNotes(),
            'groups' => $groups,
            'total' => self::sumKnown($allLineTotals),
            'hasUnknown' => in_array(null, $allLineTotals, true),
        ];
    }

    /** Σ of the non-null line totals, rounded to cents. */
    private static function sumKnown(array $lineTotals): float
    {
        return ShoppingListSerializer::money(array_sum(array_filter($lineTotals, fn($v): bool => $v !== null)));
    }

    private static function compare(string $a, string $b): int
    {
        return mb_strtolower($a) <=> mb_strtolower($b);
    }
}
