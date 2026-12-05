<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Doctrine\ORM\EntityRepository;
use Domain\Entities\Supplier;

class SuppliersRepository extends EntityRepository
{
    public function persist(Supplier $supplier): void
    {
        $this->getEntityManager()->persist($supplier);
        $this->getEntityManager()->flush();
    }

    public function delete(Supplier $supplier): void
    {
        $this->getEntityManager()->remove($supplier);
        $this->getEntityManager()->flush();
    }

    /** @return Supplier[] active suppliers, name-sorted — the list to offer as a choice. */
    public function findActive(): array
    {
        return $this->findBy(['isActive' => true], ['name' => 'ASC']);
    }

    /** @return array<int, array{preferred:int, backup:int, invoices:int}> keyed by supplier id */
    public function statsByPreferred(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT sp.id,
                    (SELECT COUNT(*) FROM supplies s WHERE s.supplier_id = sp.id) AS preferred,
                    (SELECT COUNT(*) FROM supply_backup_suppliers b WHERE b.supplier_id = sp.id) AS backup,
                    (SELECT COUNT(*) FROM invoices i WHERE i.supplier_id = sp.id) AS invoices
             FROM suppliers sp'
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['id']] = ['preferred' => (int) $row['preferred'], 'backup' => (int) $row['backup'], 'invoices' => (int) $row['invoices']];
        }
        return $out;
    }
}
