<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\MenuItem;
use Doctrine\ORM\EntityRepository;

class MenuItemsRepository extends EntityRepository
{
	public function persist(MenuItem $menuItem)
	{
        $this->getEntityManager()->persist($menuItem);
       	$this->getEntityManager()->flush();
	}

	public function delete(MenuItem $menuItem)
	{
        $this->getEntityManager()->remove($menuItem);
       	$this->getEntityManager()->flush();
	}

	/**
	 * Active, non-archived items with their translations, section and menu fetch-joined, for the recipe link select.
	 *
	 * @return MenuItem[]
	 */
	public function findActiveWithMenu(): array
	{
		return $this->getEntityManager()->createQuery(
			'SELECT mi, t, l, ms, m FROM ' . MenuItem::class . ' mi
			 JOIN mi.menuSection ms JOIN ms.menu m
			 LEFT JOIN mi.translations t LEFT JOIN t.language l
			 WHERE mi.isActive = true AND mi.isArchived = false
			 ORDER BY mi.id ASC'
		)->getResult();
	}
}
