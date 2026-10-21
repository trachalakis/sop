<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Table;
use Doctrine\ORM\EntityRepository;

class TablesRepository extends EntityRepository
{
	public function persist(?Table $table = null)
	{
		if ($table !== null) {
			$this->getEntityManager()->persist($table);
		}
		$this->getEntityManager()->flush();
	}

	public function delete(Table $table)
	{
		$this->getEntityManager()->remove($table);
	   	$this->getEntityManager()->flush();
	}

	/** @return Table[] ordered by position, then id */
	public function findAllOrdered(): array
	{
		return $this->findBy([], ['position' => 'asc', 'id' => 'asc']);
	}

	public function nextPosition(): int
	{
		$max = $this->getEntityManager()->createQueryBuilder()
			->select('MAX(t.position)')
			->from(Table::class, 't')
			->getQuery()
			->getSingleScalarResult();

		return ((int) $max) + 1;
	}

	public function existsWithName(string $name, ?int $exceptId = null): bool
	{
		$qb = $this->getEntityManager()->createQueryBuilder()
			->select('COUNT(t.id)')
			->from(Table::class, 't')
			->where('LOWER(t.name) = LOWER(:name)')
			->setParameter('name', $name);
		if ($exceptId !== null) {
			$qb->andWhere('t.id <> :id')->setParameter('id', $exceptId);
		}

		return ((int) $qb->getQuery()->getSingleScalarResult()) > 0;
	}
}
