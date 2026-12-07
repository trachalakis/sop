<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Domain\Entities\ShoppingList;

class ShoppingListsRepository extends EntityRepository
{
    /**
     * One summary row per list, newest date first, for the back-office index. Raw SQL so a year of daily lists is
     * never hydrated: per list its id, date, item count, the Σ of the entries' RECORDED cost (`unit_cost`, the
     * snapshot taken when the list was made — never the supply's current price) × quantity, and whether any line
     * has a null cost. A null cost contributes 0 to `totalCost` (so unknowns are excluded from the sum) but flips
     * `hasUnknown`. An empty list counts 0 items and is not "unknown".
     *
     * @return array{rows: list<array{id: int, date: string, itemCount: int, totalCost: float, hasUnknown: bool}>, total: int}
     */
    public function summaryPage(int $limit, int $offset): array
    {
        $connection = $this->getEntityManager()->getConnection();

        $sql = 'SELECT l.id AS id,
                       l.date AS date,
                       COUNT(e.id) AS item_count,
                       COALESCE(SUM(COALESCE(e.unit_cost, 0) * e.quantity), 0) AS total_cost,
                       COALESCE(bool_or(e.id IS NOT NULL AND e.unit_cost IS NULL), false) AS has_unknown
                FROM shopping_lists l
                LEFT JOIN shopping_list_entries e ON e.shopping_list_id = l.id
                GROUP BY l.id, l.date
                ORDER BY l.date DESC, l.id DESC
                LIMIT :limit OFFSET :offset';

        $result = $connection->executeQuery(
            $sql,
            ['limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]
        );

        $rows = [];
        foreach ($result->fetchAllAssociative() as $r) {
            $rows[] = [
                'id' => (int) $r['id'],
                'date' => (new DateTimeImmutable((string) $r['date']))->format('Y-m-d'),
                'itemCount' => (int) $r['item_count'],
                'totalCost' => (float) $r['total_cost'],
                'hasUnknown' => in_array($r['has_unknown'], [true, 't', '1', 1], true),
            ];
        }

        $total = (int) $connection->executeQuery('SELECT COUNT(*) FROM shopping_lists')->fetchOne();

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * The list with this id and its entries, their supplies and the supplies' preferred suppliers fetch-joined —
     * the detail fetch, mirroring {@see self::findWithEntries()} but keyed on the list id.
     */
    public function findWithEntriesById(int $id): ?ShoppingList
    {
        return $this->getEntityManager()
            ->createQuery(
                'SELECT l, e, s, p FROM ' . ShoppingList::class . ' l LEFT JOIN l.entries e LEFT JOIN e.supply s LEFT JOIN s.supplier p WHERE l.id = :id'
            )
            ->setParameter('id', $id)
            ->getOneOrNullResult();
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
