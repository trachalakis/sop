<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Languages\LanguageApiSupport;
use Application\Actions\Admin\Api\Strings\ListStrings;
use Application\Actions\Admin\Languages;
use Domain\Entities\Language;
use Domain\Entities\PoString;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * The Languages page action: the Vue shell, the two payloads it embeds, and the filters it must read off its own
 * request.
 *
 * Requires a Vite build: cd frontend && npm run build
 *
 * Nothing here names the install's own numbers. The languages the tests need are throwaway `zz_*`/`zy_*` locales
 * and the strings carry a random suffix, so a `?q=` can narrow the store to the rows the test made whatever else
 * the catalogue holds, and every count is taken over those rows rather than over the store.
 */
final class LanguagesPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    /** @return array{0: string, 1: array} the rendered HTML and the decoded props */
    private function render(array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/languages')->withQueryParams($query);
        $response = $this->container->get(Languages::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');

        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(4));
    }

    private function language(string $locale, bool $active = true): Language
    {
        $language = LanguageEntitiesTest::makeLanguage($this->em, $locale, 'Zed ' . $this->suffix(), $active, 0);
        $this->em->flush();

        return $language;
    }

    private function str(string $label): PoString
    {
        $string = LanguageEntitiesTest::makeString($this->em, $label);
        $this->em->flush();

        return $string;
    }

    /**
     * The language ids the Κείμενα tab shows a column for, read independently of the code under test: active, and
     * not the language the labels are already written in. A row translated in every one of them is translated as
     * far as the untranslated filter is concerned, whatever this install holds.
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

    private function translateEverywhere(PoString $string, string $text): void
    {
        foreach ($this->targetIds() as $id) {
            LanguageEntitiesTest::makeTranslation($this->em, $string, $this->em->find(Language::class, $id), $text);
        }
        $this->em->flush();
    }

    /** @return string[] the labels of the rows the props carry, in the order they were served */
    private function labels(array $props): array
    {
        return array_column($props['strings']['strings'], 'label');
    }

    public function test_renders_the_vue_shell_with_both_api_payloads(): void
    {
        [$html, $props] = $this->render();

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('<title>Γλώσσες | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#assets/sections/languages-[^"]+\.js#', $html);
        $this->assertSame(['data', 'strings', 'sourceCode'], array_keys($props));
        $this->assertSame(['languages', 'catalog', 'summary'], array_keys($props['data']));
        $this->assertSame(['strings', 'total', 'page', 'pages'], array_keys($props['strings']));
    }

    /** The legacy screen rendered its own template and a Bootstrap table; this one is the back-office shell. */
    public function test_the_page_no_longer_renders_the_legacy_template(): void
    {
        [$html] = $this->render();

        $this->assertStringNotContainsString('toggle-switch', $html);
        $this->assertStringNotContainsString('/admin/languages/toggle', $html);
    }

    public function test_the_nav_link_is_the_languages_one(): void
    {
        [$html] = $this->render();

        // bo_shell marks the active link; a wrong activeNavLink would light up another row of the sidebar.
        $this->assertStringContainsString('class="bo-sidebar__link is-active" href="/admin/languages"', $html);
    }

    public function test_the_source_code_is_the_api_supports_own(): void
    {
        [, $props] = $this->render();

        // Not a literal 'el' here: the prop must be the constant the API validates against, or the Κείμενα tab
        // would render a column whose every write is a 422.
        $this->assertSame(LanguageApiSupport::SOURCE_CODE, $props['sourceCode']);
    }

    public function test_the_languages_payload_is_the_list_endpoints_own(): void
    {
        $language = $this->language('zz_ZZ');
        [, $props] = $this->render();

        $row = null;
        foreach ($props['data']['languages'] as $candidate) {
            if ($candidate['id'] === $language->getId()) {
                $row = $candidate;
            }
        }
        $this->assertNotNull($row, 'the new language is in the payload');
        // The whole LanguageRow, not a hand-rolled subset: the list, the progress and the delete flag are what the
        // Γλώσσες tab draws, and a page that serialised a language itself would carry none of them.
        $this->assertSame(
            ['id', 'code', 'locale', 'nativeName', 'englishName', 'isActive', 'isDefault', 'position', 'deletable', 'missingDefaultNames', 'progress'],
            array_keys($row)
        );
        $this->assertSame(['interface', 'items', 'sections'], array_keys($row['progress']));
        $this->assertSame(count($props['data']['languages']), $props['data']['summary']['total']);
    }

    public function test_the_strings_payload_is_the_list_endpoints_own(): void
    {
        $label = 'zz.page.' . $this->suffix();
        $this->str($label);

        [, $props] = $this->render(['q' => $label]);

        $this->assertSame([$label], $this->labels($props));
        $this->assertSame(1, $props['strings']['total']);
        $this->assertSame(['id', 'label', 'isActive', 'translations'], array_keys($props['strings']['strings'][0]));
    }

    /**
     * `q` is not echoed in the payload, so a page action that ignored it would serve the whole store under a filter
     * chip that says otherwise — and nothing on the screen would ever correct it.
     */
    public function test_the_search_narrows_the_first_page(): void
    {
        $suffix = $this->suffix();
        $mine = 'zz.search.' . $suffix;
        $other = 'zy.other.' . $this->suffix();
        $this->str($mine);
        $this->str($other);

        [, $props] = $this->render(['q' => $suffix]);

        $this->assertSame([$mine], $this->labels($props));
        $this->assertSame(1, $props['strings']['total']);
    }

    /** `only` is not echoed either, and it is the filter the owner reaches for most. */
    public function test_the_untranslated_filter_narrows_the_first_page(): void
    {
        $this->language('zz_ZZ');
        $suffix = $this->suffix();
        $missing = 'zz.missing.' . $suffix;
        $done = 'zz.done.' . $suffix;
        $this->str($missing);
        $this->translateEverywhere($this->str($done), 'Μετάφραση');

        [, $both] = $this->render(['q' => $suffix]);
        [, $filtered] = $this->render(['q' => $suffix, 'only' => 'untranslated']);

        // Both rows match the search, so the single row below is the filter working and not an empty store.
        $this->assertSame([$done, $missing], $this->labels($both));
        $this->assertSame([$missing], $this->labels($filtered));
        $this->assertSame(1, $filtered['strings']['total']);
    }

    /**
     * The sanitisers, read directly, because none of them is observable through the payload.
     *
     * `ListStrings::payload()` compares `$only` against its own constant, so an unsanitised `'σκουπίδια'` behaves
     * exactly like `null` and the behavioural test below would pass with the filter removed altogether. That is
     * also the risk this pins: the day `payload()` starts treating "not null" as "filter", an unsanitised value
     * would silently filter everything away, and only this test would notice. `payload()` itself is Task 8's and
     * its contract is closed, so the guarantee is asserted on this side of the call.
     *
     * @param array<string, mixed> $query
     */
    private function sanitised(string $method, array $query): mixed
    {
        $reflected = new \ReflectionMethod(Languages::class, $method);

        return $reflected->invoke(null, $query);
    }

    public function test_the_filter_handed_to_the_endpoint_is_sanitised(): void
    {
        $this->assertSame(ListStrings::ONLY_UNTRANSLATED, $this->sanitised('filter', ['only' => 'untranslated']));
        $this->assertNull($this->sanitised('filter', ['only' => 'σκουπίδια']));
        $this->assertNull($this->sanitised('filter', ['only' => 'all']));
        $this->assertNull($this->sanitised('filter', ['only' => '']));
        $this->assertNull($this->sanitised('filter', ['only' => ['untranslated']]));
        $this->assertNull($this->sanitised('filter', []));
    }

    public function test_the_search_and_page_handed_to_the_endpoint_are_sanitised(): void
    {
        $this->assertSame('σαλάτα', $this->sanitised('search', ['q' => 'σαλάτα']));
        $this->assertSame('', $this->sanitised('search', ['q' => ['σαλάτα']]));
        $this->assertSame('', $this->sanitised('search', []));

        $this->assertSame(7, $this->sanitised('page', ['page' => '7']));
        $this->assertSame(1, $this->sanitised('page', ['page' => '0']));
        $this->assertSame(1, $this->sanitised('page', ['page' => '3000000000']));
        $this->assertSame(1, $this->sanitised('page', ['page' => 'abc']));
        $this->assertSame(1, $this->sanitised('page', []));
    }

    /** A value `only` does not understand is the whole store, never a 500 and never an empty tab. */
    public function test_an_unknown_filter_value_is_the_whole_store(): void
    {
        $label = 'zz.onlyjunk.' . $this->suffix();
        $this->str($label);

        [, $props] = $this->render(['q' => $label, 'only' => 'σκουπίδια']);

        $this->assertSame([$label], $this->labels($props));
    }

    /**
     * The page the URL asked for, echoed as asked for.
     *
     * The action does NOT clamp: `ListStrings` echoes the page back unclamped on purpose, `StringEditor` caps its
     * own "previous" at the last page, and `useLanguages` refetches whenever the rendered page disagrees with the
     * URL — so a clamp here would render one page, immediately fetch the one the URL names, and land on the same
     * empty view having spent a query on the way.
     */
    public function test_a_page_past_the_end_is_served_as_asked_for(): void
    {
        $label = 'zz.page2.' . $this->suffix();
        $this->str($label);

        [, $props] = $this->render(['q' => $label, 'page' => '40']);

        $this->assertSame(40, $props['strings']['page'], 'the props agree with the URL, so the screen needs no refetch');
        $this->assertSame([], $this->labels($props));
        $this->assertSame(1, $props['strings']['total'], 'the total still counts what the filters left');
        $this->assertSame(1, $props['strings']['pages']);
    }

    /** A real second page, so the paging above is not just "everything past page 1 is empty". */
    public function test_the_second_page_holds_the_rows_the_first_one_left(): void
    {
        $suffix = $this->suffix();
        $labels = [];
        for ($i = 0; $i <= ListStrings::PAGE_SIZE; $i++) {
            // Zero-padded, so the folded-label order the endpoint sorts by is the order written here.
            $labels[] = sprintf('zz.paged.%s.%03d', $suffix, $i);
        }
        foreach ($labels as $label) {
            $this->str($label);
        }

        [, $first] = $this->render(['q' => $suffix]);
        [, $second] = $this->render(['q' => $suffix, 'page' => '2']);

        $this->assertSame(array_slice($labels, 0, ListStrings::PAGE_SIZE), $this->labels($first));
        $this->assertSame([$labels[ListStrings::PAGE_SIZE]], $this->labels($second));
        $this->assertSame(2, $second['strings']['page']);
        $this->assertSame(2, $second['strings']['pages']);
        $this->assertSame(count($labels), $second['strings']['total']);
    }

    /**
     * A junk page is the first page. The value never reaches a query — the paging is `array_slice` in PHP — but it
     * must not reach the offset arithmetic either, and `?page=3000000000` is the one that would.
     */
    #[DataProvider('unusablePages')]
    public function test_a_junk_page_is_the_first_page(string $value): void
    {
        $label = 'zz.badpage.' . $this->suffix();
        $this->str($label);

        [, $props] = $this->render(['q' => $label, 'page' => $value]);

        $this->assertSame(1, $props['strings']['page']);
        // The first page is served, not an empty one: a fallback that also dropped the rows would be no fallback.
        $this->assertSame([$label], $this->labels($props));
    }

    public static function unusablePages(): array
    {
        return [
            'empty' => [''],
            'not a number' => ['abc'],
            'zero' => ['0'],
            'negative' => ['-4'],
            'a fraction' => ['1.5'],
            'past int4' => ['3000000000'],
            'padded' => [' 2'],
        ];
    }

    /** `?q[]=x` arrives as an array. A page must render, and the array must not be read as a needle. */
    public function test_an_array_search_is_no_search(): void
    {
        $label = 'zz.arrayq.' . $this->suffix();
        $this->str($label);

        [, $props] = $this->render(['q' => ['x'], 'page' => ['2']]);

        $this->assertSame(1, $props['strings']['page']);
        $this->assertContains($label, $this->labels($props), 'an unreadable search is no search, so the store is served');
    }

    /**
     * The tab is URL state and not a prop (spec §1.5): the Vue app reads `?tab=` itself, and the action sends the
     * same two payloads either way — the Κείμενα tab has its rows the moment it mounts.
     */
    public function test_the_tab_is_not_a_prop_and_does_not_change_the_payloads(): void
    {
        $label = 'zz.tab.' . $this->suffix();
        $this->str($label);

        [, $languagesTab] = $this->render(['q' => $label]);
        [, $textsTab] = $this->render(['tab' => 'texts', 'q' => $label]);

        $this->assertSame(['data', 'strings', 'sourceCode'], array_keys($textsTab));
        $this->assertSame([$label], $this->labels($textsTab));
        $this->assertSame($languagesTab['strings'], $textsTab['strings']);
    }

    public function test_the_page_is_routed_under_the_admin_group(): void
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $this->container);
        $routes = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $routes[] = $method . ' ' . $route->getPattern();
            }
        }

        $this->assertContains('GET /admin/languages', $routes);
    }

    public function test_the_container_builds_the_action(): void
    {
        $this->assertInstanceOf(Languages::class, $this->container->get(Languages::class));
    }
}
