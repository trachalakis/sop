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
        $backupIds = array_map(fn(Supplier $s) => $s->getId(), $supply->getBackupSuppliers()->toArray());
        sort($backupIds);
        return [
            'id' => $supply->getId(),
            'name' => $supply->getName(),
            'note' => $supply->getNote(),
            'groupId' => $supply->getSupplyGroup()->getId(),
            'unit' => $supply->getPriceUnit(),
            'price' => $supply->getPrice(),
            'vatRate' => $supply->getVatRate(),
            'isActive' => $supply->getIsActive(),
            'supplierId' => $supply->getSupplier()?->getId(),
            'backupSupplierIds' => $backupIds,
            'previousPrice' => $previousPrice,
        ];
    }
}
