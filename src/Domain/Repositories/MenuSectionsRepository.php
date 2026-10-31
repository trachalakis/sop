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
	 * This menu's sections in the order the printers matrix draws them, with everything that matrix reads already
	 * loaded: their names, their items, and each item's printers.
	 *
	 * Three fetch-joined queries whatever the menu holds, and they are three rather than one because translations
	 * and items are two collections of the same root: joining both would multiply the live `Pass` category's 285
	 * items by its languages. Without them, the matrix costs a query per item -- CategoryRouting reads routing off
	 * the item table, the only one that routes, and MenuItem::$printers is lazy.
	 *
	 * @return MenuSection[]
	 */
	public function routingRowsFor(Menu $menu): array
	{
		$em = $this->getEntityManager();
		$sections = $em->createQuery('SELECT s, t FROM Domain\Entities\MenuSection s LEFT JOIN s.translations t WHERE s.menu = :menu ORDER BY s.position ASC, s.id ASC')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT s, i FROM Domain\Entities\MenuSection s LEFT JOIN s.menuItems i WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT i, p FROM Domain\Entities\MenuItem i JOIN i.menuSection s LEFT JOIN i.printers p WHERE s.menu = :menu')
			->setParameter('menu', $menu)->getResult();

		return $sections;
	}

	/**
	 * The same, for every section OUTSIDE this menu: apply-all's candidate targets, which it matches by name.
	 *
	 * `menu_sections.menu_id` is NOT NULL and single-valued, so "outside this menu" is a total complement and no
	 * section can be both a source and a target (spec 2026-10-30-printers-page-design 1.5).
	 *
	 * @return MenuSection[]
	 */
	public function routingRowsOutside(Menu $menu): array
	{
		$em = $this->getEntityManager();
		$sections = $em->createQuery('SELECT s, t FROM Domain\Entities\MenuSection s LEFT JOIN s.translations t WHERE s.menu <> :menu ORDER BY s.position ASC, s.id ASC')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT s, i FROM Domain\Entities\MenuSection s LEFT JOIN s.menuItems i WHERE s.menu <> :menu')
			->setParameter('menu', $menu)->getResult();
		$em->createQuery('SELECT i, p FROM Domain\Entities\MenuItem i JOIN i.menuSection s LEFT JOIN i.printers p WHERE s.menu <> :menu')
			->setParameter('menu', $menu)->getResult();

		return $sections;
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