<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Domain\Entities\RotaShift;

class RotaShiftsRepository extends EntityRepository
{
    public function persist(RotaShift $shift): void
    {
        $this->getEntityManager()->persist($shift);
        $this->getEntityManager()->flush();
    }

    public function delete(RotaShift $shift): void
    {
        $this->getEntityManager()->remove($shift);
        $this->getEntityManager()->flush();
    }

    /**
     * Every shift on that rota date, person and role fetch-joined (an open shift has no person, hence the LEFT JOIN),
     * earliest start first. The id breaks ties so two shifts starting together keep a stable order.
     *
     * @return list<RotaShift>
     */
    public function forDate(DateTimeImmutable $date): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('s', 'u', 'r')
            ->from(RotaShift::class, 's')
            ->leftJoin('s.user', 'u')
            ->join('s.role', 'r')
            ->andWhere('s.date = :date')
            ->setParameter('date', $date, Types::DATE_IMMUTABLE)
            ->orderBy('s.startAt', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function hasShiftsOn(DateTimeImmutable $date): bool
    {
        $count = (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(RotaShift::class, 's')
            ->andWhere('s.date = :date')
            ->setParameter('date', $date, Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }
}
