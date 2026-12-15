<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Domain\Entities\ShoppingList;

class ShoppingListsRepository extends EntityRepository
{
    /**
     * The earliest and the latest day that has a list, as `YYYY-MM-DD`; both null when there is none. The back-office
     * page's day navigation stops at them (or at today).
     *
     * @return array{min: ?string, max: ?string}
     */
    public function dateBounds(): array
    {
        $row = $this->getEntityManager()->getConnection()
            ->fetchAssociative('SELECT MIN(date) AS min, MAX(date) AS max FROM shopping_lists');

        return [
            'min' => $row && $row['min'] !== null ? substr((string) $row['min'], 0, 10) : null,
            'max' => $row && $row['max'] !== null ? substr((string) $row['max'], 0, 10) : null,
        ];
    }

    public function persist(ShoppingList $shoppingList): void
    {
        $this->getEntityManager()->persist($shoppingList);
        $this->getEntityManager()->flush();
    }

    public function findByDate(DateTimeImmutable $date): ?ShoppingList
    {
        return $this->findOneBy(['date' => new DateTimeImmutable($date->format('Y-m-d'))]);
    }

    /** The list for this date with its entries, their supplies and the supplies' preferred suppliers fetch-joined. */
    public function findWithEntries(DateTimeImmutable $date): ?ShoppingList
    {
        return $this->getEntityManager()
            ->createQuery(
                'SELECT l, e, s, p FROM ' . ShoppingList::class . ' l LEFT JOIN l.entries e LEFT JOIN e.supply s LEFT JOIN s.supplier p WHERE l.date = :date'
            )
            ->setParameter('date', new DateTimeImmutable($date->format('Y-m-d')), Types::DATE_IMMUTABLE)
            ->getOneOrNullResult();
    }
}
