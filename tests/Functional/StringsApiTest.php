<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Languages\LanguageApiSupport;
use Domain\Services\ApcuCache;
use Application\Actions\Admin\Api\Strings\ListStrings;
use Application\Actions\Admin\Api\Strings\SetTranslation;
use Application\Services\Translator;
use Domain\Entities\Language;
use Domain\Entities\PoString;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Tests\Support\ApiTestCase;
use Tests\Support\QueryLog;


/**
 * The Κείμενα tab's API. The live install is the fixture for the catalogue-sized numbers, and it is never assumed
 * to be any particular size: every expectation is either a delta over a baseline taken in the same test or an
 * independent SQL formulation of the same rule. Languages the tests need are throwaway `zz_*`/`zy_*` locales (and
 * an `el_CY` where a second row of the source language is the point), and strings carry a random suffix so a
 * search can narrow the store down to the rows the test made.
 */
final class StringsApiTest extends ApiTestCase
{
    private function suffix(): string
    {
        return bin2hex(random_bytes(4));
    }

    private function get(string $query = ''): ResponseInterface
    {
        return $this->call(ListStrings::class, 'GET', '/admin/api/strings' . $query);
    }

    private function payload(string $query = ''): array
    {
        $response = $this->get($query);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response);
    }

    private function put(int|string $id, ?array $body): ResponseInterface
    {
        return $this->call(SetTranslation::class, 'PUT', '/admin/api/strings/' . $id, $body, ['id' => (string) $id]);
    }

    private function zz(string $locale = 'zz_ZZ', bool $active = true, int $position = 0): Language
    {
        $language = LanguageEntitiesTest::makeLanguage($this->em, $locale, 'Zed ' . $this->suffix(), $active, $position);
        $this->em->flush();
        return $language;
    }

    private function str(string $label, bool $active = true): PoString
    {
        $string = LanguageEntitiesTest::makeString($this->em, $label, $active);
        $this->em->flush();
        return $string;
    }

    private function translate(PoString $string, Language $language, string $text): void
    {
        LanguageEntitiesTest::makeTranslation($this->em, $string, $language, $text);
        $this->em->flush();
    }

    /** A translation in every language the editor shows a column for, whatever the install holds. */
    private function translateEverywhere(PoString $string, string $text): void
    {
        foreach ($this->targetIds() as $id) {
            LanguageEntitiesTest::makeTranslation($this->em, $string, $this->em->find(Language::class, $id), $text);
        }
        $this->em->flush();
    }

    /**
     * The language ids the editor must show a column for, read independently of the code under test: active, and
     * not the language the labels are already written in.
     *
     * @return int[]
     */
    private function targetIds(): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT id FROM languages WHERE is_active AND substr(locale, 1, 2) <> ? ORDER BY position, id',
            [LanguageApiSupport::SOURCE_CODE]
        ));
    }

    private function one(string $sql, array $params = []): int
    {
        return (int) $this->em->getConnection()->fetchOne($sql, $params);
    }

    /** @return array<int, array> the served rows by string id */
    private function byId(array $payload): array
    {
        $out = [];
        foreach ($payload['strings'] as $row) {
            $out[$row['id']] = $row;
        }
        return $out;
    }

    private function translationsOf(int $stringId): int
    {
        return $this->one('SELECT count(*) FROM po_string_translations WHERE po_string_id = ?', [$stringId]);
    }

    // ---- the page ---------------------------------------------------------------------------------------------

    public function test_the_default_page_is_the_first_fifty_rows_of_the_store(): void
    {
        $total = $this->one('SELECT count(*) FROM po_strings');
        $payload = $this->payload();

        $this->assertSame(['strings', 'total', 'page', 'pages'], array_keys($payload));
        $this->assertSame(50, ListStrings::PAGE_SIZE, 'the design asks for fifty rows a page');
        $this->assertSame($total, $payload['total']);
        $this->assertSame(1, $payload['page']);
        $this->assertSame((int) ceil($total / 50), $payload['pages']);
        $this->assertCount(min(50, $total), $payload['strings']);
    }

    public function test_every_row_has_a_key_for_every_active_language_but_the_source(): void
    {
        $target = $this->zz('zz_ZZ', true, 900);
        $inactive = $this->zz('zy_ZY', false, 901);
        // A second row of the source language: active, but the labels ARE its text, so nobody types them again.
        $sourceVariant = $this->zz('el_CY', true, 902);
        $expected = $this->targetIds();
        $this->assertContains($target->getId(), $expected);
        $this->assertNotContains($inactive->getId(), $expected);
        $this->assertNotContains($sourceVariant->getId(), $expected);

        $suffix = $this->suffix();
        $mine = $this->str('zz.keys.' . $suffix);
        $rows = $this->payload('?q=' . $suffix)['strings'];
        $this->assertSame([$mine->getId()], array_column($rows, 'id'));
        foreach (array_merge($rows, $this->payload()['strings']) as $row) {
            $this->assertSame(['id', 'label', 'isActive', 'translations'], array_keys($row));
            // The key set, against an independent read of the rule. Their order is not a promise: a JSON object
            // keyed by integer-like strings is re-sorted by the browser on parse, so no client can observe it.
            $this->assertSame($expected, array_keys($row['translations']), $row['label']);
        }
    }

    public function test_a_row_carries_the_stored_translation_and_an_empty_string_where_there_is_none(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $suffix = $this->suffix();
        $with = $this->str('zz.with.' . $suffix);
        $without = $this->str('zz.without.' . $suffix);
        $this->translate($with, $language, 'Γεια σου');

        $rows = $this->byId($this->payload('?q=' . $suffix));

        $this->assertCount(2, $rows);
        $this->assertSame('Γεια σου', $rows[$with->getId()]['translations'][$language->getId()]);
        $this->assertSame('', $rows[$without->getId()]['translations'][$language->getId()]);
    }

    public function test_an_inactive_language_is_dropped_from_the_row_even_when_it_holds_a_translation(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $suffix = $this->suffix();
        $string = $this->str('zz.hidden.' . $suffix);
        $this->translate($string, $language, 'Κάτι ' . $suffix);
        $language->setIsActive(false);
        $this->em->flush();

        $rows = $this->byId($this->payload('?q=' . $suffix));

        $this->assertArrayNotHasKey($language->getId(), $rows[$string->getId()]['translations']);
        $this->assertSame(0, $this->payload('?q=' . rawurlencode('κατι ' . $suffix))['total'], 'nor is its text searched');
    }

    public function test_inactive_strings_come_after_the_active_ones(): void
    {
        $suffix = $this->suffix();
        // The retired row's label sorts first; its state has to outrank the label.
        $active = $this->str('zzz active ' . $suffix, true);
        $retired = $this->str('aaa retired ' . $suffix, false);

        $payload = $this->payload('?q=' . $suffix);

        $this->assertSame([$active->getId(), $retired->getId()], array_column($payload['strings'], 'id'));
        $rows = $this->byId($payload);
        $this->assertTrue($rows[$active->getId()]['isActive']);
        $this->assertFalse($rows[$retired->getId()]['isActive']);
    }

    public function test_rows_are_ordered_by_their_folded_label(): void
    {
        $suffix = $this->suffix();
        $beta = $this->str('Βήτα ' . $suffix);
        $alpha = $this->str('άλφα ' . $suffix);
        $gamma = $this->str('ΓΑΜΑ ' . $suffix);

        $payload = $this->payload('?q=' . $suffix);

        // Case and accents do not decide the order: αλφα, βητα, γαμα.
        $this->assertSame([$alpha->getId(), $beta->getId(), $gamma->getId()], array_column($payload['strings'], 'id'));
    }

    public function test_paging_walks_the_whole_store_exactly_once(): void
    {
        // Seeded up to more than one page, so the test does not rest on how many labels the templates yield today.
        // Two of the seeded rows are a pair: a retired one whose label sorts EARLY and an active one whose label
        // sorts late, so "actives first" is the only rule that can put them in this order, whatever else the store
        // holds. Without them the partition below is `$states === $states` on an install with nothing retired.
        $suffix = $this->suffix();
        $retired = $this->str('zz.page.aaa.' . $suffix, false);
        $late = $this->str('zz.page.zzz.' . $suffix, true);
        for ($i = $this->one('SELECT count(*) FROM po_strings'); $i <= 50; $i++) {
            LanguageEntitiesTest::makeString($this->em, sprintf('zz.page.%s.%02d', $suffix, $i));
        }
        $this->em->flush();
        $total = $this->one('SELECT count(*) FROM po_strings');
        $pages = (int) ceil($total / 50);
        $this->assertGreaterThan(1, $pages);

        $seen = [];
        for ($page = 1; $page <= $pages; $page++) {
            $payload = $this->payload('?page=' . $page);
            $this->assertSame($page, $payload['page']);
            $this->assertSame($pages, $payload['pages']);
            $this->assertSame($total, $payload['total']);
            $this->assertLessThanOrEqual(50, count($payload['strings']));
            foreach ($payload['strings'] as $row) {
                $seen[] = $row;
            }
        }

        $ids = array_column($seen, 'id');
        $this->assertCount($total, $ids);
        $this->assertCount($total, array_unique($ids), 'no row is served on two pages');
        // The one order holds across the page boundary too: every active row before every retired one.
        $states = array_column($seen, 'isActive');
        $this->assertContains(false, $states, 'there is a retired row to misplace');
        $this->assertSame($states, array_merge(array_filter($states), array_filter($states, fn(bool $a) => !$a)));
        $this->assertGreaterThan(
            array_search($late->getId(), $ids, true),
            array_search($retired->getId(), $ids, true),
            'the retired row follows an active row whose label sorts after it'
        );
    }

    public function test_a_page_past_the_end_is_an_empty_page_not_a_404(): void
    {
        $total = $this->one('SELECT count(*) FROM po_strings');

        $payload = $this->payload('?page=100000');

        $this->assertSame([], $payload['strings'], 'the screen says nothing matches rather than erroring');
        $this->assertSame($total, $payload['total']);
        $this->assertSame(100000, $payload['page']);
        $this->assertSame((int) ceil($total / 50), $payload['pages']);
    }

    // ---- the search -------------------------------------------------------------------------------------------

    public function test_the_search_folds_case_and_accents_in_the_label(): void
    {
        $suffix = $this->suffix();
        $string = $this->str('Σαλάτα ' . $suffix);

        foreach (['σαλατα ' . $suffix, 'ΣΑΛΆΤΑ ' . $suffix, 'Σαλάτα ' . $suffix, '  σαλάτα ' . $suffix . '  '] as $needle) {
            $payload = $this->payload('?q=' . rawurlencode($needle));
            $this->assertSame([$string->getId()], array_column($payload['strings'], 'id'), $needle);
        }

        $this->assertSame(0, $this->payload('?q=' . rawurlencode('σαλατα ' . $this->suffix()))['total']);
    }

    public function test_the_search_matches_a_translation_too(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $suffix = $this->suffix();
        $string = $this->str('zz.label.' . $suffix);
        $this->translate($string, $language, 'Ψωμί ' . $suffix);

        // Nothing in the label matches this needle, so only the translation can answer it.
        $payload = $this->payload('?q=' . rawurlencode('ψωμι ' . $suffix));

        $this->assertSame([$string->getId()], array_column($payload['strings'], 'id'));
        $this->assertSame(1, $payload['total']);
    }

    public function test_two_labels_that_fold_alike_stay_two_rows(): void
    {
        // The fold is a search tool, never the label's identity: these are two labels and two inputs to fill.
        $suffix = $this->suffix();
        $lower = $this->str('Σαλάτα ' . $suffix);
        $upper = $this->str('ΣΑΛΑΤΑ ' . $suffix);

        $payload = $this->payload('?q=' . rawurlencode('σαλατα ' . $suffix));

        $ids = array_column($payload['strings'], 'id');
        sort($ids);
        $expected = [$lower->getId(), $upper->getId()];
        sort($expected);
        $this->assertSame($expected, $ids);
        $this->assertSame(2, $payload['total']);
    }

    public function test_the_fold_mirrors_the_front_ends_normalize(): void
    {
        $this->assertSame('σαλατα', ListStrings::fold('Σαλάτα'));
        $this->assertSame('σαλατα', ListStrings::fold('ΣΑΛΆΤΑ'));
        // Final sigma: the JS lower-cases ΟΔΟΣ to οδος, which is why both ends then fold ς to σ.
        $this->assertSame('οδοσ', ListStrings::fold('ΟΔΟΣ'));
        $this->assertSame('οδοσ', ListStrings::fold('οδός'));
        $this->assertSame('cafe', ListStrings::fold('  Café  '));
        $this->assertSame('', ListStrings::fold('   '));
        $this->assertSame('a  b', ListStrings::fold('A  B'), 'only the ends are trimmed, as the JS does');
    }

    public function test_the_fold_is_not_the_label_identity(): void
    {
        // Translator::normalise() keys the catalogue. Folding accents there would merge two labels into one row,
        // so these two functions must stay different: this assertion goes red the day normalise() grows a fold.
        $this->assertSame('Σαλάτα', Translator::normalise('Σαλάτα'));
        $this->assertNotSame(Translator::normalise('Σαλάτα'), ListStrings::fold('Σαλάτα'));
    }

    // ---- the untranslated filter ------------------------------------------------------------------------------

    public function test_only_untranslated_keeps_a_row_missing_a_translation_in_any_active_language(): void
    {
        $first = $this->zz('zz_ZZ', true, 900);
        $this->zz('zy_ZY', true, 901);
        $suffix = $this->suffix();
        $done = $this->str('zz.done.' . $suffix);
        $partial = $this->str('zz.partial.' . $suffix);
        $blank = $this->str('zz.blank.' . $suffix);
        $none = $this->str('zz.none.' . $suffix);

        $this->translateEverywhere($done, 'ok');
        $this->translate($partial, $first, 'ok');
        $this->translateEverywhere($blank, 'ok');
        // A blank counts as missing: Translator skips it, so it renders the Greek label and nothing was gained.
        $this->em->getConnection()->executeStatement(
            'UPDATE po_string_translations SET translation = ? WHERE po_string_id = ? AND language_id = ?',
            ['   ', $blank->getId(), $first->getId()]
        );

        $filtered = array_column($this->payload('?q=' . $suffix . '&only=untranslated')['strings'], 'id');
        sort($filtered);
        $expected = [$partial->getId(), $blank->getId(), $none->getId()];
        sort($expected);

        $this->assertSame($expected, $filtered);
        $this->assertCount(4, $this->payload('?q=' . $suffix)['strings'], 'the filter hides the finished row, not the search');
    }

    public function test_an_empty_or_all_filter_is_the_whole_store(): void
    {
        // A finished row of its own: the live store holds no translation at all, so without one "the whole store"
        // and "the untranslated rows" are the same rows and this test could not tell the chips apart.
        $this->zz('zz_ZZ', true, 900);
        $suffix = $this->suffix();
        $done = $this->str('zz.all.' . $suffix);
        $this->translateEverywhere($done, 'ok');
        $total = $this->payload()['total'];

        foreach (['?only=', '?only=all', '?q='] as $query) {
            $this->assertSame($total, $this->payload($query)['total'], $query);
            $this->assertContains($done->getId(), array_column($this->payload($query . '&q=' . $suffix)['strings'], 'id'), $query);
        }
        $this->assertSame(0, $this->payload('?q=' . $suffix . '&only=untranslated')['total'], 'and the filter does hide it');
    }

    public function test_the_untranslated_filter_leaves_retired_strings_out(): void
    {
        // Nothing is translated into a language this test just made, so every live label is missing one and the
        // chip's total is exactly the Γλώσσες tab's interface denominator. A retired row counted here would push
        // the two apart, and one screen's two tabs would disagree about whether there is work left.
        $language = $this->zz('zz_ZZ', true, 900);
        $suffix = $this->suffix();
        $live = $this->str('zz.live.' . $suffix, true);
        $retired = $this->str('zz.gone.' . $suffix, false);
        $progress = $this->container->get(LanguageApiSupport::class)->progress($language->getId())[$language->getId()];

        $this->assertSame(0, $progress['interface']['done'], 'nothing is translated into it');
        $this->assertSame($progress['interface']['total'], $this->payload('?only=untranslated')['total']);

        $filtered = array_column($this->payload('?q=' . $suffix . '&only=untranslated')['strings'], 'id');
        $this->assertSame([$live->getId()], $filtered);

        // The spec keeps a retired row in the full list with its translations intact, so the one it carries has to
        // come back: deactivation is bookkeeping, not a kill switch, and the owner may still need to read it.
        $this->translate($retired, $language, 'Παλιό κείμενο');
        $rows = $this->payload('?q=' . $suffix)['strings'];
        usort($rows, fn(array $a, array $b) => $a['id'] <=> $b['id']);
        $expected = [$live->getId(), $retired->getId()];
        sort($expected);
        $this->assertSame($expected, array_column($rows, 'id'), 'the retired row is still listed');
        $kept = array_values(array_filter($rows, fn(array $row) => $row['id'] === $retired->getId()))[0];
        $this->assertFalse($kept['isActive'], 'listed as retired, which is what renders it muted');
        $this->assertSame('Παλιό κείμενο', $kept['translations'][$language->getId()] ?? null);
    }

    public function test_with_no_language_to_translate_into_there_is_nothing_to_edit(): void
    {
        $suffix = $this->suffix();
        $string = $this->str('zz.alone.' . $suffix);
        $this->em->getConnection()->executeStatement(
            'UPDATE languages SET is_active = false WHERE substr(locale, 1, 2) <> ?',
            [LanguageApiSupport::SOURCE_CODE]
        );
        $this->assertSame([], $this->targetIds());

        $rows = $this->byId($this->payload('?q=' . $suffix));

        $this->assertSame([], $rows[$string->getId()]['translations']);
        $this->assertSame(0, $this->payload('?only=untranslated')['total'], 'no language to be missing a translation in');

        $log = new QueryLog($this->em);
        $this->loggedPayload($log);
        $this->assertCount(2, $log->selects(), $log->dump());
    }

    // ---- the query string -------------------------------------------------------------------------------------

    public function test_an_empty_page_is_the_first_page(): void
    {
        // A client building the query from its own refs sends `page=` for an untouched pager; a blank tab would be
        // a bad answer to that, and an empty `only` is already "the whole store".
        $first = $this->payload('?page=1');

        $this->assertSame($first, $this->payload('?page='));
        $this->assertSame($first, $this->payload('?q=&only=&page='));
    }

    public function test_a_query_key_that_does_not_validate_is_422_and_names_the_key(): void
    {
        $cases = [
            '?page=0' => 'page',
            '?page=-1' => 'page',
            '?page=abc' => 'page',
            '?page=1.5' => 'page',
            '?page=3000000000' => 'page',
            '?page[]=2' => 'page',
            '?only=whatever' => 'only',
            '?q[]=x' => 'q',
        ];
        foreach ($cases as $query => $field) {
            $response = $this->get($query);
            $body = $this->json($response);
            $this->assertSame(422, $response->getStatusCode(), $query);
            $this->assertSame('validation', $body['error']['code'], $query);
            $this->assertSame([$field], array_keys($body['error']['fields']), $query);
        }

        $this->assertSame(ListStrings::PAGE_INVALID, $this->json($this->get('?page=0'))['error']['fields']['page']);
        $this->assertSame(ListStrings::ONLY_INVALID, $this->json($this->get('?only=whatever'))['error']['fields']['only']);
        $this->assertSame(ListStrings::Q_INVALID, $this->json($this->get('?q[]=x'))['error']['fields']['q']);
    }

    public function test_every_bad_query_key_is_reported_at_once(): void
    {
        $fields = $this->json($this->get('?page=0&only=whatever&q[]=x'))['error']['fields'];

        $this->assertSame(['q', 'only', 'page'], array_keys($fields));
    }

    // ---- writing ----------------------------------------------------------------------------------------------

    public function test_put_stores_a_translation_and_answers_the_row(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.put.' . $this->suffix());

        $response = $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => 'Καλημέρα']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        $this->assertSame(['string'], array_keys($body));
        $row = $body['string'];
        $this->assertSame(['id', 'label', 'isActive', 'translations'], array_keys($row));
        $this->assertSame($string->getId(), $row['id']);
        $this->assertSame($string->getLabel(), $row['label']);
        $this->assertTrue($row['isActive']);
        $this->assertSame($this->targetIds(), array_keys($row['translations']), 'the same columns the list serves');
        $this->assertSame('Καλημέρα', $row['translations'][$language->getId()]);
        $this->assertSame('Καλημέρα', (string) $this->em->getConnection()->fetchOne(
            'SELECT translation FROM po_string_translations WHERE po_string_id = ? AND language_id = ?',
            [$string->getId(), $language->getId()]
        ));
    }

    public function test_a_digit_string_language_id_is_an_id_too(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.digits.' . $this->suffix());

        $response = $this->put($string->getId(), ['languageId' => (string) $language->getId(), 'translation' => 'Ναι']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('Ναι', $this->json($response)['string']['translations'][$language->getId()]);
    }

    public function test_put_twice_leaves_one_row_holding_the_second_value(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.again.' . $this->suffix());

        $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => 'Πρώτο']);
        $response = $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => 'Δεύτερο']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('Δεύτερο', $this->json($response)['string']['translations'][$language->getId()]);
        $this->assertSame(1, $this->translationsOf($string->getId()), 'one row per string and language');
        $this->assertSame('Δεύτερο', (string) $this->em->getConnection()->fetchOne(
            'SELECT translation FROM po_string_translations WHERE po_string_id = ?',
            [$string->getId()]
        ));
    }

    public function test_put_with_an_empty_translation_deletes_the_row(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.clear.' . $this->suffix());
        $this->translate($string, $language, 'Παλιό');

        $response = $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => '']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('', $this->json($response)['string']['translations'][$language->getId()]);
        $this->assertSame(0, $this->translationsOf($string->getId()), 'the row is gone, not stored empty');
        $this->assertSame(1, $this->one('SELECT count(*) FROM po_strings WHERE id = ?', [$string->getId()]), 'the string itself stays');
    }

    public function test_clearing_a_translation_that_is_not_there_is_not_an_error(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.noop.' . $this->suffix());

        $response = $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => '']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->translationsOf($string->getId()));
    }

    public function test_a_translation_is_stored_trimmed_and_a_blank_one_clears_it(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.trim.' . $this->suffix());

        $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => "  Καλημέρα\n"]);
        $this->assertSame('Καλημέρα', (string) $this->em->getConnection()->fetchOne(
            'SELECT translation FROM po_string_translations WHERE po_string_id = ?',
            [$string->getId()]
        ));

        // Whitespace only is the same nothing as '': Translator skips it, so storing it would be a row nothing reads.
        $response = $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => '   ']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->translationsOf($string->getId()));
    }

    public function test_a_retired_string_is_still_editable(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.retired.' . $this->suffix(), false);

        $response = $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => 'Μένει']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertFalse($this->json($response)['string']['isActive']);
        $this->assertSame(1, $this->translationsOf($string->getId()), 'a translation typed for a retired string survives');
    }

    public function test_a_write_clears_the_shared_cache(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.cache.' . $this->suffix());
        // The container's ApcuCache is the one LanguageApiSupport holds, so this counts the write's own clear.
        $cache = $this->container->get(ApcuCache::class);
        $before = $cache->clears;

        $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => 'Γεια']);

        $this->assertSame($before + 1, $cache->clears, '/admin/graph-ql caches for 12 hours');
    }

    public function test_a_refused_write_clears_nothing(): void
    {
        $string = $this->str('zz.nocache.' . $this->suffix());
        $cache = $this->container->get(ApcuCache::class);
        $before = $cache->clears;

        $this->assertSame(422, $this->put($string->getId(), ['languageId' => 999999, 'translation' => 'Γεια'])->getStatusCode());

        $this->assertSame($before, $cache->clears, 'nothing was written, so nothing is stale');
    }

    // ---- refusals ---------------------------------------------------------------------------------------------

    public function test_the_source_language_is_never_asked_for_a_translation(): void
    {
        // The labels are the source text, the editor renders no column for it and progress() counts it complete,
        // so a row here would be one nothing can ever read back.
        $source = $this->zz('el_CY', true, 900);
        $string = $this->str('zz.source.' . $this->suffix());

        $response = $this->put($string->getId(), ['languageId' => $source->getId(), 'translation' => 'Γεια']);

        $this->assertSame(422, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame('validation', $body['error']['code']);
        $this->assertSame(SetTranslation::LANGUAGE_SOURCE, $body['error']['fields']['languageId']);
        $this->assertSame(0, $this->translationsOf($string->getId()));
    }

    public function test_a_language_id_that_is_not_an_active_language_is_422(): void
    {
        $inactive = $this->zz('zz_ZZ', false, 900);
        $string = $this->str('zz.lang.' . $this->suffix());
        $cases = [
            'inactive' => $inactive->getId(),
            // 3000000000 is past int4: bound against an id column it makes PostgreSQL raise 22003, a 500 where a
            // plain refusal is owed.
            'missing' => 999999,
            'overflow' => 3000000000,
            'zero' => 0,
            'negative' => -1,
            'word' => 'abc',
            'fraction' => 1.5,
            'boolean' => true,
        ];
        foreach ($cases as $name => $languageId) {
            $response = $this->put($string->getId(), ['languageId' => $languageId, 'translation' => 'Γεια']);
            $body = $this->json($response);
            $this->assertSame(422, $response->getStatusCode(), $name);
            $this->assertSame([SetTranslation::LANGUAGE_INVALID], array_values($body['error']['fields']), $name);
            $this->assertSame(['languageId'], array_keys($body['error']['fields']), $name);
        }

        $missing = $this->json($this->put($string->getId(), ['translation' => 'Γεια']));
        $this->assertSame(SetTranslation::LANGUAGE_INVALID, $missing['error']['fields']['languageId'], 'an absent key is not a silent fallback');
        $this->assertSame(0, $this->translationsOf($string->getId()));
    }

    public function test_a_translation_over_two_thousand_characters_is_422(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.long.' . $this->suffix());

        $response = $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => str_repeat('α', 2001)]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['translation' => SetTranslation::TRANSLATION_INVALID], $this->json($response)['error']['fields']);
        $this->assertSame(0, $this->translationsOf($string->getId()));
        $this->assertSame(2000, SetTranslation::MAX_TRANSLATION);
    }

    public function test_two_thousand_characters_are_stored(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.limit.' . $this->suffix());

        // Characters, not bytes: 2000 Greek letters are 4000 bytes, and a strlen() bound would refuse them.
        $response = $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => str_repeat('α', 2000)]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(2000, $this->one('SELECT char_length(translation) FROM po_string_translations WHERE po_string_id = ?', [$string->getId()]));
    }

    public function test_a_translation_that_is_not_text_is_422(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        $string = $this->str('zz.type.' . $this->suffix());

        foreach (['number' => 5, 'fraction' => 1.5, 'boolean' => true, 'null' => null, 'list' => ['x']] as $name => $translation) {
            $response = $this->put($string->getId(), ['languageId' => $language->getId(), 'translation' => $translation]);
            $this->assertSame(422, $response->getStatusCode(), $name);
            $this->assertSame(['translation' => SetTranslation::TRANSLATION_INVALID], $this->json($response)['error']['fields'], $name);
        }

        $missing = $this->json($this->put($string->getId(), ['languageId' => $language->getId()]));
        $this->assertSame(SetTranslation::TRANSLATION_INVALID, $missing['error']['fields']['translation']);
        $this->assertSame(0, $this->translationsOf($string->getId()));
    }

    public function test_both_bad_keys_are_reported_together_and_nothing_is_written(): void
    {
        $string = $this->str('zz.both.' . $this->suffix());

        $response = $this->put($string->getId(), ['languageId' => 999999, 'translation' => str_repeat('α', 2001)]);

        $fields = $this->json($response)['error']['fields'];
        $this->assertSame(['languageId', 'translation'], array_keys($fields));
        $this->assertSame(0, $this->translationsOf($string->getId()));
    }

    public function test_a_string_id_that_cannot_exist_is_404(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);

        foreach (['999999', '3000000000'] as $id) {
            $response = $this->put($id, ['languageId' => $language->getId(), 'translation' => 'Γεια']);
            $body = $this->json($response);
            $this->assertSame(404, $response->getStatusCode(), $id);
            $this->assertSame('not_found', $body['error']['code'], $id);
            $this->assertSame(SetTranslation::NOT_FOUND, $body['error']['message'], $id);
        }

        $this->assertSame(0, $this->one('SELECT count(*) FROM po_string_translations WHERE language_id = ?', [$language->getId()]));
    }

    public function test_a_body_that_is_not_json_is_400(): void
    {
        $string = $this->str('zz.body.' . $this->suffix());

        $response = $this->put($string->getId(), null);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('bad_request', $this->json($response)['error']['code']);
    }

    // ---- cost -------------------------------------------------------------------------------------------------

    private function loggedPayload(QueryLog $log, string $q = '', ?string $only = null, int $page = 1): array
    {
        $em = $log->em();
        $support = new LanguageApiSupport(
            $em->getRepository(Language::class),
            $em->getRepository(PoString::class),
            $em,
            new ApcuCache()
        );

        return (new ListStrings($support))->payload($q, $only, $page);
    }

    public function test_listing_costs_a_fixed_number_of_queries_whatever_the_page_holds(): void
    {
        $language = $this->zz('zz_ZZ', true, 900);
        // A second target nothing is translated into: every seeded row is missing one whatever else is active.
        $this->zz('zy_ZY', true, 901);
        $small = new QueryLog($this->em);
        $smallPayload = $this->loggedPayload($small);

        $suffix = $this->suffix();
        for ($i = 0; $i < 60; $i++) {
            $string = LanguageEntitiesTest::makeString($this->em, sprintf('zz.many.%s.%02d', $suffix, $i));
            LanguageEntitiesTest::makeTranslation($this->em, $string, $language, 'τ' . $i);
        }
        $this->em->flush();
        $large = new QueryLog($this->em);
        $largePayload = $this->loggedPayload($large);

        $this->assertSame($smallPayload['total'] + 60, $largePayload['total'], 'the second read saw the new rows');
        // The languages, the strings and their translations. Nothing per row and nothing per language.
        $this->assertCount(3, $small->selects(), $small->dump());
        $this->assertCount(3, $large->selects(), $large->dump());
        $this->assertCount(3, $large->sql, 'the read only reads');

        // A search, a filter and a second page cost the same three: all three happen in PHP.
        $filtered = new QueryLog($this->em);
        $payload = $this->loggedPayload($filtered, $suffix, 'untranslated', 2);
        $this->assertCount(3, $filtered->selects(), $filtered->dump());
        $this->assertSame(60, $payload['total']);
        $this->assertCount(10, $payload['strings'], 'page two of sixty rows');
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

    public function test_the_routes_are_registered_in_the_admin_group(): void
    {
        $byPattern = [];
        foreach ($this->routes() as [$key, $callable]) {
            $byPattern[$key] = $callable;
        }

        $this->assertSame(ListStrings::class, $byPattern['GET /admin/api/strings'] ?? null);
        $this->assertSame(SetTranslation::class, $byPattern['PUT /admin/api/strings/{id:[0-9]+}'] ?? null);
    }
}
