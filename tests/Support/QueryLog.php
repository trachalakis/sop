<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\PDO\Connection as PdoConnection;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Psr\Log\AbstractLogger;

/**
 * A fresh EntityManager (empty identity map) whose every SQL statement is recorded, for tests that pin how
 * many queries an endpoint runs.
 *
 * The seeded rows live in the test's uncommitted transaction, so the logged connection reuses the test's own
 * PDO handle rather than opening a second one. A copy of this wiring that opens its own connection would see
 * none of the seeded rows and silently count nothing, which is why it lives in one place.
 */
final class QueryLog
{
    /** @var string[] */
    public array $sql = [];

    private EntityManager $em;

    public function __construct(EntityManager $testEntityManager)
    {
        $logger = new class ($this) extends AbstractLogger {
            public function __construct(private QueryLog $log)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    $this->log->record($context['sql']);
                }
            }
        };
        $config = ORMSetup::createAttributeMetadataConfig(paths: [__DIR__ . '/../../src/Domain/Entities'], isDevMode: true);
        $config->enableNativeLazyObjects(true);
        $pdo = $testEntityManager->getConnection()->getNativeConnection();
        $driver = new class ($pdo) extends AbstractPostgreSQLDriver {
            public function __construct(private \PDO $pdo)
            {
            }

            public function connect(array $params): PdoConnection
            {
                return new PdoConnection($this->pdo);
            }
        };
        $this->em = new EntityManager(new Connection([], (new LoggingMiddleware($logger))->wrap($driver), $config), $config);
    }

    /** @var int[] the logging connection's transaction nesting level when each statement in $sql ran */
    public array $levels = [];

    public function record(string $sql): void
    {
        $this->sql[] = $sql;
        $this->levels[] = isset($this->em) ? $this->em->getConnection()->getTransactionNestingLevel() : 0;
    }

    /** The logging EntityManager; build repositories and services from this one. */
    public function em(): EntityManager
    {
        return $this->em;
    }

    /** @return string[] the recorded statements that read */
    public function selects(): array
    {
        return array_values(array_filter($this->sql, fn(string $sql) => str_starts_with(ltrim($sql), 'SELECT')));
    }

    /** The statements, one per line, for an assertion message. */
    public function dump(): string
    {
        return implode("\n", $this->sql);
    }
}
