<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Languages\CreateLanguage;
use Application\Actions\Admin\Api\Languages\DeleteLanguage;
use Application\Actions\Admin\Api\Languages\Input\LanguageInput;
use Application\Actions\Admin\Api\Languages\LanguageApiSupport;
use Application\Actions\Admin\Api\Languages\LanguageGuards;
use Application\Actions\Admin\Api\Languages\ListLanguages;
use Application\Actions\Admin\Api\Languages\SetDefaultLanguage;
use Application\Actions\Admin\Api\Languages\UpdateLanguage;
use Application\Services\LanguageCatalog;
use Domain\Entities\Language;
use Domain\Entities\MenuItem;
use Domain\Entities\PoString;
use Slim\Factory\AppFactory;
use Tests\Support\ApiTestCase;
use Tests\Support\QueryLog;

require_once __DIR__ . '/../Support/apcu_clear_cache_spy.php';

/**
 * The read side of the Languages page. The live install is the fixture for the catalogue-sized numbers (it is
 * never assumed to be any particular size: every expectation is either a delta over a baseline taken in the same
 * test, or an independent SQL formulation of the same rule). A language the test creates uses a throwaway `zz_*`
 * locale, so it can never collide with a language the owner adds.
 */
final class LanguagesApiTest extends ApiTestCase
{
    private function suffix(): string
    {
        return bin2hex(random_bytes(3));
    }

    private function payload(): array
    {
        $response = $this->call(ListLanguages::class, 'GET', '/admin/api/languages');
        $this->assertSame(200, $response->getStatusCode());
        return $this->json($response);
    }

    /** @return array|null the language row with this id */
    private function row(array $payload, int $id): ?array
    {
        foreach ($payload['languages'] as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    private function zz(string $locale = 'zz_ZZ', bool $active = true, int $position = 0): Language
    {
        $language = LanguageEntitiesTest::makeLanguage($this->em, $locale, 'Zed ' . $this->suffix(), $active, $position);
        $this->em->flush();
        return $language;
    }

    private function support(): LanguageApiSupport
    {
        return $this->container->get(LanguageApiSupport::class);
    }

    private function one(string $sql, array $params = []): int
    {
        return (int) $this->em->getConnection()->fetchOne($sql, $params);
    }

    private function inUseItem(string $name, bool $archived = false): MenuItem
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, $this->suffix());
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Sec ' . $this->suffix());
        $item = MenuEntitiesTest::makeItem($this->em, $section, $name);
        $item->setIsArchived($archived);
        $this->em->flush();
        return $item;
    }

    // ---- shape ------------------------------------------------------------------------------------------------

    public function test_payload_key_sets_at_every_level(): void
    {
        $payload = $this->payload();

        $this->assertSame(['languages', 'catalog', 'summary'], array_keys($payload));
        $this->assertSame(['total', 'active', 'defaultCode'], array_keys($payload['summary']));
        $this->assertNotEmpty($payload['languages']);
        foreach ($payload['languages'] as $row) {
            $this->assertSame(
                ['id', 'code', 'locale', 'nativeName', 'englishName', 'isActive', 'isDefault', 'position', 'deletable', 'missingDefaultNames', 'progress'],
                array_keys($row)
            );
            $this->assertSame(['interface', 'items', 'sections'], array_keys($row['progress']));
            foreach ($row['progress'] as $measure) {
                $this->assertSame(['done', 'total'], array_keys($measure));
            }
        }
        $this->assertNotEmpty($payload['catalog']);
        foreach ($payload['catalog'] as $entry) {
            $this->assertSame(['code', 'locale', 'native', 'english'], array_keys($entry));
        }
    }

    public function test_the_live_rows_as_the_page_shows_them(): void
    {
        // Every live row against an independent read of the same row. Nothing here names a locale, a name, a
        // position or the default: this page renames languages, reorders them and moves the default, so a test
        // that spelled today's two rows out would go red the first time the owner used it.
        $payload = $this->payload();
        $stored = $this->em->getConnection()->fetchAllAssociative('SELECT id, is_active, locale, name, is_default, position FROM languages');
        $this->assertSameSize($stored, $payload['languages']);

        foreach ($stored as $row) {
            $served = $this->row($payload, (int) $row['id']);
            $this->assertNotNull($served, $row['locale']);
            $code = substr($row['locale'], 0, 2);
            $this->assertSame(
                [$code, $row['locale'], $row['name'], LanguageCatalog::find($code)['english'] ?? $row['name'], (bool) $row['is_active'], (bool) $row['is_default'], (int) $row['position']],
                [$served['code'], $served['locale'], $served['nativeName'], $served['englishName'], $served['isActive'], $served['isDefault'], $served['position']],
                $row['locale']
            );
            $this->assertIsInt($served['id']);
            $this->assertIsInt($served['missingDefaultNames']);
            $this->assertIsBool($served['deletable']);
            $this->assertIsInt($served['progress']['items']['done']);
        }
    }

    public function test_languages_come_in_position_then_id_order(): void
    {
        $late = $this->zz('zz_ZZ', true, 900);
        $tieA = $this->zz('zy_ZY', true, 800);
        $tieB = $this->zz('zx_ZX', true, 800);

        $ids = array_column($this->payload()['languages'], 'id');

        $this->assertLessThan(array_search($tieA->getId(), $ids, true), array_search($this->languageId('el_GR'), $ids, true));
        $this->assertLessThan(array_search($tieB->getId(), $ids, true), array_search($tieA->getId(), $ids, true), 'equal positions fall back to id');
        $this->assertLessThan(array_search($late->getId(), $ids, true), array_search($tieB->getId(), $ids, true));
    }

    // ---- englishName ------------------------------------------------------------------------------------------

    public function test_english_name_comes_from_the_catalogue_by_code_and_falls_back_to_the_stored_name(): void
    {
        $austrian = LanguageEntitiesTest::makeLanguage($this->em, 'de_AT', 'Deutsch (AT) ' . $this->suffix());
        $unlisted = $this->zz();
        $this->em->flush();

        $payload = $this->payload();

        $this->assertSame('German', $this->row($payload, $austrian->getId())['englishName']);
        $this->assertSame($unlisted->getName(), $this->row($payload, $unlisted->getId())['englishName']);
        $this->assertSame($unlisted->getName(), $this->row($payload, $unlisted->getId())['nativeName']);
    }

    // ---- progress: interface ----------------------------------------------------------------------------------

    public function test_interface_total_is_the_active_strings_and_done_is_what_the_language_holds(): void
    {
        $language = $this->zz();
        $active = $this->one('SELECT count(*) FROM po_strings WHERE is_active');
        $this->assertSame(['done' => 0, 'total' => $active], $this->row($this->payload(), $language->getId())['progress']['interface']);

        $held = LanguageEntitiesTest::makeString($this->em, 'zz.held.' . $this->suffix());
        LanguageEntitiesTest::makeString($this->em, 'zz.other.' . $this->suffix()); // active and untranslated: total only
        $retired = LanguageEntitiesTest::makeString($this->em, 'zz.retired.' . $this->suffix(), false);
        $blank = LanguageEntitiesTest::makeString($this->em, 'zz.blank.' . $this->suffix());
        LanguageEntitiesTest::makeTranslation($this->em, $held, $language, 'Hallo');
        LanguageEntitiesTest::makeTranslation($this->em, $retired, $language, 'Retired');
        LanguageEntitiesTest::makeTranslation($this->em, $blank, $language, '  ');
        $this->em->flush();

        $interface = $this->row($this->payload(), $language->getId())['progress']['interface'];

        $this->assertSame($active + 3, $this->one('SELECT count(*) FROM po_strings WHERE is_active'), 'three new active strings (held, other, blank)');
        $this->assertSame(['done' => 1, 'total' => $active + 3], $interface, 'an inactive string and a blank translation are not progress');
    }

    public function test_the_source_language_is_one_hundred_percent_without_holding_a_single_translation(): void
    {
        $el = $this->row($this->payload(), $this->languageId('el_GR'));
        $total = $this->one('SELECT count(*) FROM po_strings WHERE is_active');

        $this->assertSame(0, $this->one('SELECT count(*) FROM po_string_translations WHERE language_id = ?', [$el['id']]), 'nobody translates Greek into Greek');
        $this->assertSame(['done' => $total, 'total' => $total], $el['progress']['interface']);
        // A new active string moves the source's total and done together: it stays at 100%.
        LanguageEntitiesTest::makeString($this->em, 'zz.new.' . $this->suffix());
        $this->em->flush();
        $after = $this->row($this->payload(), $el['id'])['progress']['interface'];
        $this->assertSame(['done' => $total + 1, 'total' => $total + 1], $after);
    }

    public function test_only_a_greek_row_is_the_source(): void
    {
        $en = $this->row($this->payload(), $this->languageId('en_EN'));
        $held = $this->one('SELECT count(*) FROM po_string_translations pt JOIN po_strings p ON p.id = pt.po_string_id WHERE pt.language_id = ? AND p.is_active AND trim(pt.translation) <> \'\'', [$en['id']]);

        $this->assertSame($held, $en['progress']['interface']['done'], 'English is counted against the catalogue like any other language');
        // A variant of Greek is Greek: the labels are Greek text.
        $cyprus = $this->zz('el_CY');
        $total = $this->one('SELECT count(*) FROM po_strings WHERE is_active');
        $this->assertSame(['done' => $total, 'total' => $total], $this->row($this->payload(), $cyprus->getId())['progress']['interface']);
    }

    // ---- progress: items and sections -------------------------------------------------------------------------

    public function test_items_total_counts_non_archived_items_and_done_is_a_join_never_a_count_of_translation_rows(): void
    {
        $inUse = $this->one('SELECT count(*) FROM menu_items WHERE NOT COALESCE(is_archived, false)');

        foreach ($this->payload()['languages'] as $row) {
            $this->assertSame($inUse, $row['progress']['items']['total']);
            $this->assertLessThanOrEqual($row['progress']['items']['total'], $row['progress']['items']['done'], $row['locale']);
            // The independent formulation: the in-use items that have a non-blank name in this language.
            $this->assertSame(
                $this->one(
                    'SELECT count(*) FROM menu_items i WHERE NOT COALESCE(i.is_archived, false) AND EXISTS (
                        SELECT 1 FROM menu_item_translations t WHERE t.menu_item_id = i.id AND t.language_id = ? AND trim(t.name) <> \'\')',
                    [$row['id']]
                ),
                $row['progress']['items']['done'],
                $row['locale']
            );
        }
    }

    public function test_an_archived_item_is_neither_in_the_total_nor_in_done(): void
    {
        $language = $this->zz();
        $before = $this->row($this->payload(), $language->getId())['progress']['items'];

        $kept = $this->inUseItem('Kept ' . $this->suffix());
        $gone = $this->inUseItem('Archived ' . $this->suffix(), true);

        $after = $this->row($this->payload(), $language->getId())['progress']['items'];
        $this->assertSame($before['total'] + 1, $after['total']);
        $this->assertSame($before['done'] + 1, $after['done']);
        $this->assertSame(2, $this->one('SELECT count(*) FROM menu_item_translations WHERE language_id = ? AND menu_item_id IN (?, ?)', [$language->getId(), $kept->getId(), $gone->getId()]), 'both items hold a zz translation row');
    }

    public function test_sections_count_the_active_ones(): void
    {
        $language = $this->zz();
        $before = $this->row($this->payload(), $language->getId())['progress']['sections'];

        $menu = MenuEntitiesTest::makeMenu($this->em, $this->suffix());
        MenuEntitiesTest::makeSection($this->em, $menu, 'Live ' . $this->suffix());
        $retired = MenuEntitiesTest::makeSection($this->em, $menu, 'Retired ' . $this->suffix());
        $retired->setIsActive(false);
        $this->em->flush();

        $after = $this->row($this->payload(), $language->getId())['progress']['sections'];
        $this->assertSame(['done' => $before['done'] + 1, 'total' => $before['total'] + 1], $after);
        $this->assertSame($this->one('SELECT count(*) FROM menu_sections WHERE is_active'), $after['total']);
    }

    // ---- missingDefaultNames ----------------------------------------------------------------------------------

    public function test_missing_default_names_counts_in_use_items_and_sections_with_no_usable_name(): void
    {
        $language = $this->zz();
        $baseline = $this->row($this->payload(), $language->getId())['missingDefaultNames'];
        $zz = $language->getId();
        $conn = $this->em->getConnection();

        $this->inUseItem('Named ' . $this->suffix());
        $blank = $this->inUseItem('Blank ' . $this->suffix());
        $absent = $this->inUseItem('Absent ' . $this->suffix());
        $archivedBlank = $this->inUseItem('Archived ' . $this->suffix(), true);
        $conn->executeStatement("UPDATE menu_item_translations SET name = '' WHERE language_id = ? AND menu_item_id IN (?, ?)", [$zz, $blank->getId(), $archivedBlank->getId()]);
        $conn->executeStatement('DELETE FROM menu_item_translations WHERE language_id = ? AND menu_item_id = ?', [$zz, $absent->getId()]);

        $this->assertSame($baseline + 2, $this->row($this->payload(), $zz)['missingDefaultNames'], 'blank and absent count, named and archived do not');

        $menu = MenuEntitiesTest::makeMenu($this->em, $this->suffix());
        $nameless = MenuEntitiesTest::makeSection($this->em, $menu, 'Nameless ' . $this->suffix());
        $retired = MenuEntitiesTest::makeSection($this->em, $menu, 'Retired ' . $this->suffix());
        $retired->setIsActive(false);
        $this->em->flush();
        $conn->executeStatement('DELETE FROM menu_section_translations WHERE language_id = ? AND menu_section_id IN (?, ?)', [$zz, $nameless->getId(), $retired->getId()]);

        $this->assertSame($baseline + 3, $this->row($this->payload(), $zz)['missingDefaultNames'], 'an in-use section without a name counts, an inactive one does not');
    }

    public function test_missing_default_names_matches_an_independent_count_for_every_live_language(): void
    {
        foreach ($this->payload()['languages'] as $row) {
            $items = $this->one(
                'SELECT count(*) FROM menu_items i WHERE NOT COALESCE(i.is_archived, false) AND NOT EXISTS (
                    SELECT 1 FROM menu_item_translations t WHERE t.menu_item_id = i.id AND t.language_id = ? AND trim(t.name) <> \'\')',
                [$row['id']]
            );
            $sections = $this->one(
                'SELECT count(*) FROM menu_sections s WHERE s.is_active AND NOT EXISTS (
                    SELECT 1 FROM menu_section_translations t WHERE t.menu_section_id = s.id AND t.language_id = ? AND trim(t.name) <> \'\')',
                [$row['id']]
            );
            $this->assertSame($items + $sections, $row['missingDefaultNames'], $row['locale']);
        }
    }

    public function test_the_support_answers_the_same_for_one_language_as_the_payload_does(): void
    {
        $language = $this->zz();
        $this->inUseItem('Solo ' . $this->suffix());
        $this->em->getConnection()->executeStatement("UPDATE menu_item_translations SET name = '' WHERE language_id = ?", [$language->getId()]);
        $payload = $this->payload();

        foreach ($payload['languages'] as $row) {
            $entity = $this->em->find(Language::class, $row['id']);
            $this->assertSame($row['missingDefaultNames'], $this->support()->missingDefaultNames($entity), $row['locale']);
            $this->assertSame($row['deletable'], $this->support()->deletable($entity), $row['locale']);
        }
        $this->assertGreaterThan(0, $this->row($payload, $language->getId())['missingDefaultNames']);
    }

    public function test_missing_default_names_refuses_a_language_that_is_not_there(): void
    {
        $ghost = new Language();
        (new \ReflectionProperty(Language::class, 'id'))->setValue($ghost, 2147483646);

        $this->expectException(\InvalidArgumentException::class);
        $this->support()->missingDefaultNames($ghost);
    }

    // ---- deletable --------------------------------------------------------------------------------------------

    public function test_a_language_holding_nothing_is_deletable_and_the_default_never_is(): void
    {
        $fresh = $this->zz();
        $payload = $this->payload();

        $this->assertTrue($this->row($payload, $fresh->getId())['deletable']);
        $this->assertFalse($this->row($payload, $this->languageId('el_GR'))['deletable'], 'the default is refused');
        $this->assertFalse($this->row($payload, $this->languageId('en_EN'))['deletable'], 'it holds menu translations');
    }

    public function test_a_default_language_is_not_deletable_even_when_it_holds_nothing(): void
    {
        $this->em->getConnection()->executeStatement('UPDATE languages SET is_default = false');
        $this->em->clear();
        $language = $this->zz();
        $language->setIsDefault(true);
        $this->em->flush();
        $this->assertSame(0, $this->one('SELECT count(*) FROM po_string_translations WHERE language_id = ?', [$language->getId()]));

        $this->assertFalse($this->row($this->payload(), $language->getId())['deletable'], 'the delete endpoint refuses the default, so the row must not offer it');
        $language->setIsDefault(false);
        $this->em->flush();
        $this->assertTrue($this->row($this->payload(), $language->getId())['deletable'], 'the same language, no longer the default');
    }

    public function test_the_single_language_deletable_answer_refuses_the_default_even_when_it_holds_nothing(): void
    {
        // The delete guard calls this method, not the payload, and the live default holds translations anyway,
        // so only a default that holds nothing can tell whether the default clause is really in this path.
        $this->em->getConnection()->executeStatement('UPDATE languages SET is_default = false');
        $this->em->clear();
        $language = $this->zz();
        $language->setIsDefault(true);
        $this->em->flush();
        $this->assertSame(0, count($this->support()->translationHolders($language->getId())));

        $this->assertFalse($this->support()->deletable($language));
        $language->setIsDefault(false);
        $this->assertTrue($this->support()->deletable($language));
    }

    public function test_the_delete_rule_is_one_pure_predicate(): void
    {
        $plain = new Language();
        $plain->setLocale('zz_ZZ');
        $default = new Language();
        $default->setLocale('zy_ZY');
        $default->setIsDefault(true);
        $ref = new \ReflectionProperty(Language::class, 'id');
        $ref->setValue($plain, 7);
        $ref->setValue($default, 8);

        $this->assertTrue(LanguageApiSupport::isDeletable($plain, []));
        $this->assertTrue(LanguageApiSupport::isDeletable($plain, [8, 9]), 'someone else holding translations is irrelevant');
        $this->assertFalse(LanguageApiSupport::isDeletable($plain, [7]), 'it holds one');
        $this->assertFalse(LanguageApiSupport::isDeletable($default, []), 'the default holds nothing and is still refused');
        $this->assertFalse(LanguageApiSupport::isDeletable($default, [8]));
    }

    public function test_an_interface_translation_makes_a_language_undeletable(): void
    {
        $language = $this->zz();
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, 'zz.t.' . $this->suffix()), $language, 'x');
        $this->em->flush();

        $this->assertFalse($this->row($this->payload(), $language->getId())['deletable']);
    }

    public function test_an_item_translation_makes_a_language_undeletable_even_when_the_item_is_archived_and_the_name_blank(): void
    {
        $language = $this->zz();
        $item = $this->inUseItem('Gone ' . $this->suffix(), true);
        $this->em->getConnection()->executeStatement("UPDATE menu_item_translations SET name = '' WHERE language_id = ? AND menu_item_id = ?", [$language->getId(), $item->getId()]);

        $this->assertFalse(
            $this->row($this->payload(), $language->getId())['deletable'],
            'the foreign key refuses the delete whatever the row says, so the flag must too'
        );
    }

    public function test_a_section_translation_makes_a_language_undeletable(): void
    {
        $language = $this->zz();
        $menu = MenuEntitiesTest::makeMenu($this->em, $this->suffix());
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill ' . $this->suffix());
        $section->setIsActive(false);
        $this->em->flush();
        $this->assertSame(1, $this->one('SELECT count(*) FROM menu_section_translations WHERE language_id = ?', [$language->getId()]), 'the fixture really seeded the section translation');

        $this->assertFalse($this->row($this->payload(), $language->getId())['deletable']);
    }

    // ---- summary ----------------------------------------------------------------------------------------------

    public function test_summary_counts_every_language_the_active_ones_and_names_the_default(): void
    {
        $before = $this->payload()['summary'];
        // Whichever row holds the default, not the one that holds it today: moving it is this page's headline
        // action. `test_summary_default_code_is_null_when_no_row_is_marked` covers the other branch.
        $this->assertSame(
            (string) $this->em->getConnection()->fetchOne('SELECT locale FROM languages WHERE is_default'),
            $before['defaultCode'],
            'the locale, so pt_PT and pt_BR can be told apart'
        );
        $this->assertSame(count($this->payload()['languages']), $before['total']);

        $this->zz('zz_ZZ', false);
        $after = $this->payload()['summary'];

        $this->assertSame($before['total'] + 1, $after['total']);
        $this->assertSame($before['active'], $after['active'], 'an inactive language is not active');
        $this->assertSame($this->one('SELECT count(*) FROM languages WHERE is_active'), $after['active']);
    }

    public function test_summary_default_code_is_null_when_no_row_is_marked(): void
    {
        $this->em->getConnection()->executeStatement('UPDATE languages SET is_default = false');
        $this->em->clear();

        $this->assertNull($this->payload()['summary']['defaultCode']);
    }

    // ---- catalogue --------------------------------------------------------------------------------------------

    public function test_the_catalogue_has_the_designs_twenty_two_languages_with_distinct_codes_and_locales(): void
    {
        $all = LanguageCatalog::all();

        $this->assertCount(22, $all);
        $this->assertCount(22, array_unique(array_column($all, 'code')));
        $this->assertCount(22, array_unique(array_column($all, 'locale')));
        foreach ($all as $entry) {
            $this->assertSame(['code', 'locale', 'native', 'english'], array_keys($entry));
            $this->assertMatchesRegularExpression('/^[a-z]{2}_[A-Z]{2}$/', $entry['locale'], 'the locale Task 7 writes must pass the same regex the free-text escape does');
            $this->assertSame($entry['code'], substr($entry['locale'], 0, 2));
            foreach ($entry as $value) {
                $this->assertNotSame('', $value);
            }
            $this->assertLessThanOrEqual(32, mb_strlen($entry['native']), 'languages.name is varchar(32)');
        }
    }

    public function test_the_catalogue_carries_the_locales_the_live_rows_already_hold(): void
    {
        $this->assertSame('en_EN', LanguageCatalog::find('en')['locale']);
        $this->assertSame('el_GR', LanguageCatalog::find('el')['locale']);
        $this->assertSame('de_DE', LanguageCatalog::find('de')['locale']);
        $this->assertSame(['code' => 'de', 'locale' => 'de_DE', 'native' => 'Deutsch', 'english' => 'German'], LanguageCatalog::find('de'));
        $this->assertNull(LanguageCatalog::find('xx'));
        $this->assertNull(LanguageCatalog::find('DE'), 'codes are lower case');
        $this->assertNull(LanguageCatalog::find(''));
    }

    public function test_the_payload_catalogue_leaves_out_the_languages_already_added(): void
    {
        $payload = $this->payload();
        $offered = array_column($payload['catalog'], 'locale');
        $live = array_column($this->em->getConnection()->fetchAllAssociative('SELECT locale FROM languages'), 'locale');

        foreach ($live as $locale) {
            $this->assertNotContains($locale, $offered, $locale . ' is a live row');
        }
        $expected = array_values(array_filter(array_column(LanguageCatalog::all(), 'locale'), fn(string $l) => !in_array($l, $live, true)));
        $this->assertSame($expected, $offered, 'every catalogue entry whose locale is not a row, in the catalogue order');

        // And adding one spends it — whichever one is still on offer, never a named language the owner may
        // already have added through this very page.
        $entry = $this->unspentCatalogEntry();
        LanguageEntitiesTest::makeLanguage($this->em, $entry['locale'], $this->unique('Added'));
        $this->em->flush();
        $this->assertNotContains($entry['locale'], array_column($this->payload()['catalog'], 'locale'));
    }

    public function test_a_variant_of_a_listed_language_does_not_hide_its_catalogue_entry(): void
    {
        // The pair is built here rather than borrowed from the install: the rule needs a catalogue entry that is
        // still on offer AND a row sharing its two-letter code, and `de_DE`/`de_AT` only demonstrate it for as
        // long as nobody has added German. No catalogue entry uses ZZ as its region, so `xx_ZZ` is a variant of
        // `xx_XX` and is never a catalogue locale itself.
        $entry = null;
        foreach ($this->payload()['catalog'] as $candidate) {
            $variant = $candidate['code'] . '_ZZ';
            if ($this->one('SELECT count(*) FROM languages WHERE locale = ?', [$variant]) === 0) {
                $entry = $candidate;
                break;
            }
        }
        $this->assertNotNull($entry, 'the catalogue has an entry on offer whose _ZZ variant is free');
        $this->assertSame($entry['code'], substr($variant, 0, 2), 'the variant really shares the two-letter code');
        $this->assertNotContains($variant, array_column(LanguageCatalog::all(), 'locale'), 'the variant is not itself a catalogue entry');

        LanguageEntitiesTest::makeLanguage($this->em, $variant, $this->unique('Variant'));
        $this->em->flush();

        $offered = array_column($this->payload()['catalog'], 'locale');
        // Only the parent's survival is asserted: the variant cannot appear in the payload's catalogue, which is a
        // subset of LanguageCatalog::all(), and the assertion above already has it out of that list.
        $this->assertContains($entry['locale'], $offered, 'a language is its row: ' . $variant . ' and ' . $entry['locale'] . ' may coexist');
    }

    public function test_the_catalogue_keeps_the_designs_order(): void
    {
        $codes = array_column(LanguageCatalog::all(), 'code');

        $this->assertSame(['el', 'en', 'de', 'fr', 'it', 'es'], array_slice($codes, 0, 6));
        $this->assertSame('ar', end($codes));
        $offered = array_column($this->payload()['catalog'], 'code');
        $this->assertSame(array_values(array_intersect($codes, $offered)), $offered);
    }

    // ---- cost -------------------------------------------------------------------------------------------------

    private function loggedPayload(QueryLog $log): array
    {
        $em = $log->em();
        $support = new LanguageApiSupport(
            $em->getRepository(Language::class),
            $em->getRepository(PoString::class),
            $em
        );

        return (new ListLanguages($support))->payload();
    }

    public function test_the_whole_payload_costs_a_fixed_number_of_queries_however_many_languages_exist(): void
    {
        $this->inUseItem('Cost ' . $this->suffix());
        $small = new QueryLog($this->em);
        $smallPayload = $this->loggedPayload($small);

        foreach (['zz_ZZ', 'zy_ZY', 'zx_ZX', 'zw_ZW', 'zv_ZV', 'zu_ZU'] as $locale) {
            $language = $this->zz($locale);
            LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, 'zz.q.' . $this->suffix()), $language, 'x');
        }
        $this->em->flush();
        $large = new QueryLog($this->em);
        $largePayload = $this->loggedPayload($large);

        $this->assertCount(count($smallPayload['languages']) + 6, $largePayload['languages']);
        // languages, progress (interface, items, sections and missing names for every language at once), and
        // which languages hold a translation. Nothing is asked per language.
        $this->assertCount(3, $small->selects(), $small->dump());
        $this->assertCount(3, $large->selects(), $large->dump());
        $this->assertCount(3, $large->sql, 'the read only reads');
    }

    // ---- support ----------------------------------------------------------------------------------------------

    public function test_flush_writes_pending_changes(): void
    {
        $language = $this->zz();
        $language->setName('Renamed ' . $this->suffix());

        $this->support()->flush();

        $this->assertSame($language->getName(), $this->em->getConnection()->fetchOne('SELECT name FROM languages WHERE id = ?', [$language->getId()]));
    }

    public function test_flush_clears_the_shared_cache(): void
    {
        // apc.enable_cli is PHP_INI_SYSTEM, so the CLI cannot turn APCu on from phpunit.xml. The support class
        // calls apcu_clear_cache() unqualified, which PHP resolves in ITS namespace first, so a spy declared there
        // by tests/Support/apcu_clear_cache_spy.php sees the call with no change to production code.
        //
        // The spy only fires where the extension is loaded: production's guard is function_exists() with a STRING,
        // which checks the global name. Asserted first, so a bare CLI reads "no apcu" instead of "flush() is broken".
        $this->assertTrue(extension_loaded('apcu'), 'this test needs the apcu extension (DDEV has it)');
        $before = \Tests\Support\ApcuSpy::$clears;

        $this->support()->flush();

        $this->assertSame($before + 1, \Tests\Support\ApcuSpy::$clears, '/admin/graph-ql caches `languages` for 12 hours');
    }

    public function test_the_support_exposes_its_repositories_and_entity_manager(): void
    {
        $support = $this->support();

        $this->assertSame($this->em, $support->em());
        $this->assertInstanceOf(\Domain\Repositories\LanguagesRepository::class, $support->languages());
        $this->assertInstanceOf(\Domain\Repositories\PoStringsRepository::class, $support->strings());
    }

    // ---- the route --------------------------------------------------------------------------------------------

    public function test_the_route_is_registered_in_the_admin_group(): void
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        $callable = null;
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            if ($route->getPattern() === '/admin/api/languages' && in_array('GET', $route->getMethods(), true)) {
                $callable = $route->getCallable();
            }
        }
        $this->assertSame(ListLanguages::class, $callable, 'GET /admin/api/languages maps to ListLanguages');
    }

    // ---- write helpers ----------------------------------------------------------------------------------------

    private function post(?array $body): \Psr\Http\Message\ResponseInterface
    {
        return $this->call(CreateLanguage::class, 'POST', '/admin/api/languages', $body);
    }

    private function put(int|string $id, ?array $body): \Psr\Http\Message\ResponseInterface
    {
        return $this->call(UpdateLanguage::class, 'PUT', '/admin/api/languages/' . $id, $body, ['id' => (string) $id]);
    }

    private function makeDefault(int|string $id): \Psr\Http\Message\ResponseInterface
    {
        return $this->call(SetDefaultLanguage::class, 'PUT', '/admin/api/languages/' . $id . '/default', null, ['id' => (string) $id]);
    }

    private function delete(int|string $id): \Psr\Http\Message\ResponseInterface
    {
        return $this->call(DeleteLanguage::class, 'DELETE', '/admin/api/languages/' . $id, null, ['id' => (string) $id]);
    }

    /**
     * A catalogue entry the install has not spent yet, as the add picker offers it.
     *
     * Never a named code: the owner adding German through this very endpoint would make a test that posts
     * `code: 'de'` answer 422 duplicate locale, and the first catalogue entry left is always addable.
     */
    private function unspentCatalogEntry(): array
    {
        $catalog = $this->payload()['catalog'];
        $this->assertNotEmpty($catalog, 'the catalogue has an entry left to add');

        return $catalog[0];
    }

    /** The id of the language that is the default right now. The screen's headline action moves it. */
    private function defaultId(): int
    {
        $id = $this->one('SELECT id FROM languages WHERE is_default');
        $this->assertGreaterThan(0, $id, 'one language is the default');

        return $id;
    }

    /** @return array|null the language row with this locale */
    private function rowByLocale(array $payload, string $locale): ?array
    {
        foreach ($payload['languages'] as $row) {
            if ($row['locale'] === $locale) {
                return $row;
            }
        }
        return null;
    }

    private function fields(\Psr\Http\Message\ResponseInterface $response): array
    {
        return $this->json($response)['error']['fields'] ?? [];
    }

    private function message(\Psr\Http\Message\ResponseInterface $response): string
    {
        return $this->json($response)['error']['message'] ?? '';
    }

    private function languageCount(): int
    {
        return $this->one('SELECT count(*) FROM languages');
    }

    /**
     * Gives the language a name on every in-use item and active section, so it can pass the make-default guard.
     * One statement per table: the live install has 687 in-use items, and 687 round trips would make every test
     * that needs a promotable language too slow to keep.
     */
    private function completeNames(Language $language): void
    {
        $conn = $this->em->getConnection();
        $id = $language->getId();
        $conn->executeStatement(
            "INSERT INTO menu_item_translations (menu_item_id, language_id, name)
             SELECT i.id, ?, 'zz' FROM menu_items i WHERE NOT COALESCE(i.is_archived, false)
               AND NOT EXISTS (SELECT 1 FROM menu_item_translations t WHERE t.menu_item_id = i.id AND t.language_id = ?)",
            [$id, $id]
        );
        $conn->executeStatement("UPDATE menu_item_translations SET name = 'zz' WHERE language_id = ? AND TRIM(name) = ''", [$id]);
        $conn->executeStatement(
            "INSERT INTO menu_section_translations (menu_section_id, language_id, name)
             SELECT s.id, ?, 'zz' FROM menu_sections s WHERE s.is_active
               AND NOT EXISTS (SELECT 1 FROM menu_section_translations t WHERE t.menu_section_id = s.id AND t.language_id = ?)",
            [$id, $id]
        );
        $conn->executeStatement("UPDATE menu_section_translations SET name = 'zz' WHERE language_id = ? AND TRIM(name) = ''", [$id]);
        $this->em->clear();
    }

    /**
     * Records every row `languages` is updated in, in the order PostgreSQL writes them, into a temporary table.
     *
     * A row-level AFTER trigger is the only observer that sees the order of two statements inside somebody else's
     * transaction: the endpoint runs on the test's own connection, so nothing outside it can look in while it
     * works. The temp table, the function and the trigger all live in the test's transaction and go with its
     * rollback. Deliberately unconditional — a trigger that fired only on a real change could not tell a
     * statement that was never issued from one that rewrote the same value.
     */
    private function auditDefaultChanges(): void
    {
        $this->em->getConnection()->executeStatement(
            "CREATE TEMP TABLE zz_default_audit (seq serial PRIMARY KEY, language_id int, was_default bool, now_default bool);
             CREATE FUNCTION pg_temp.zz_audit_default() RETURNS trigger AS \$fn\$
             BEGIN
                INSERT INTO zz_default_audit (language_id, was_default, now_default) VALUES (NEW.id, OLD.is_default, NEW.is_default);
                RETURN NULL;
             END;
             \$fn\$ LANGUAGE plpgsql;
             CREATE TRIGGER zz_audit_default_trg AFTER UPDATE ON languages FOR EACH ROW
                EXECUTE FUNCTION pg_temp.zz_audit_default();"
        );
    }

    /** @return array<int, array{0: int, 1: bool, 2: bool}> [language id, before, after], in the order they happened */
    private function defaultChanges(): array
    {
        return array_map(
            fn(array $row) => [(int) $row['language_id'], (bool) $row['was_default'], (bool) $row['now_default']],
            $this->em->getConnection()->fetchAllAssociative('SELECT language_id, was_default, now_default FROM zz_default_audit ORDER BY seq')
        );
    }

    // ---- create -----------------------------------------------------------------------------------------------

    public function test_create_from_a_catalogue_code_writes_that_catalogues_locale_and_name(): void
    {
        $before = $this->payload();
        $entry = $this->unspentCatalogEntry();

        $response = $this->post(['code' => $entry['code']]);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $payload = $this->json($response);
        $row = $this->rowByLocale($payload, $entry['locale']);
        $this->assertNotNull($row, 'the new language is in the answer');
        $this->assertSame(
            [$entry['code'], $entry['locale'], $entry['native'], $entry['english']],
            [$row['code'], $row['locale'], $row['nativeName'], $row['englishName']],
            'the catalogue entry, written as the catalogue has it'
        );
        $this->assertSame($entry['locale'], $this->em->getConnection()->fetchOne('SELECT locale FROM languages WHERE id = ?', [$row['id']]));
        $this->assertSame(count($before['languages']) + 1, $payload['summary']['total'], 'the summary is recounted');
        $this->assertNotContains($entry['locale'], array_column($payload['catalog'], 'locale'), 'the catalogue entry is spent');
    }

    public function test_a_created_language_is_active_and_is_not_the_default(): void
    {
        // Active, because the Κείμενα tab renders one input per ACTIVE language: a language added inactive could
        // not be translated at all, which is the only reason the owner adds one.
        $entry = $this->unspentCatalogEntry();
        $default = $this->defaultId();

        $row = $this->rowByLocale($this->json($this->post(['code' => $entry['code']])), $entry['locale']);

        $this->assertTrue($row['isActive']);
        $this->assertFalse($row['isDefault']);
        $this->assertSame($default, $this->defaultId(), 'the default is untouched');
    }

    public function test_create_accepts_a_free_locale_with_its_own_name(): void
    {
        $name = $this->unique('Zed');

        $response = $this->post(['locale' => 'zz_ZZ', 'name' => $name]);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->rowByLocale($this->json($response), 'zz_ZZ');
        $this->assertSame($name, $row['nativeName']);
        $this->assertSame($name, $row['englishName'], 'the catalogue does not list it');
    }

    public function test_create_accepts_a_bare_two_letter_locale(): void
    {
        $response = $this->post(['locale' => 'zz', 'name' => $this->unique('Zed')]);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull($this->rowByLocale($this->json($response), 'zz'), '^[a-z]{2}(_[A-Z]{2})?$ makes the region optional');
    }

    public function test_a_variant_is_accepted_beside_a_language_that_shares_its_two_letter_code(): void
    {
        $this->assertSame(201, $this->post(['locale' => 'pt_PT', 'name' => $this->unique('Portugues')])->getStatusCode());

        $response = $this->post(['locale' => 'pt_BR', 'name' => $this->unique('Brasileiro')]);

        $this->assertSame(201, $response->getStatusCode(), 'a language is its row: pt_BR may stand beside pt_PT');
        $payload = $this->json($response);
        $this->assertNotNull($this->rowByLocale($payload, 'pt_PT'));
        $this->assertNotNull($this->rowByLocale($payload, 'pt_BR'));
    }

    public function test_create_refuses_an_unknown_or_malformed_catalogue_code(): void
    {
        $before = $this->languageCount();

        foreach (['xx', 'DE', 'de_DE', '', 7] as $code) {
            $response = $this->post(['code' => $code]);
            $this->assertSame(422, $response->getStatusCode(), var_export($code, true));
            $this->assertSame(LanguageInput::CODE_UNKNOWN, $this->fields($response)['code'] ?? null, var_export($code, true));
        }
        $this->assertSame($before, $this->languageCount(), 'nothing was written');
    }

    public function test_create_refuses_a_malformed_locale(): void
    {
        foreach (['ZZ', 'zzz', 'zz_zz', 'zz_ZZZ', 'zz-ZZ', 'z', '', 'zz_ZZ ex', 42, null] as $locale) {
            $response = $this->post(['locale' => $locale, 'name' => $this->unique('Zed')]);
            $this->assertSame(422, $response->getStatusCode(), var_export($locale, true));
            $this->assertSame(LanguageInput::LOCALE_INVALID, $this->fields($response)['locale'] ?? null, var_export($locale, true));
        }
    }

    public function test_create_needs_a_code_or_a_locale(): void
    {
        $response = $this->post([]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['locale', 'name'], array_keys($this->fields($response)));
    }

    public function test_create_refuses_a_duplicate_locale_and_a_duplicate_name(): void
    {
        $duplicateLocale = $this->post(['locale' => 'el_GR', 'name' => $this->unique('Zed')]);
        $duplicateName = $this->post(['locale' => 'zz_ZZ', 'name' => 'Ελληνικά']);

        $this->assertSame(422, $duplicateLocale->getStatusCode());
        $this->assertSame(LanguageGuards::LOCALE_TAKEN, $this->fields($duplicateLocale)['locale'] ?? null);
        $this->assertSame(422, $duplicateName->getStatusCode());
        $this->assertSame(LanguageGuards::NAME_TAKEN, $this->fields($duplicateName)['name'] ?? null);
        $this->assertSame(1, $this->one("SELECT count(*) FROM languages WHERE locale IN ('el_GR', 'zz_ZZ')"), 'only el_GR is there: neither body was written');
    }

    public function test_a_name_outside_one_to_thirty_two_characters_is_refused(): void
    {
        $this->assertSame(422, $this->post(['locale' => 'zz_ZZ', 'name' => ''])->getStatusCode());
        $this->assertSame(422, $this->post(['locale' => 'zz_ZZ', 'name' => '   '])->getStatusCode(), 'whitespace is not a name');
        $tooLong = $this->post(['locale' => 'zz_ZZ', 'name' => str_repeat('ά', 33)]);
        $this->assertSame(422, $tooLong->getStatusCode(), 'languages.name is varchar(32), counted in characters');
        $this->assertSame(LanguageInput::NAME_INVALID, $this->fields($tooLong)['name'] ?? null);

        $this->assertSame(201, $this->post(['locale' => 'zz_ZZ', 'name' => str_repeat('ά', 32)])->getStatusCode(), '32 fits');
    }

    public function test_a_position_outside_zero_to_nine_hundred_ninety_nine_is_refused(): void
    {
        foreach ([-1, 1000, 1.5, '5', true, null] as $position) {
            $response = $this->post(['locale' => 'zz_ZZ', 'name' => $this->unique('Zed'), 'position' => $position]);
            $this->assertSame(422, $response->getStatusCode(), var_export($position, true));
            $this->assertSame(LanguageInput::POSITION_INVALID, $this->fields($response)['position'] ?? null, var_export($position, true));
        }

        foreach ([0, 999] as $position) {
            $response = $this->post(['locale' => 'zz_ZZ', 'name' => $this->unique('Zed'), 'position' => $position]);
            $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
            $this->assertSame($position, $this->rowByLocale($this->json($response), 'zz_ZZ')['position']);
            $this->em->getConnection()->executeStatement("DELETE FROM languages WHERE locale = 'zz_ZZ'");
            $this->em->clear();
        }
    }

    public function test_a_position_left_out_appends_and_never_passes_nine_hundred_ninety_nine(): void
    {
        $max = $this->one('SELECT COALESCE(MAX(position), -1) FROM languages');

        $appended = $this->post(['locale' => 'zz_ZZ', 'name' => $this->unique('Zed')]);

        $this->assertSame($max + 1, $this->rowByLocale($this->json($appended), 'zz_ZZ')['position']);
        $this->zz('zy_ZY', true, 999);
        $capped = $this->post(['locale' => 'zx_ZX', 'name' => $this->unique('Zed')]);
        $this->assertSame(999, $this->rowByLocale($this->json($capped), 'zx_ZX')['position'], 'min(max + 1, 999)');
    }

    public function test_present_but_wrong_keys_are_reported_one_by_one_and_nothing_is_written(): void
    {
        $before = $this->languageCount();

        $response = $this->post(['locale' => 'ZZ', 'name' => '', 'position' => 1000, 'isActive' => 'yes']);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('validation', $this->json($response)['error']['code']);
        $this->assertSame(['locale', 'name', 'position', 'isActive'], array_keys($this->fields($response)));
        $this->assertSame($before, $this->languageCount());
    }

    public function test_create_refuses_a_present_is_default_whatever_its_value(): void
    {
        // Not 409: a language being added has no state to conflict with. Not honoured either way — the list is
        // where the default is set, and a silently dropped key is what the 422 rule exists to prevent.
        $before = $this->languageCount();

        foreach ([true, false, 'yes', null] as $value) {
            $response = $this->post(['locale' => 'zz_ZZ', 'name' => $this->unique('Zed'), 'isDefault' => $value]);
            $this->assertSame(422, $response->getStatusCode(), var_export($value, true));
            $this->assertSame(LanguageInput::DEFAULT_ON_CREATE, $this->fields($response)['isDefault'] ?? null, var_export($value, true));
        }
        $this->assertSame($before, $this->languageCount(), 'nothing was written');
    }

    public function test_create_refuses_a_body_that_is_not_an_object(): void
    {
        $response = $this->post(null);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('bad_request', $this->json($response)['error']['code']);
    }

    // ---- update -----------------------------------------------------------------------------------------------

    public function test_update_writes_only_the_keys_that_are_there(): void
    {
        $language = $this->zz('zz_ZZ', true, 4);
        $name = $this->unique('Renamed');

        $response = $this->put($language->getId(), ['name' => $name, 'position' => 7]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->row($this->json($response), $language->getId());
        $this->assertSame([$name, 7, true, 'zz_ZZ'], [$row['nativeName'], $row['position'], $row['isActive'], $row['locale']]);
        $this->assertSame($name, $this->em->getConnection()->fetchOne('SELECT name FROM languages WHERE id = ?', [$language->getId()]));

        $this->put($language->getId(), ['isActive' => false]);
        $kept = $this->row($this->payload(), $language->getId());
        $this->assertSame([$name, 7, false], [$kept['nativeName'], $kept['position'], $kept['isActive']], 'the keys left out are untouched');
    }

    public function test_update_refuses_present_but_wrong_keys_and_writes_nothing(): void
    {
        $language = $this->zz('zz_ZZ', true, 4);
        $name = $language->getName();

        $response = $this->put($language->getId(), ['name' => str_repeat('a', 33), 'position' => -1, 'isActive' => 1]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['name', 'position', 'isActive'], array_keys($this->fields($response)));
        $this->assertSame([$name, 4], [
            $this->em->getConnection()->fetchOne('SELECT name FROM languages WHERE id = ?', [$language->getId()]),
            $this->one('SELECT position FROM languages WHERE id = ?', [$language->getId()]),
        ]);
    }

    public function test_update_refuses_a_name_another_language_already_holds_but_accepts_the_languages_own(): void
    {
        $language = $this->zz();

        $taken = $this->put($language->getId(), ['name' => 'Ελληνικά']);
        $itsOwn = $this->put($language->getId(), ['name' => $language->getName()]);

        $this->assertSame(422, $taken->getStatusCode());
        $this->assertSame(LanguageGuards::NAME_TAKEN, $this->fields($taken)['name'] ?? null);
        $this->assertSame(200, $itsOwn->getStatusCode(), 'resending the stored name is not a duplicate');
    }

    public function test_the_locale_of_a_language_cannot_be_changed(): void
    {
        $language = $this->zz();

        $response = $this->put($language->getId(), ['locale' => 'zy_ZY', 'code' => 'de']);

        $this->assertSame(422, $response->getStatusCode(), 'a key that cannot be honoured is refused, never ignored');
        $this->assertSame(['locale' => LanguageInput::LOCALE_FIXED, 'code' => LanguageInput::LOCALE_FIXED], $this->fields($response));
        $this->assertSame('zz_ZZ', $this->em->getConnection()->fetchOne('SELECT locale FROM languages WHERE id = ?', [$language->getId()]));
    }

    public function test_deactivating_the_default_language_is_refused(): void
    {
        $default = $this->defaultId();

        $response = $this->put($default, ['isActive' => false]);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('conflict', $this->json($response)['error']['code']);
        $this->assertSame(LanguageGuards::DEFAULT_DEACTIVATE, $this->message($response));
        $this->assertTrue((bool) $this->em->getConnection()->fetchOne('SELECT is_active FROM languages WHERE id = ?', [$default]));
    }

    public function test_an_already_inactive_default_may_be_sent_is_active_false_again(): void
    {
        // The deactivate refusal is about the transition, not the submitted value, exactly as the Staff page's
        // is: a default that is somehow already inactive is a state to be repaired, and refusing every save of
        // it would be the screen refusing to help. `DefaultLanguage` falls back to the first active language,
        // so the install still works while that is true.
        $conn = $this->em->getConnection();
        $language = $this->zz('zz_ZZ', false);
        $conn->executeStatement('UPDATE languages SET is_default = false');
        $conn->executeStatement('UPDATE languages SET is_default = true WHERE id = ?', [$language->getId()]);
        $this->em->clear();

        $response = $this->put($language->getId(), ['isActive' => false]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertFalse((bool) $conn->fetchOne('SELECT is_active FROM languages WHERE id = ?', [$language->getId()]));
        $this->assertSame($language->getId(), $this->defaultId(), 'it is still the default, and still inactive');
    }

    public function test_the_default_cannot_be_demoted_or_promoted_through_a_plain_update(): void
    {
        $default = $this->defaultId();
        $other = $this->zz();

        $demote = $this->put($default, ['isDefault' => false]);
        $promote = $this->put($other->getId(), ['isDefault' => true]);
        $noop = $this->put($other->getId(), ['isDefault' => false]);

        $this->assertSame(409, $demote->getStatusCode());
        $this->assertSame(LanguageGuards::DEFAULT_DEMOTE, $this->message($demote));
        $this->assertSame(409, $promote->getStatusCode());
        $this->assertSame(LanguageGuards::DEFAULT_ELSEWHERE, $this->message($promote));
        $this->assertSame(200, $noop->getStatusCode(), 'resending the stored state changes nothing');
        $this->assertSame($default, $this->defaultId());
    }

    public function test_an_update_answers_the_whole_payload(): void
    {
        $language = $this->zz();

        $payload = $this->json($this->put($language->getId(), ['isActive' => false]));

        $this->assertSame(['languages', 'catalog', 'summary'], array_keys($payload));
        $this->assertSame($this->one('SELECT count(*) FROM languages WHERE is_active'), $payload['summary']['active'], 'the summary is recounted');
    }

    // ---- the default switch -----------------------------------------------------------------------------------

    public function test_making_a_language_the_default_clears_the_old_one_first_in_one_transaction(): void
    {
        $previous = $this->defaultId();
        $language = $this->zz('zz_ZZ', true, 5);
        $this->completeNames($language);
        $id = $language->getId();
        $this->auditDefaultChanges();

        $response = $this->makeDefault($id);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(
            [[$previous, true, false], [$id, false, true]],
            $this->defaultChanges(),
            'the old default is cleared BEFORE the new one is set: the partial unique index cannot be deferred, so the other order is a 23505'
        );
        $this->assertSame(1, $this->one('SELECT count(*) FROM languages WHERE is_default'));
        $this->assertSame($id, $this->defaultId());
        $payload = $this->json($response);
        $this->assertTrue($this->row($payload, $id)['isDefault'], 'the answer shows the new default, not the identity map it was read from');
        $this->assertFalse($this->row($payload, $previous)['isDefault']);
        $this->assertSame('zz_ZZ', $payload['summary']['defaultCode'], 'the locale identifies the default, not the shared code');
    }

    public function test_the_partial_unique_index_is_there_and_cannot_be_deferred(): void
    {
        // What makes the order above load-bearing rather than a style choice.
        $index = $this->em->getConnection()->fetchAssociative(
            "SELECT indisunique, indimmediate, pg_get_expr(indpred, indrelid) AS predicate
             FROM pg_index WHERE indexrelid = 'languages_single_default_uniq'::regclass"
        );

        $this->assertTrue((bool) $index['indisunique']);
        $this->assertTrue((bool) $index['indimmediate'], 'it is checked per statement, so two defaults never coexist, not even briefly');
        $this->assertSame('is_default', $index['predicate']);
    }

    public function test_promoting_the_language_that_is_already_the_default_changes_nothing(): void
    {
        $default = $this->defaultId();
        $this->auditDefaultChanges();

        $response = $this->makeDefault($default);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->defaultChanges(), 'resending the stored state writes nothing at all — not even an UPDATE of the same value');
        $this->assertSame($default, $this->defaultId());
    }

    public function test_an_inactive_language_cannot_become_the_default(): void
    {
        $default = $this->defaultId();
        $language = $this->zz('zz_ZZ', false);
        $this->completeNames($language);

        $response = $this->makeDefault($language->getId());

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(LanguageGuards::DEFAULT_INACTIVE, $this->message($response));
        $this->assertSame($default, $this->defaultId(), 'the default did not move');
    }

    public function test_a_language_missing_menu_names_cannot_become_the_default_and_the_refusal_carries_the_count(): void
    {
        // A language of this test's own, never a live one: what the owner is missing names in is exactly what
        // this screen is for, and a language added a moment ago is missing every name there is.
        $default = $this->defaultId();
        $language = $this->zz();
        $missing = $this->row($this->payload(), $language->getId())['missingDefaultNames'];
        $this->assertGreaterThan(0, $missing, 'a language added a moment ago has no menu names at all');

        $response = $this->makeDefault($language->getId());

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(LanguageGuards::missingNamesRefusal($missing), $this->message($response));
        $this->assertStringContainsString((string) $missing, $this->message($response), 'the screen can say how many before the click');
        $this->assertSame($default, $this->defaultId(), 'the default did not move');
    }

    public function test_the_missing_names_refusal_counts_in_singular_and_plural(): void
    {
        $this->assertStringContainsString('1 είδος ή κατηγορία', LanguageGuards::missingNamesRefusal(1));
        $this->assertStringContainsString('30 είδη ή κατηγορίες', LanguageGuards::missingNamesRefusal(30));
    }

    // ---- delete -----------------------------------------------------------------------------------------------

    public function test_deleting_a_language_that_holds_nothing_removes_it_and_gives_its_catalogue_entry_back(): void
    {
        $entry = $this->unspentCatalogEntry();
        $this->assertSame(201, $this->post(['code' => $entry['code']])->getStatusCode());
        $id = $this->one('SELECT id FROM languages WHERE locale = ?', [$entry['locale']]);

        $response = $this->delete($id);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $payload = $this->json($response);
        $this->assertSame(['languages', 'catalog', 'summary'], array_keys($payload));
        $this->assertNull($this->row($payload, $id));
        $this->assertSame(0, $this->one('SELECT count(*) FROM languages WHERE id = ?', [$id]));
        $this->assertContains($entry['locale'], array_column($payload['catalog'], 'locale'), 'the catalogue offers it again');
    }

    public function test_deleting_the_default_language_is_refused(): void
    {
        $default = $this->defaultId();

        $response = $this->delete($default);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(LanguageGuards::DEFAULT_DELETE, $this->message($response), 'the default clause answers before anything it holds');
        $this->assertSame(1, $this->one('SELECT count(*) FROM languages WHERE id = ?', [$default]));
    }

    public function test_deleting_a_language_that_holds_translations_is_refused_naming_each_kind(): void
    {
        $interface = $this->zz('zz_ZZ');
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, 'zz.del.' . $this->suffix()), $interface, 'x');
        $this->em->flush();
        $menuOnly = $this->zz('zy_ZY');
        $this->inUseItem('Held ' . $this->suffix()); // seeds a name in every active language, so in both of them

        $both = $this->delete($interface->getId());
        $menu = $this->delete($menuOnly->getId());

        $this->assertSame(409, $both->getStatusCode());
        $this->assertSame(LanguageGuards::heldBy(['interface' => 1, 'items' => 1, 'sections' => 1]), $this->message($both));
        $this->assertSame(409, $menu->getStatusCode());
        $this->assertSame(LanguageGuards::heldBy(['interface' => 0, 'items' => 1, 'sections' => 1]), $this->message($menu), 'no interface clause when there is none');
        $this->assertSame(2, $this->one('SELECT count(*) FROM languages WHERE id IN (?, ?)', [$interface->getId(), $menuOnly->getId()]));
    }

    public function test_the_delete_refusal_names_what_the_language_holds(): void
    {
        $this->assertNull(LanguageGuards::heldBy(['interface' => 0, 'items' => 0, 'sections' => 0]));
        $this->assertSame('Η γλώσσα έχει 1 μετάφραση κειμένου — απενεργοποιήστε την αντί να διαγραφεί', LanguageGuards::heldBy(['interface' => 1, 'items' => 0, 'sections' => 0]));
        $this->assertSame('Η γλώσσα έχει 2 ονόματα ειδών — απενεργοποιήστε την αντί να διαγραφεί', LanguageGuards::heldBy(['interface' => 0, 'items' => 2, 'sections' => 0]));
        $this->assertSame('Η γλώσσα έχει 3 μεταφράσεις κειμένων και 1 όνομα κατηγορίας — απενεργοποιήστε την αντί να διαγραφεί', LanguageGuards::heldBy(['interface' => 3, 'items' => 0, 'sections' => 1]));
        $this->assertSame('Η γλώσσα έχει 1 μετάφραση κειμένου, 2 ονόματα ειδών και 3 ονόματα κατηγοριών — απενεργοποιήστε την αντί να διαγραφεί', LanguageGuards::heldBy(['interface' => 1, 'items' => 2, 'sections' => 3]));
    }

    public function test_the_support_counts_what_a_language_holds_per_kind(): void
    {
        $language = $this->zz();
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, 'zz.c.' . $this->suffix()), $language, 'x');
        $this->em->flush();
        $this->inUseItem('Counted ' . $this->suffix());

        $this->assertSame(['interface' => 1, 'items' => 1, 'sections' => 1], $this->support()->translationCounts($language->getId()));
        $this->assertSame(['interface' => 0, 'items' => 0, 'sections' => 0], $this->support()->translationCounts(2147483646), 'a language that is not there holds nothing');
    }

    // ---- which 23505 is a taken value -------------------------------------------------------------------------

    /**
     * The four messages below are the real ones, captured from this install by running each violation through
     * `Connection::executeStatement()` inside a savepoint. All four arrive as the same
     * `UniqueConstraintViolationException`, which is exactly why the catch cannot assume a taken value.
     */
    public static function uniqueViolationMessages(): array
    {
        $message = fn(string $index, string $detail) => 'An exception occurred while executing a query: SQLSTATE[23505]: '
            . 'Unique violation: 7 ERROR:  duplicate key value violates unique constraint "' . $index . '"' . "\n"
            . 'DETAIL:  Key (' . $detail . ') already exists.';

        return [
            'a locale another language holds' => [$message('languages_locale_uniq', 'locale)=(el_GR'), 'locale'],
            'a name another language holds' => [$message('languages_name_uniq', 'name)=(Ελληνικά'), 'name'],
            'a second default' => [$message('languages_single_default_uniq', 'is_default)=(t'), null],
            'a desynced languages_id_seq' => [$message('idx_16413_primary', 'id)=(1'), null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('uniqueViolationMessages')]
    public function test_only_the_locale_and_name_indexes_are_read_as_a_taken_value(string $driverMessage, ?string $field): void
    {
        $this->assertSame($field, LanguageGuards::fieldForUniqueViolation($driverMessage));
    }

    public function test_a_violation_naming_no_index_is_not_a_taken_value_either(): void
    {
        $this->assertNull(LanguageGuards::fieldForUniqueViolation('SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint'));
        $this->assertNull(LanguageGuards::fieldForUniqueViolation(''));
        // The field the mapping names is the field the answer carries, so a swap of the two cannot pass.
        $this->assertSame(LanguageGuards::LOCALE_TAKEN, LanguageGuards::takenMessage('locale'));
        $this->assertSame(LanguageGuards::NAME_TAKEN, LanguageGuards::takenMessage('name'));
    }

    // ---- ids --------------------------------------------------------------------------------------------------

    public function test_every_endpoint_that_takes_an_id_answers_404_for_one_that_cannot_exist(): void
    {
        // 3000000000 is past int4: bound against an id column it makes PostgreSQL raise 22003, which used to be a
        // 500. RouteId caps it, so it is a plain "not found" like any other stale link.
        foreach (['999999', '3000000000'] as $id) {
            foreach ([$this->put($id, ['name' => 'X']), $this->makeDefault($id), $this->delete($id)] as $response) {
                $this->assertSame(404, $response->getStatusCode(), $id);
                $this->assertSame('not_found', $this->json($response)['error']['code'], $id);
            }
        }
    }

    // ---- the routes -------------------------------------------------------------------------------------------

    private function routes(): array
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        $routes = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $routes[] = [$method . ' ' . $route->getPattern(), $route->getCallable()];
            }
        }
        return $routes;
    }

    public function test_the_write_routes_are_registered_in_the_admin_group(): void
    {
        $routes = $this->routes();
        $byPattern = [];
        foreach ($routes as [$key, $callable]) {
            $byPattern[$key] = $callable;
        }

        $this->assertSame(CreateLanguage::class, $byPattern['POST /admin/api/languages'] ?? null);
        $this->assertSame(UpdateLanguage::class, $byPattern['PUT /admin/api/languages/{id:[0-9]+}'] ?? null);
        $this->assertSame(SetDefaultLanguage::class, $byPattern['PUT /admin/api/languages/{id:[0-9]+}/default'] ?? null);
        $this->assertSame(DeleteLanguage::class, $byPattern['DELETE /admin/api/languages/{id:[0-9]+}'] ?? null);
    }

    public function test_the_default_route_is_declared_before_the_id_route(): void
    {
        $patterns = array_column($this->routes(), 0);

        $this->assertLessThan(
            array_search('PUT /admin/api/languages/{id:[0-9]+}', $patterns, true),
            array_search('PUT /admin/api/languages/{id:[0-9]+}/default', $patterns, true),
            'fixed sub-paths go first, as every other section in this file does'
        );
    }
}
