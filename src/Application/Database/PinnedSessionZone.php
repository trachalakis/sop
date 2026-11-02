<?php

declare(strict_types=1);

namespace Application\Database;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;

/**
 * Pins the PostgreSQL SESSION time zone on every connection the app opens.
 *
 * Why it matters: the scans' `check_in`/`check_out` are `timestamptz` columns mapped as zone-less `datetime`, and
 * DBAL's format (`Y-m-d H:i:s`) carries no offset, so Postgres reads the digits a PHP `DateTime` hands it in the
 * SESSION zone. An Athens wall time is therefore stored as the right instant only while the session zone is Athens.
 * That used to hold only because the live database carried an `ALTER DATABASE ... SET TimeZone` nobody had committed
 * (a fresh DDEV database says UTC, and then every shift the employee's phone wrote was 2-3 h off). Pinning it here
 * takes the dependency out of the database's configuration and into the repo, with the value the live database had.
 *
 * The connection is the one place every ORM and raw-SQL write passes through, so nothing else needs to know.
 */
final class PinnedSessionZone implements Middleware
{
    public const ZONE = 'Europe/Athens';

    public function wrap(Driver $driver): Driver
    {
        return new class ($driver) extends AbstractDriverMiddleware {
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                $connection = parent::connect($params);
                $connection->exec(sprintf("SET TIME ZONE '%s'", PinnedSessionZone::ZONE));

                return $connection;
            }
        };
    }
}
