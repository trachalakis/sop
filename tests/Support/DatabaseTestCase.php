<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

abstract class DatabaseTestCase extends TestCase
{
    protected ContainerInterface $container;
    protected EntityManager $em;

    protected function setUp(): void
    {
        $this->container = $GLOBALS['test_container'];
        $this->em = $this->container->get(EntityManager::class);

        // Isolate every test: open a transaction now, roll it back in tearDown.
        // Doctrine's flush() will run inside this transaction and never commit.
        $connection = $this->em->getConnection();
        $connection->setNestTransactionsWithSavepoints(true);
        $connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $this->em->clear();
        $_SESSION = [];
    }
}
