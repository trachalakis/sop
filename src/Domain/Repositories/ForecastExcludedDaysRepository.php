<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Doctrine\ORM\EntityRepository;
use Domain\Entities\ForecastExcludedDay;

/** The days the forecast ignores as history. Keyed by the 'Y-m-d' trading day. */
class ForecastExcludedDaysRepository extends EntityRepository
{
    public function findDay(string $day): ?ForecastExcludedDay
    {
        return $this->find($day);
    }

    /** @return list<ForecastExcludedDay> newest day first */
    public function newestFirst(): array
    {
        return $this->findBy([], ['day' => 'DESC']);
    }

    /** @return list<string> every excluded day, 'Y-m-d' */
    public function days(): array
    {
        return array_map(static fn(ForecastExcludedDay $d): string => $d->getDay(), $this->newestFirst());
    }

    public function save(ForecastExcludedDay $day): void
    {
        $this->getEntityManager()->persist($day);
        $this->getEntityManager()->flush();
    }

    public function remove(ForecastExcludedDay $day): void
    {
        $this->getEntityManager()->remove($day);
        $this->getEntityManager()->flush();
    }
}
