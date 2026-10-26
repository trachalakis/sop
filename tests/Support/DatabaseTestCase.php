<?php

declare(strict_types=1);

namespace Tests\Support;

use Application\Services\Translator;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Language;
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

        // The container is built once for the whole suite, but Translator memoises its catalogue for the life of
        // the instance (one request in production). A fresh one per test keeps a test that seeds translations from
        // poisoning, or being poisoned by, every other test that renders a |_ through this container.
        $this->container->set(Translator::class, $this->container->make(Translator::class));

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

        // Rebind again on the way out: a test that extends plain TestCase (AdminShellRenderTest renders every |_ in
        // bo_shell) never rebinds, so it would inherit this test's Translator, whose catalogue may be a snapshot of
        // rows taken inside the transaction rolled back above. A clean instance keeps the suite order-independent.
        $this->container->set(Translator::class, $this->container->make(Translator::class));

        $_SESSION = [];
    }

    /**
     * The id of the language with this locale. A language is its row, so the Menus payload and every
     * translations body key on this id, never on the two-letter code two locales can share.
     */
    protected function languageId(string $locale): int
    {
        $language = $this->em->getRepository(Language::class)->findOneBy(['locale' => $locale]);
        $this->assertNotNull($language, sprintf('the %s language row is missing', $locale));

        return $language->getId();
    }
}
