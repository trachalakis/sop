<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Doctrine\ORM\EntityRepository;
use Domain\Entities\Setting;

/** The settings rows, keyed by section name. Use `SettingsStore`, not this, to read or write a setting. */
class SettingsRepository extends EntityRepository
{
    public function save(Setting $row): void
    {
        $this->getEntityManager()->persist($row);
        $this->getEntityManager()->flush();
    }
}
