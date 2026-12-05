<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Supplier;

final class SupplierSerializer
{
    /** @param array{preferred:int, backup:int, invoices:int} $stats from SuppliersRepository::statsByPreferred() */
    public static function toArray(Supplier $supplier, array $stats): array
    {
        return [
            'id' => $supplier->getId(),
            'name' => $supplier->getName(),
            'contactPerson' => $supplier->getContactPerson(),
            'telephone' => $supplier->getTelephoneNumber(),
            'email' => $supplier->getEmail(),
            'deliveryDays' => $supplier->getDeliveryDays(),
            'note' => $supplier->getNote(),
            'isActive' => $supplier->getIsActive(),
            'preferredCount' => $stats['preferred'],
            'backupCount' => $stats['backup'],
            'invoiceCount' => $stats['invoices'],
        ];
    }
}
