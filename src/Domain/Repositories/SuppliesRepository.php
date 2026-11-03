<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Supply;
use Doctrine\ORM\EntityRepository;

class SuppliesRepository extends EntityRepository
{
	public function persist(Supply $supply)
	{
        $this->getEntityManager()->persist($supply);
       	$this->getEntityManager()->flush();
	}

	public function delete(Supply $supply)
	{
        $this->getEntityManager()->remove($supply);
       	$this->getEntityManager()->flush();
	}

	/**
	 * Every active supply, ordered by name, with its group fetch-joined (the recipe picker shows the group name).
	 * Inactive supplies are left out so they cannot be picked as new ingredients; lines already on them still cost.
	 *
	 * @return Supply[]
	 */
	public function findActiveWithGroup(): array
	{
		return $this->getEntityManager()
			->createQuery('SELECT s, g FROM ' . Supply::class . ' s JOIN s.supplyGroup g WHERE s.isActive = true ORDER BY s.name ASC, s.id ASC')
			->getResult();
	}

	/**
	 * The price a supply had before its current one, with the date the current one took effect. A history
	 * row means "this price is valid from valid_from", so for each supply the newest row (rn = 1) is the
	 * current price and the one before it (rn = 2) is the previous price. Supplies with a single row have
	 * no previous price and get no entry.
	 *
	 * @return array<int, array{price: float, validFrom: string}> keyed by supply id
	 */
	public function previousPrices(): array
	{
		$rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
			"SELECT supply_id,
			        MAX(price) FILTER (WHERE rn = 2) AS price,
			        to_char(MAX(valid_from) FILTER (WHERE rn = 1) AT TIME ZONE 'Europe/Athens', 'YYYY-MM-DD') AS valid_from
			 FROM (
			     SELECT supply_id, price, valid_from,
			            ROW_NUMBER() OVER (PARTITION BY supply_id ORDER BY valid_from DESC, id DESC) AS rn
			     FROM supply_price_history
			 ) h
			 WHERE rn <= 2
			 GROUP BY supply_id
			 HAVING COUNT(*) = 2"
		);
		$out = [];
		foreach ($rows as $row) {
			$out[(int) $row['supply_id']] = ['price' => (float) $row['price'], 'validFrom' => $row['valid_from']];
		}
		return $out;
	}

	/** @return array{ingredients:int, menuItemIngredients:int, shoppingListEntries:int} rows that reference the supply */
	public function referenceCounts(int $supplyId): array
	{
		$row = $this->getEntityManager()->getConnection()->fetchAssociative(
			'SELECT (SELECT COUNT(*) FROM ingredients WHERE supply_id = :id) AS ingredients,
			        (SELECT COUNT(*) FROM menu_item_ingredients WHERE supply_id = :id) AS menu_item_ingredients,
			        (SELECT COUNT(*) FROM shopping_list_entries WHERE supply_id = :id) AS shopping_list_entries',
			['id' => $supplyId]
		);
		return [
			'ingredients' => (int) $row['ingredients'],
			'menuItemIngredients' => (int) $row['menu_item_ingredients'],
			'shoppingListEntries' => (int) $row['shopping_list_entries'],
		];
	}

	/**
	 * Distinct units the recipe lines on this supply are written in; empty when no recipe uses it.
	 *
	 * @return string[]
	 */
	public function ingredientUnits(int $supplyId): array
	{
		return $this->getEntityManager()->getConnection()->fetchFirstColumn(
			'SELECT DISTINCT unit FROM ingredients WHERE supply_id = :id ORDER BY unit',
			['id' => $supplyId]
		);
	}

	/**
	 * Every active supply with its group, preferred supplier and alternates fetch-joined, for the Shopping Lists
	 * catalogue (one query instead of three lazy loads per supply). Order is the caller's business.
	 *
	 * @return Supply[]
	 */
	public function findActiveForShopping(): array
	{
		return $this->getEntityManager()
			->createQuery('SELECT s, g, p, b FROM ' . Supply::class . ' s JOIN s.supplyGroup g LEFT JOIN s.supplier p LEFT JOIN s.backupSuppliers b WHERE s.isActive = true')
			->getResult();
	}
}
