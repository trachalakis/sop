<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Role;
use Doctrine\ORM\EntityRepository;

class RolesRepository extends EntityRepository
{
    /** Role names that gate access and are not a job to schedule (`Role::RESERVED_NAMES` minus `waiter`). */
    public const NOT_SCHEDULABLE = ['owner', 'manager', 'employee', 'terminal', 'shopping_lists_manager'];

    public function persist(Role $role): void
    {
        $this->getEntityManager()->persist($role);
        $this->getEntityManager()->flush();
    }

    public function delete(Role $role): void
    {
        $this->getEntityManager()->remove($role);
        $this->getEntityManager()->flush();
    }

    /**
     * The roles a rota can schedule, oldest first: every role except the five that are authorisation switches rather
     * than jobs (`waiter` stays - it is a floor job as well as a login gate). Ordered by id so the grid's rows keep a
     * stable order whatever the labels say.
     *
     * @return list<Role>
     */
    public function schedulable(): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.name NOT IN (:excluded)')
            ->setParameter('excluded', self::NOT_SCHEDULABLE)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
