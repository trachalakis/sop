<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Doctrine\ORM\EntityRepository;
use Domain\Entities\VatRate;

/** The VAT rates, in the order the owner listed them. Write through `Application\Services\Settings\VatRates`. */
class VatRatesRepository extends EntityRepository
{
    /** @return VatRate[] by position, then id */
    public function ordered(): array
    {
        return $this->findBy([], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * How many menu items name each rate; rates no item names are absent.
     *
     * @return array<int, int> rate id => items
     */
    public function itemCounts(): array
    {
        $rows = $this->getEntityManager()->getConnection()
            ->fetchAllAssociative('SELECT vat_rate_id AS id, COUNT(*) AS n FROM menu_items WHERE vat_rate_id IS NOT NULL GROUP BY vat_rate_id');
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['id']] = (int) $row['n'];
        }

        return $counts;
    }
}
