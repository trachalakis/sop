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
	 * The newest price-history row per supply. History rows hold the price that was replaced, so the
	 * newest one is the supply's previous price.
	 *
	 * @return array<int, array{price: float, validFrom: string}> keyed by supply id
	 */
	public function previousPrices(): array
	{
		$rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
			"SELECT supply_id, price, to_char(valid_from, 'YYYY-MM-DD') AS valid_from
			 FROM (
			     SELECT supply_id, price, valid_from,
			            ROW_NUMBER() OVER (PARTITION BY supply_id ORDER BY valid_from DESC, id DESC) AS rn
			     FROM supply_price_history
			 ) h
			 WHERE rn = 1"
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
}
