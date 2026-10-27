<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\Translator;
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

    /**
     * The string with this label, active or not as asked: found when one exists, created otherwise.
     *
     * `po_strings.label` is unique and the catalogue holds the real template labels, so a plain insert of a label
     * that is already there (or was persisted a moment ago and not yet flushed) is a unique violation at flush time.
     * Finding it first fixes that collision class for every fixture at once. A found string takes the requested
     * `is_active` (the test's transaction is rolled back, so the catalogue itself is never altered), which keeps the
     * contract of the return value regardless of what was already there. Prefer a suffixed synthetic label anyway:
     * a test that edits a real label's translations is coupled to the catalogue's contents.
     */
    public static function makeString(EntityManager $em, string $label, bool $active = true): PoString
    {
        // The setter normalises, so the lookups have to as well or a raw label would miss its own row and collide.
        $label = PoString::normaliseLabel($label);
        $string = null;
        foreach ($em->getUnitOfWork()->getScheduledEntityInsertions() as $pending) {
            if ($pending instanceof PoString && $pending->getLabel() === $label) {
                $string = $pending;
                break;
            }
        }
        $string ??= $em->getRepository(PoString::class)->findOneBy(['label' => $label]);
        if ($string === null) {
            $string = new PoString();
            $string->setLabel($label);
            $em->persist($string);
        }
        $string->setIsActive($active);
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

    public function test_exactly_one_language_is_the_default(): void
    {
        // The partial unique index only guarantees at most one; the migration's marking is what makes it exactly one.
        $this->assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM languages WHERE is_default'));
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
        $this->expectExceptionMessage('languages_single_default_uniq');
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
        $this->expectExceptionMessage('po_strings_label_uniq');
        $this->em->getConnection()->executeStatement('INSERT INTO po_strings (is_active, label) VALUES (true, ?)', [$label]);
    }

    public function test_a_label_is_stored_normalised_so_the_index_and_the_lookup_key_agree(): void
    {
        // `po_strings.label` is unique on the RAW column while Translator keys its catalogue on the normalised
        // form, so a row stored un-normalised could never resolve. The setter is what keeps the two the same.
        $raw = "  label.\n\t" . $this->suffix() . "   with   spaces  ";
        $normalised = Translator::normalise($raw);
        $this->assertNotSame($raw, $normalised, 'premise: this label needs normalising');

        // Straight through the entity, not makeString: the setter is what is under test here.
        $string = new PoString();
        $string->setLabel($raw);
        $string->setIsActive(true);
        $this->em->persist($string);
        $this->em->flush();
        $id = $string->getId();
        $this->em->clear();

        $this->assertSame($normalised, $this->em->getConnection()->fetchOne('SELECT label FROM po_strings WHERE id = ?', [$id]));
        $this->assertSame($normalised, $this->em->find(PoString::class, $id)->getLabel());
    }

    public function test_two_labels_differing_only_in_whitespace_cannot_both_be_stored(): void
    {
        $label = 'label.' . $this->suffix() . ' two words';
        self::makeString($this->em, $label);
        $this->em->flush();

        // Written through the entity the second label normalises to the first, so po_strings_label_uniq is what
        // answers. Without the setter's normalisation these are two different raw values and both would be stored.
        $second = new PoString();
        $second->setLabel("  {$label}\n ");
        $this->assertSame($label, $second->getLabel(), 'the setter collapsed it onto the first label');

        // Through the connection, not a flush: a failed flush closes the container's EntityManager for the rest of
        // the suite (the header comment's rule, and the reason the sibling uniqueness tests are written this way).
        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('po_strings_label_uniq');
        $this->em->getConnection()->executeStatement('INSERT INTO po_strings (is_active, label) VALUES (true, ?)', [$second->getLabel()]);
    }

    public function test_make_string_finds_a_label_the_catalogue_already_holds_instead_of_colliding(): void
    {
        $existing = $this->em->getConnection()->fetchAssociative('SELECT id, label FROM po_strings ORDER BY id LIMIT 1');
        $this->assertNotFalse($existing, 'the catalogue is populated');

        $found = self::makeString($this->em, $existing['label'], false);
        $this->em->flush();

        $this->assertSame((int) $existing['id'], $found->getId(), 'the existing row, not a second insert');
        $this->assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM po_strings WHERE label = ?', [$existing['label']]));
        $this->assertFalse($found->getIsActive(), 'the requested is_active wins, inside the rolled-back transaction');
    }

    public function test_make_string_returns_the_same_string_for_a_label_persisted_but_not_yet_flushed(): void
    {
        $label = 'label.' . $this->suffix();
        $first = self::makeString($this->em, $label);
        $second = self::makeString($this->em, $label);
        $this->em->flush();

        $this->assertSame($first, $second);
        $this->assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM po_strings WHERE label = ?', [$label]));
    }

    public function test_a_string_has_one_translation_per_language(): void
    {
        $language = self::makeLanguage($this->em, 'zz_ZZ', 'Zed ' . $this->suffix());
        $string = self::makeString($this->em, 'label.' . $this->suffix());
        self::makeTranslation($this->em, $string, $language, 'one');
        $this->em->flush();
        [$stringId, $languageId] = [$string->getId(), $language->getId()];

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('po_string_translations_string_language_uniq');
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

    public function test_a_menu_item_translation_refuses_a_language_delete(): void
    {
        $language = self::makeLanguage($this->em, 'zz_ZZ', 'Zed ' . $this->suffix());
        $this->em->flush(); // makeItem gives the item a translation in every active language, this one included
        $menu = MenuEntitiesTest::makeMenu($this->em, $this->suffix());
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        MenuEntitiesTest::makeItem($this->em, $section, 'Burger');
        $this->em->flush();
        $languageId = $language->getId();
        $this->assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM menu_item_translations WHERE language_id = ?', [$languageId]));

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->expectExceptionMessage('menu_item_translations_language_fk');
        $this->em->getConnection()->executeStatement('DELETE FROM languages WHERE id = ?', [$languageId]);
    }

    public function test_a_menu_section_translation_refuses_a_language_delete(): void
    {
        $language = self::makeLanguage($this->em, 'zz_ZZ', 'Zed ' . $this->suffix());
        $this->em->flush();
        $menu = MenuEntitiesTest::makeMenu($this->em, $this->suffix());
        MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $this->em->flush();
        $languageId = $language->getId();
        $this->assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM menu_section_translations WHERE language_id = ?', [$languageId]));

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->expectExceptionMessage('menu_section_translations_language_fk');
        $this->em->getConnection()->executeStatement('DELETE FROM languages WHERE id = ?', [$languageId]);
    }

    public function test_deleting_a_po_string_cascades_to_its_translations_in_the_database(): void
    {
        $language = self::makeLanguage($this->em, 'zz_ZZ', 'Zed ' . $this->suffix());
        $string = self::makeString($this->em, 'label.' . $this->suffix());
        $translation = self::makeTranslation($this->em, $string, $language, 'gone with it');
        $this->em->flush();
        [$stringId, $translationId] = [$string->getId(), $translation->getId()];
        $connection = $this->em->getConnection();

        $connection->executeStatement('DELETE FROM po_strings WHERE id = ?', [$stringId]);

        $this->assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM po_string_translations WHERE id = ?', [$translationId]));
    }

    public function test_a_translation_cannot_point_at_a_missing_string(): void
    {
        $language = self::makeLanguage($this->em, 'zz_ZZ', 'Zed ' . $this->suffix());
        $this->em->flush();

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->expectExceptionMessage('po_string_translations_po_string_fk');
        $this->em->getConnection()->executeStatement(
            'INSERT INTO po_string_translations (po_string_id, language_id, translation) VALUES (2147483647, ?, ?)',
            [$language->getId(), 'nowhere']
        );
    }

    public function test_language_locale_is_unique(): void
    {
        $locale = 'zz_ZZ';
        self::makeLanguage($this->em, $locale, 'Zed ' . $this->suffix());
        $this->em->flush();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('languages_locale_uniq');
        $this->em->getConnection()->executeStatement(
            'INSERT INTO languages (is_active, locale, name) VALUES (true, ?, ?)',
            [$locale, 'Other ' . $this->suffix()]
        );
    }

    public function test_language_name_is_unique(): void
    {
        $name = 'Zed ' . $this->suffix();
        self::makeLanguage($this->em, 'zz_ZZ', $name);
        $this->em->flush();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('languages_name_uniq');
        $this->em->getConnection()->executeStatement(
            "INSERT INTO languages (is_active, locale, name) VALUES (true, 'zy_ZY', ?)",
            [$name]
        );
    }

    public function test_a_translation_cannot_point_at_a_missing_language(): void
    {
        $string = self::makeString($this->em, 'label.' . $this->suffix());
        $this->em->flush();

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->expectExceptionMessage('po_string_translations_language_fk');
        $this->em->getConnection()->executeStatement(
            'INSERT INTO po_string_translations (po_string_id, language_id, translation) VALUES (?, 2147483647, ?)',
            [$string->getId(), 'nowhere']
        );
    }
}
