<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Languages\LanguageApiSupport;
use Application\Actions\Admin\Api\Languages\ListLanguages;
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
        $payload = $this->payload();
        $en = $this->row($payload, $this->languageId('en_EN'));
        $el = $this->row($payload, $this->languageId('el_GR'));

        $this->assertSame(['en', 'en_EN', 'English', 'English', true, false, 0], [$en['code'], $en['locale'], $en['nativeName'], $en['englishName'], $en['isActive'], $en['isDefault'], $en['position']]);
        $this->assertSame(['el', 'el_GR', 'Ελληνικά', 'Greek', true, true, 1], [$el['code'], $el['locale'], $el['nativeName'], $el['englishName'], $el['isActive'], $el['isDefault'], $el['position']]);
        $this->assertIsInt($en['id']);
        $this->assertIsInt($en['missingDefaultNames']);
        $this->assertIsBool($en['deletable']);
        $this->assertIsInt($en['progress']['items']['done']);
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
        $this->assertSame('el', $before['defaultCode']);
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

        $this->assertNotContains('en_EN', $offered, 'English is a live row');
        $this->assertNotContains('el_GR', $offered, 'Greek is a live row');
        $this->assertContains('de_DE', $offered);
        $live = array_column($this->em->getConnection()->fetchAllAssociative('SELECT locale FROM languages'), 'locale');
        $expected = array_values(array_filter(array_column(LanguageCatalog::all(), 'locale'), fn(string $l) => !in_array($l, $live, true)));
        $this->assertSame($expected, $offered, 'every catalogue entry whose locale is not a row, in the catalogue order');

        LanguageEntitiesTest::makeLanguage($this->em, 'de_DE', 'Deutsch ' . $this->suffix());
        $this->em->flush();
        $this->assertNotContains('de_DE', array_column($this->payload()['catalog'], 'locale'));
    }

    public function test_a_variant_of_a_listed_language_does_not_hide_its_catalogue_entry(): void
    {
        LanguageEntitiesTest::makeLanguage($this->em, 'de_AT', 'Deutsch (AT) ' . $this->suffix());
        $this->em->flush();

        $this->assertContains('de_DE', array_column($this->payload()['catalog'], 'locale'), 'a language is its row: de_AT and de_DE may coexist');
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
}
