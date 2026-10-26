<?php

declare(strict_types=1);

namespace Tests\Functional;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Language;
use Domain\Entities\PoString;
use Domain\Entities\PoStringTranslation;
use Tests\Support\DatabaseTestCase;

/*
 * A constraint violation aborts the surrounding transaction that DatabaseTestCase rolls back, so any statement after it
 * in the same test fails with "current transaction is aborted" and looks like a different bug. Every violation below is
 * therefore either the LAST statement of its test, or runs inside its own savepoint (see the foreign-key test).
 */
final class LanguageEntitiesTest extends DatabaseTestCase
{
    public static function makeLanguage(EntityManager $em, string $locale, string $name, bool $active = true, int $position = 0): Language
    {
        $language = new Language();
        $language->setLocale($locale);
        $language->setName($name);
        $language->setIsActive($active);
        $language->setPosition($position);
        $em->persist($language);
        return $language;
    }

    public static function makeString(EntityManager $em, string $label, bool $active = true): PoString
    {
        $string = new PoString();
        $string->setLabel($label);
        $string->setIsActive($active);
        $em->persist($string);
        return $string;
    }

    public static function makeTranslation(EntityManager $em, PoString $s, Language $l, string $text): PoStringTranslation
    {
        $translation = new PoStringTranslation($s, $l, $text);
        $em->persist($translation);
        return $translation;
    }

    private function clearDefaults(): void
    {
        $this->em->getConnection()->executeStatement('UPDATE languages SET is_default = false');
        $this->em->clear();
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(3));
    }

    public function test_is_default_and_position_round_trip(): void
    {
        $this->clearDefaults();
        $language = self::makeLanguage($this->em, 'zz_ZZ', 'Zed ' . $this->suffix(), true, 7);
        $this->assertFalse($language->getIsDefault(), 'a new language is not the default');
        $language->setIsDefault(true);
        $this->em->flush();
        $id = $language->getId();
        $this->em->clear();

        $reloaded = $this->em->find(Language::class, $id);
        $this->assertTrue($reloaded->getIsDefault());
        $this->assertSame(7, $reloaded->getPosition());
        $this->assertSame('zz', $reloaded->getIsoCode());
    }

    public function test_migrated_languages_have_one_default_and_distinct_positions(): void
    {
        $connection = $this->em->getConnection();
        $this->assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM languages WHERE is_default'));
        $this->assertSame('el', $connection->fetchOne("SELECT substr(locale, 1, 2) FROM languages WHERE is_default"));
        $this->assertSame(
            (int) $connection->fetchOne('SELECT count(*) FROM languages'),
            (int) $connection->fetchOne('SELECT count(DISTINCT position) FROM languages'),
            'the seed gives every existing language its own position'
        );
    }

    public function test_po_string_exposes_its_translations_by_language(): void
    {
        $language = self::makeLanguage($this->em, 'zz_ZZ', 'Zed ' . $this->suffix());
        $string = self::makeString($this->em, 'label.' . $this->suffix());
        $translation = self::makeTranslation($this->em, $string, $language, 'Γεια');
        $this->em->flush();
        [$stringId, $translationId] = [$string->getId(), $translation->getId()];
        $this->em->clear();

        $reloaded = $this->em->find(PoString::class, $stringId);
        $this->assertCount(1, $reloaded->getTranslations());
        $this->assertSame($translationId, $reloaded->getTranslations()->first()->getId());
        $this->assertSame('Γεια', $reloaded->getTranslations()->first()->getTranslation());
        $this->assertFalse(method_exists(PoString::class, 'getTranslation'), 'matched by ISO code; translations are keyed by language id now');
    }

    public function test_the_partial_unique_index_refuses_a_second_default(): void
    {
        $this->clearDefaults();
        $first = self::makeLanguage($this->em, 'zy_ZY', 'Why ' . $this->suffix());
        $first->setIsDefault(true);
        $this->em->flush();

        $this->expectException(UniqueConstraintViolationException::class);
        // Last statement: the violation aborts the transaction.
        $this->em->getConnection()->executeStatement(
            "INSERT INTO languages (is_active, locale, name, is_default, position) VALUES (true, 'zx_ZX', ?, true, 0)",
            ['Ex ' . $this->suffix()]
        );
    }

    public function test_many_languages_may_be_non_default(): void
    {
        $this->clearDefaults();
        self::makeLanguage($this->em, 'zy_ZY', 'Why ' . $this->suffix());
        self::makeLanguage($this->em, 'zx_ZX', 'Ex ' . $this->suffix());
        $this->em->flush();
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM languages WHERE is_default'));
    }

    public function test_po_string_label_is_unique(): void
    {
        $label = 'label.' . $this->suffix();
        self::makeString($this->em, $label);
        $this->em->flush();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->getConnection()->executeStatement('INSERT INTO po_strings (is_active, label) VALUES (true, ?)', [$label]);
    }

    public function test_a_string_has_one_translation_per_language(): void
    {
        $language = self::makeLanguage($this->em, 'zz_ZZ', 'Zed ' . $this->suffix());
        $string = self::makeString($this->em, 'label.' . $this->suffix());
        self::makeTranslation($this->em, $string, $language, 'one');
        $this->em->flush();
        [$stringId, $languageId] = [$string->getId(), $language->getId()];

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->getConnection()->executeStatement(
            'INSERT INTO po_string_translations (po_string_id, language_id, translation) VALUES (?, ?, ?)',
            [$stringId, $languageId, 'two']
        );
    }

    public function test_deleting_a_language_with_a_string_translation_is_refused_not_orphaned(): void
    {
        $language = self::makeLanguage($this->em, 'zz_ZZ', 'Zed ' . $this->suffix());
        $string = self::makeString($this->em, 'label.' . $this->suffix());
        $translation = self::makeTranslation($this->em, $string, $language, 'kept');
        $this->em->flush();
        [$languageId, $translationId] = [$language->getId(), $translation->getId()];
        $connection = $this->em->getConnection();

        // The violation runs in its own savepoint, so it does not poison the transaction and we can assert afterwards.
        $connection->beginTransaction();
        try {
            $connection->executeStatement('DELETE FROM languages WHERE id = ?', [$languageId]);
            $connection->commit();
            $this->fail('the database must refuse to delete a language that still has translations');
        } catch (ForeignKeyConstraintViolationException) {
            $connection->rollBack();
        }

        $this->assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM languages WHERE id = ?', [$languageId]));
        $this->assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM po_string_translations WHERE id = ?', [$translationId]));
    }

    public function test_menu_translations_also_refuse_a_language_delete(): void
    {
        $connection = $this->em->getConnection();
        $languageId = (int) $connection->fetchOne('SELECT language_id FROM menu_item_translations LIMIT 1');
        if ($languageId === 0) {
            $this->markTestSkipped('no menu item translation in this database');
        }

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $connection->executeStatement('DELETE FROM languages WHERE id = ?', [$languageId]);
    }

    public function test_a_translation_cannot_point_at_a_missing_language(): void
    {
        $string = self::makeString($this->em, 'label.' . $this->suffix());
        $this->em->flush();

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->em->getConnection()->executeStatement(
            'INSERT INTO po_string_translations (po_string_id, language_id, translation) VALUES (?, 2147483647, ?)',
            [$string->getId(), 'nowhere']
        );
    }
}
