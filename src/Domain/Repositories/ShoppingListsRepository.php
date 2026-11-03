<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Domain\Entities\ShoppingList;

class ShoppingListsRepository extends EntityRepository
{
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
