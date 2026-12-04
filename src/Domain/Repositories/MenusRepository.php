<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Menu;
use Doctrine\ORM\EntityRepository;

class MenusRepository extends EntityRepository
{
	public function persist(Menu $menu)
	{
		$this->getEntityManager()->persist($menu);
	   	$this->getEntityManager()->flush();
	}

	public function delete(Menu $menu)
	{
		$this->getEntityManager()->remove($menu);
	   	$this->getEntityManager()->flush();
	}

	/** One grouped query: sections and items per menu id. @return array<int, array{sections:int, items:int}> */
	public function countsByMenu(): array
	{
		$rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
			'SELECT m.id,
			        COUNT(DISTINCT s.id) AS sections,
			        COUNT(i.id) AS items
			 FROM menus m
			 LEFT JOIN menu_sections s ON s.menu_id = m.id
			 LEFT JOIN menu_items i ON i.menu_section_id = s.id
			 GROUP BY m.id'
		);
		$out = [];
		foreach ($rows as $row) {
			$out[(int) $row['id']] = ['sections' => (int) $row['sections'], 'items' => (int) $row['items']];
		}
		return $out;
	}
}