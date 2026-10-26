<?php

declare(strict_types=1);

namespace Tests\Functional;

use Domain\Services\DefaultLanguage;
use Tests\Support\DatabaseTestCase;

/*
 * A constraint violation aborts the surrounding transaction that DatabaseTestCase rolls back, so any statement after it
 * in the same test fails with "current transaction is aborted" and hides the real error. Every table with a foreign key
 * to languages (po_string_translations, menu_item_translations, menu_section_translations) is therefore emptied BEFORE
 * languages is deleted from; do not assume any of them is empty in the database the suite runs against.
 */
final class DefaultLanguageTest extends DatabaseTestCase
{
    private function service(): DefaultLanguage
    {
        return $this->container->get(DefaultLanguage::class);
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(3));
    }

    /** Deactivates and un-defaults every migrated language so the test controls the whole table. */
    private function blankSlate(): void
    {
        $this->em->getConnection()->executeStatement('UPDATE languages SET is_active = false, is_default = false');
        $this->em->clear();
    }

    public function test_it_returns_the_iso_code_of_the_row_marked_default(): void
    {
        $this->blankSlate();
        LanguageEntitiesTest::makeLanguage($this->em, 'zy_ZY', 'Why ' . $this->suffix(), true, 1);
        $default = LanguageEntitiesTest::makeLanguage($this->em, 'zx_ZX', 'Ex ' . $this->suffix(), true, 2);
        $default->setIsDefault(true);
        $this->em->flush();

        $this->assertSame('zx', $this->service()->code(), 'the marked row wins over an earlier position');
    }

    public function test_a_default_row_wins_even_when_inactive(): void
    {
        $this->blankSlate();
        LanguageEntitiesTest::makeLanguage($this->em, 'zy_ZY', 'Why ' . $this->suffix(), true, 1);
        $default = LanguageEntitiesTest::makeLanguage($this->em, 'zx_ZX', 'Ex ' . $this->suffix(), false, 2);
        $default->setIsDefault(true);
        $this->em->flush();

        $this->assertSame('zx', $this->service()->code());
    }

    public function test_with_no_default_it_returns_the_first_active_language_by_position(): void
    {
        $this->blankSlate();
        LanguageEntitiesTest::makeLanguage($this->em, 'zw_ZW', 'Dbl ' . $this->suffix(), false, 1);
        LanguageEntitiesTest::makeLanguage($this->em, 'zy_ZY', 'Why ' . $this->suffix(), true, 5);
        LanguageEntitiesTest::makeLanguage($this->em, 'zx_ZX', 'Ex ' . $this->suffix(), true, 3);
        $this->em->flush();

        $this->assertSame('zx', $this->service()->code(), 'inactive zw is skipped; zx has the lowest active position');
    }

    public function test_it_never_returns_null_even_with_no_active_language(): void
    {
        $this->blankSlate();
        LanguageEntitiesTest::makeLanguage($this->em, 'zy_ZY', 'Why ' . $this->suffix(), false, -2);
        $this->em->flush();

        $code = $this->service()->code();
        $this->assertIsString($code);
        $this->assertSame('zy', $code, 'falls back to the first language by position, active or not');
    }

    public function test_it_never_returns_null_with_no_language_at_all(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('DELETE FROM po_string_translations');
        $connection->executeStatement('DELETE FROM menu_item_translations');
        $connection->executeStatement('DELETE FROM menu_section_translations');
        $connection->executeStatement('DELETE FROM languages');
        $this->em->clear();

        $this->assertSame('el', $this->service()->code());
    }

    public function test_it_reflects_a_change_of_default_straight_away(): void
    {
        $this->blankSlate();
        $a = LanguageEntitiesTest::makeLanguage($this->em, 'zy_ZY', 'Why ' . $this->suffix());
        $b = LanguageEntitiesTest::makeLanguage($this->em, 'zx_ZX', 'Ex ' . $this->suffix());
        $a->setIsDefault(true);
        $this->em->flush();
        $this->assertSame('zy', $this->service()->code());

        $a->setIsDefault(false);
        $this->em->flush();
        $b->setIsDefault(true);
        $this->em->flush();
        $this->assertSame('zx', $this->service()->code());
    }
}
