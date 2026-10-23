<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\SupplyGroup;
use Doctrine\ORM\EntityRepository;

class SupplyGroupsRepository extends EntityRepository
{
	public function persist(SupplyGroup $supplyGroup)
	{
        $this->getEntityManager()->persist($supplyGroup);
       	$this->getEntityManager()->flush();
	}

	public function delete(SupplyGroup $supplyGroup)
	{
        $this->getEntityManager()->remove($supplyGroup);
       	$this->getEntityManager()->flush();
	}

	/** @return array<int, int> supply count keyed by group id (groups without supplies are absent) */
	public function countsByGroup(): array
	{
		$rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
			'SELECT supply_group_id, COUNT(*) AS n FROM supplies GROUP BY supply_group_id'
		);
		$out = [];
		foreach ($rows as $row) {
			$out[(int) $row['supply_group_id']] = (int) $row['n'];
		}
		return $out;
	}
}
