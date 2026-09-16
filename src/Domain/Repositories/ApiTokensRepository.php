<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DateTimeImmutable;
use Domain\Entities\ApiToken;
use Doctrine\ORM\EntityRepository;

class ApiTokensRepository extends EntityRepository
{
    public function persist(ApiToken $apiToken): void
    {
        $this->getEntityManager()->persist($apiToken);
        $this->getEntityManager()->flush();
    }

    public function delete(ApiToken $apiToken): void
    {
        $this->getEntityManager()->remove($apiToken);
        $this->getEntityManager()->flush();
    }

    public function findValidByHash(string $tokenHash, DateTimeImmutable $now): ?ApiToken
    {
        return $this->createQueryBuilder('t')
            ->where('t.tokenHash = :hash')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('hash', $tokenHash)
            ->setParameter('now', $now)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
