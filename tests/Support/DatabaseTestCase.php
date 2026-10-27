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

    /**
     * The language this install has flagged default right now, as a row.
     *
     * The Menus API treats the default language's name as mandatory, so every translations body has to carry it.
     * A fixture that spelled `el_GR` out would go red the moment the owner moved the default - which is the one
     * thing the Languages page exists to make possible - so fixtures read the flag instead of naming a locale.
     */
    protected function defaultLanguage(): Language
    {
        $language = $this->em->getRepository(Language::class)->findOneBy(['isDefault' => true]);
        $this->assertNotNull($language, 'no language is marked default');

        return $language;
    }

    protected function defaultLanguageId(): int
    {
        return $this->defaultLanguage()->getId();
    }

    /** The two-letter code of the default language, which is what the entity translation accessors key on. */
    protected function defaultLanguageIso(): string
    {
        return $this->defaultLanguage()->getIsoCode();
    }

    /**
     * An active language that is NOT the default, in the order the back office set. The menu fixtures name every
     * active language, so this is the one a test uses to show that a non-default name neither blocks a save nor
     * decides a name match.
     */
    protected function otherLanguage(): Language
    {
        $languages = $this->em->getRepository(Language::class)->findBy(['isActive' => true], ['position' => 'asc', 'id' => 'asc']);
        foreach ($languages as $language) {
            if (!$language->getIsDefault()) {
                return $language;
            }
        }

        $this->fail('the install has no active language besides the default');
    }

    protected function otherLanguageId(): int
    {
        return $this->otherLanguage()->getId();
    }

    /** The two-letter code of otherLanguage(). */
    protected function otherLanguageIso(): string
    {
        return $this->otherLanguage()->getIsoCode();
    }
}
