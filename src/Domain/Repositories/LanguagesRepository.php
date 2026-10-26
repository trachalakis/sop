<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Language;
use Doctrine\ORM\EntityRepository;

class LanguagesRepository extends EntityRepository
{
	/**
	 * The languages a screen may offer: active ones, in the order the back office set. Ties on position fall back to
	 * id so the list never reshuffles between requests.
	 *
	 * @return Language[]
	 */
	public function findActiveOrdered(): array
	{
		return $this->findBy(['isActive' => true], ['position' => 'asc', 'id' => 'asc']);
	}

	public function persist(Language $language)
	{
        $this->getEntityManager()->persist($language);
       	$this->getEntityManager()->flush();
	}

	public function delete(Language $language)
	{
        $this->getEntityManager()->remove($language);
       	$this->getEntityManager()->flush();
	}
}