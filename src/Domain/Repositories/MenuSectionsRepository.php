<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Menu;
use Domain\Entities\MenuSection;
use Doctrine\ORM\EntityRepository;

class MenuSectionsRepository extends EntityRepository
{
	public function persist(MenuSection $menuSection)
	{
		$this->getEntityManager()->persist($menuSection);
	   	$this->getEntityManager()->flush();
	}

	public function delete(MenuSection $menuSection)
	{
		$this->getEntityManager()->remove($menuSection);
	   	$this->getEntityManager()->flush();
	}

	/** Loads every collection MenuSerializer::detail reads, in four fetch-joined queries, so serializing triggers no lazy loads. */
	public function primeForMenu(Menu $menu): void
	{
		$em = $this->getEntityManager();
		$em->createQuery('SELECT s, t, p, g, c, i FROM Domain\Entities\MenuSection s LEFT JOIN s.translations t LEFT JOIN s.printers p LEFT JOIN s.optionGroups g LEFT JOIN g.choices c LEFT JOIN s.menuItems i WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT i, t FROM Domain\Entities\MenuItem i JOIN i.menuSection s LEFT JOIN i.translations t WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT i, p FROM Domain\Entities\MenuItem i JOIN i.menuSection s LEFT JOIN i.printers p WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT i, g, c FROM Domain\Entities\MenuItem i JOIN i.menuSection s LEFT JOIN i.optionGroups g LEFT JOIN g.choices c WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();
	}
}