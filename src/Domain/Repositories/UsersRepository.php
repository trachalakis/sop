<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\User;
use Doctrine\ORM\EntityRepository;

class UsersRepository extends EntityRepository
{
	public function persist(User $user)
	{
		$this->getEntityManager()->persist($user);
       	$this->getEntityManager()->flush();
	}

	public function delete(User $user)
	{
		$this->getEntityManager()->remove($user);
       	$this->getEntityManager()->flush();
	}

	/**
	 * Every active person with their roles fetch-joined, in name order (the Rota's "who can I put on a shift" list).
	 *
	 * @return list<User>
	 */
	public function activeWithRoles(): array
	{
		return $this->createQueryBuilder('u')
			->select('u', 'r')
			->leftJoin('u.roles', 'r')
			->andWhere('u.isActive = true')
			->orderBy('u.fullName', 'ASC')
			->addOrderBy('u.id', 'ASC')
			->getQuery()
			->getResult();
	}
}
