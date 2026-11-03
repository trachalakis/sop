<?php

declare(strict_types=1);

namespace Application\Serializers;

use DateTimeImmutable;
use Domain\Entities\ShoppingListEntry;
use Domain\Entities\Supplier;
use Domain\Entities\Supply;
use Domain\Entities\SupplyGroup;

/**
 * The Shopping Lists payload's shapes (spec 2026-11-04). This is the one owner of the three rules the screen
 * leans on, so the page, the refetch and every save answer cannot disagree:
 *
 *  - **Grouping**: a line goes under its supply's PREFERRED supplier (`Supply::getSupplier()`); a supply with none
 *    goes under the single "No supplier" group (`supplierId: null`), listed last.
 *  - **Delivery hint**: the supplier's `deliveryDays` (ISO weekdays, Monday = 1) against the weekday of the list's
 *    date. No days (null or `[]`) -> `collect` (we fetch it ourselves); the weekday is among them -> `delivers`;
 *    otherwise -> `closed` and the days it does deliver are named. A line with no supplier has `none`.
 *  - **Estimate**: lastPrice x quantity, rounded to cents PER LINE, a group is the sum of its rounded lines and the
 *    total the sum of the groups - so the figures on screen always add up.
 */
final class ShoppingListSerializer
{
    public const DELIVERY_NONE = 'none';
    public const DELIVERY_COLLECT = 'collect';
    public const DELIVERY_DELIVERS = 'delivers';
    public const DELIVERY_CLOSED = 'closed';

    public const NO_SUPPLIER_NAME = 'Χωρίς προμηθευτή';

    private const WEEKDAYS = [1 => 'Δευτέρα', 2 => 'Τρίτη', 3 => 'Τετάρτη', 4 => 'Πέμπτη', 5 => 'Παρασκευή', 6 => 'Σάββατο', 7 => 'Κυριακή'];
    private const MONTHS = [1 => 'Ιανουαρίου', 2 => 'Φεβρουαρίου', 3 => 'Μαρτίου', 4 => 'Απριλίου', 5 => 'Μαΐου', 6 => 'Ιουνίου',
        7 => 'Ιουλίου', 8 => 'Αυγούστου', 9 => 'Σεπτεμβρίου', 10 => 'Οκτωβρίου', 11 => 'Νοεμβρίου', 12 => 'Δεκεμβρίου'];

    public static function money(float $amount): float
    {
        return round($amount, 2);
    }

    /** "Πέμπτη 5 Νοεμβρίου" */
    public static function dateLabel(DateTimeImmutable $date): string
    {
        return sprintf('%s %d %s', self::WEEKDAYS[(int) $date->format('N')], (int) $date->format('j'), self::MONTHS[(int) $date->format('n')]);
    }

    /** @return array{kind: string, text: string} */
    public static function delivery(?Supplier $supplier, DateTimeImmutable $date): array
    {
        if ($supplier === null) {
            return ['kind' => self::DELIVERY_NONE, 'text' => ''];
        }

        $days = self::deliveryDays($supplier);
        if ($days === []) {
            return ['kind' => self::DELIVERY_COLLECT, 'text' => 'Παραλαβή από εμάς'];
        }

        $weekday = (int) $date->format('N');
        if (in_array($weekday, $days, true)) {
            return ['kind' => self::DELIVERY_DELIVERS, 'text' => sprintf('Παραδίδει %s %s', self::WEEKDAYS[$weekday], $date->format('d/m'))];
        }

        $names = array_map(fn(int $day): string => self::WEEKDAYS[$day], $days);

        return ['kind' => self::DELIVERY_CLOSED, 'text' => sprintf('Δεν παραδίδει %s · παραδίδει: %s', self::WEEKDAYS[$weekday], implode(', ', $names))];
    }

    /** The supplier's valid ISO weekdays, ascending and unique. */
    public static function deliveryDays(Supplier $supplier): array
    {
        $days = [];
        foreach ($supplier->getDeliveryDays() as $day) {
            if (is_numeric($day) && (int) $day >= 1 && (int) $day <= 7) {
                $days[(int) $day] = (int) $day;
            }
        }
        ksort($days);

        return array_values($days);
    }

    /**
     * @param ShoppingListEntry[] $entries
     * @return array{groups: list<array<string, mixed>>, estimateTotal: float}
     */
    public static function groups(array $entries, DateTimeImmutable $date): array
    {
        /** @var array<string, array{supplier: ?Supplier, items: list<array<string, mixed>>}> $buckets */
        $buckets = [];
        foreach ($entries as $entry) {
            $supply = $entry->getSupply();
            $supplier = $supply->getSupplier();
            $key = $supplier === null ? 'none' : 's' . $supplier->getId();
            $buckets[$key] ??= ['supplier' => $supplier, 'items' => []];

            $quantity = $entry->getQuantity();
            $buckets[$key]['items'][] = [
                'supplyId' => $supply->getId(),
                'name' => $supply->getName(),
                'note' => $supply->getNote(),
                'unit' => $supply->getPriceUnit(),
                'quantity' => $quantity,
                'lastPrice' => $supply->getPrice(),
                'lineEstimate' => self::money($supply->getPrice() * $quantity),
            ];
        }

        $groups = [];
        foreach ($buckets as $bucket) {
            $items = $bucket['items'];
            usort($items, fn(array $a, array $b): int => self::compare($a['name'], $b['name']));
            $supplier = $bucket['supplier'];
            $groups[] = [
                'supplierId' => $supplier?->getId(),
                'supplierName' => $supplier?->getName() ?? self::NO_SUPPLIER_NAME,
                'delivery' => self::delivery($supplier, $date),
                'items' => $items,
                'count' => count($items),
                'estimate' => self::money(array_sum(array_column($items, 'lineEstimate'))),
            ];
        }

        // Named suppliers by name, "No supplier" last.
        usort($groups, function (array $a, array $b): int {
            if (($a['supplierId'] === null) !== ($b['supplierId'] === null)) {
                return $a['supplierId'] === null ? 1 : -1;
            }

            return self::compare($a['supplierName'], $b['supplierName']);
        });

        return ['groups' => $groups, 'estimateTotal' => self::money(array_sum(array_column($groups, 'estimate')))];
    }

    /**
     * @param Supply[] $supplies active supplies only, with their group
     * @return list<array<string, mixed>>
     */
    public static function catalogue(array $supplies): array
    {
        /** @var array<int, array{group: SupplyGroup, supplies: list<Supply>}> $byGroup */
        $byGroup = [];
        foreach ($supplies as $supply) {
            $group = $supply->getSupplyGroup();
            $byGroup[$group->getId()] ??= ['group' => $group, 'supplies' => []];
            $byGroup[$group->getId()]['supplies'][] = $supply;
        }

        usort($byGroup, fn(array $a, array $b): int => [$a['group']->getPosition(), self::lower($a['group']->getName())]
            <=> [$b['group']->getPosition(), self::lower($b['group']->getName())]);

        $out = [];
        foreach ($byGroup as $bucket) {
            $rows = $bucket['supplies'];
            usort($rows, fn(Supply $a, Supply $b): int => self::compare($a->getName(), $b->getName()));
            $out[] = [
                'groupId' => $bucket['group']->getId(),
                'groupName' => $bucket['group']->getName(),
                'supplies' => array_map(self::supplyRow(...), $rows),
            ];
        }

        return $out;
    }

    private static function supplyRow(Supply $supply): array
    {
        $preferred = $supply->getSupplier();
        $alternates = array_map(fn(Supplier $s): string => $s->getName(), $supply->getBackupSuppliers()->toArray());
        usort($alternates, fn(string $a, string $b): int => self::compare($a, $b));

        return [
            'id' => $supply->getId(),
            'name' => $supply->getName(),
            'unit' => $supply->getPriceUnit(),
            'lastPrice' => $supply->getPrice(),
            'preferredSupplierId' => $preferred?->getId(),
            'preferredSupplierName' => $preferred?->getName(),
            'alternates' => $alternates,
            'note' => $supply->getNote(),
        ];
    }

    /**
     * @param Supplier[] $suppliers
     * @param array<int, int> $preferredCounts active supplies naming the supplier as preferred, by supplier id
     * @return list<array<string, mixed>>
     */
    public static function suppliers(array $suppliers, array $preferredCounts): array
    {
        usort($suppliers, fn(Supplier $a, Supplier $b): int => self::compare($a->getName(), $b->getName()));

        return array_map(fn(Supplier $s): array => [
            'id' => $s->getId(),
            'name' => $s->getName(),
            'contact' => $s->getContactPerson(),
            'phone' => $s->getTelephoneNumber(),
            'email' => $s->getEmail(),
            'deliveryDays' => self::deliveryDays($s),
            'note' => $s->getNote(),
            'preferredCount' => $preferredCounts[$s->getId()] ?? 0,
        ], $suppliers);
    }

    private static function lower(string $s): string
    {
        return mb_strtolower($s);
    }

    private static function compare(string $a, string $b): int
    {
        return self::lower($a) <=> self::lower($b);
    }
}
