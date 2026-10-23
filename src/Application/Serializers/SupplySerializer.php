<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Supplier;
use Domain\Entities\Supply;

final class SupplySerializer
{
    /** @param array{price: float, validFrom: string}|null $previousPrice from SuppliesRepository::previousPrices() */
    public static function toArray(Supply $supply, ?array $previousPrice): array
    {
        // Back-ups are listed by supplier name (the id breaks ties), matching the suppliers list.
        $backups = $supply->getBackupSuppliers()->toArray();
        usort($backups, fn(Supplier $a, Supplier $b) => [mb_strtolower($a->getName()), $a->getId()] <=> [mb_strtolower($b->getName()), $b->getId()]);
        $backupIds = array_map(fn(Supplier $s) => $s->getId(), $backups);
        return [
            'id' => $supply->getId(),
            'name' => $supply->getName(),
            'note' => $supply->getNote(),
            'groupId' => $supply->getSupplyGroup()->getId(),
            'unit' => $supply->getPriceUnit(),
            'price' => $supply->getPrice(),
            'vatRate' => $supply->getVatRate(),
            'baseUnit' => $supply->getBaseUnit(),
            'baseQuantity' => $supply->getBaseQuantity(),
            'isActive' => $supply->getIsActive(),
            'supplierId' => $supply->getSupplier()?->getId(),
            'backupSupplierIds' => $backupIds,
            'previousPrice' => $previousPrice,
        ];
    }
}
