<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Menu;
use Domain\Entities\MenuSection;
use Domain\Entities\Order;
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

	/**
	 * Loads the item-printer collections of ONE section, for an endpoint that answers with a single section and so
	 * does not prime the whole menu.
	 *
	 * MenuSectionSerializer reads the section's real routes from its items (spec 2026-10-30 1.5), and
	 * MenuItem::$printers is lazy: without this, serializing the largest live section initialises 55 collections,
	 * one SELECT each, so a category rename cost about 56 queries where it used to cost 2. One query instead,
	 * whatever the section holds.
	 */
	public function primePrintersForSection(MenuSection $section): void
	{
		$this->getEntityManager()->createQuery(
			'SELECT i, p FROM Domain\Entities\MenuItem i LEFT JOIN i.printers p WHERE i.menuSection = :section'
		)->setParameter('section', $section)->getResult();
	}

	/**
	 * The active sections of a menu, in position order, each with its default printer list already loaded.
	 *
	 * The floor's menu queries ask every item for its EFFECTIVE printers (spec 2026-11-01-routing-moves-to-menu-admin-design
	 * 1.3), and an item with none of its own reads its section's list, which is a lazy collection: one SELECT per
	 * section, so an uncached menu paid one more per category. Joined here it is none - the list rides on the query
	 * that already loads the sections. Same filter and order as the `findBy` this replaces, plus the id as a
	 * tie-break so two sections at one position come back in the same order every time.
	 *
	 * @return MenuSection[]
	 */
	public function findActiveWithPrinters(Menu $menu): array
	{
		return $this->getEntityManager()->createQuery(
			'SELECT s, p FROM Domain\Entities\MenuSection s LEFT JOIN s.printers p WHERE s.isActive = true AND s.menu = :menu ORDER BY s.position ASC, s.id ASC'
		)->setParameter('menu', $menu)->getResult();
	}

	/**
	 * Loads the default printer list of every section the order's entries came from, in one query.
	 *
	 * `order(id:)` reaches each entry's item and, for an item with no printers of its own, that item's section and then
	 * the section's lazy list: measured at one more SELECT per distinct section. This makes it one in all, whatever
	 * the number of sections: the sections are in the identity map with their lists loaded before any item asks.
	 */
	public function primePrintersForOrder(Order $order): void
	{
		$this->getEntityManager()->createQuery(
			'SELECT s, p FROM Domain\Entities\MenuSection s LEFT JOIN s.printers p WHERE s.id IN ('
			. 'SELECT IDENTITY(i.menuSection) FROM Domain\Entities\OrderEntry e JOIN e.menuItem i WHERE e.order = :order)'
		)->setParameter('order', $order)->getResult();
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