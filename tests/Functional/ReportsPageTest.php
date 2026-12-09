<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Reports\ListReport;
use Application\Actions\Admin\Reports;
use Application\Services\ReportService;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;
use Tests\Support\QueryLog;

/**
 * The Reports page action: the Vue shell, and the first paint it embeds, which is the API's own payload.
 *
 * Requires a Vite build: cd frontend && npm run build
 *
 * The page SANITISES where the API refuses (spec 1.4): a stale bookmark opens on something rather than on a 422.
 * Every range asked for here is one the live install holds no orders in (the 2026-02 gap, or years before the first
 * order), so nothing depends on the clock or on what the install has sold.
 */
final class ReportsPageTest extends DatabaseTestCase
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
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/reports')->withQueryParams($query);
        $response = $this->container->get(Reports::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');

        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    public function test_renders_the_vue_shell_with_the_payload_and_the_menus(): void
    {
        [$html, $props] = $this->render();

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('<title>Αναφορές | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#assets/sections/reports-[^"]+\.js#', $html);
        // No separate `filters` prop: `data` already carries them (Ruling 38).
        $this->assertSame(['data', 'menus'], array_keys($props));
        $this->assertSame(['period', 'filters', 'overview'], array_keys($props['data']));
        $this->assertSame('today', $props['data']['period']['period']);
    }

    /** The reports link is on the sidebar of the page that renders it, and the legacy page keeps its own. */
    public function test_the_sidebar_marks_reports_as_the_active_link(): void
    {
        [$html] = $this->render();

        $this->assertMatchesRegularExpression('#href="/admin/reports"[^>]*aria-current="page"#', $html);
        $this->assertDoesNotMatchRegularExpression('#href="/admin/report"[^>]*aria-current="page"#', $html);
    }

    public function test_the_menus_are_the_active_ones_with_a_numeric_id(): void
    {
        $a = MenuEntitiesTest::makeMenu($this->em, 'A ' . bin2hex(random_bytes(3)));
        $b = MenuEntitiesTest::makeMenu($this->em, 'B ' . bin2hex(random_bytes(3)));
        $b->setIsActive(false);
        $this->em->flush();

        [, $props] = $this->render();

        $byId = array_column($props['menus'], 'name', 'id');
        // Only active menus are offered; an inactive one is not a choice (its orders stay in the all-menus totals).
        // The id is an int, because the chip compares with `===`.
        $this->assertSame($a->getName(), $byId[$a->getId()] ?? null);
        $this->assertNull($byId[$b->getId()] ?? null);
        foreach ($props['menus'] as $menu) {
            $this->assertSame(['id', 'name'], array_keys($menu));
            $this->assertIsInt($menu['id']);
        }
    }

    public function test_view_waiters_is_reflected_in_the_payload(): void
    {
        [, $props] = $this->render(['view' => 'waiters']);

        $this->assertSame('waiters', $props['data']['filters']['view']);
        $this->assertArrayHasKey('waiters', $props['data']);
        $this->assertArrayNotHasKey('overview', $props['data']);
    }

    public function test_a_custom_period_is_served_as_asked_for(): void
    {
        [, $props] = $this->render(['period' => 'custom', 'from' => '2026-02-16', 'to' => '2026-02-17']);

        $this->assertSame('custom', $props['data']['period']['period']);
        $this->assertSame('2026-02-16', $props['data']['filters']['from']);
        $this->assertSame('2026-02-17', $props['data']['filters']['to']);
    }

    public function test_a_junk_period_falls_back_to_today_and_never_reaches_a_query(): void
    {
        // Every statement a render runs, for today and for each junk value. The junk is sanitised before anything is
        // built, so the page runs the very same statements as the plain one: nothing about it reaches SQL.
        $statements = function (array $query): array {
            $log = new QueryLog($this->em);
            $connection = $log->em()->getConnection();
            $action = new Reports($this->container->get(Twig::class), new ListReport(new ReportService($connection), $connection), $connection);
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/reports')->withQueryParams($query);
            $this->assertSame(200, $action($request, new Response())->getStatusCode());

            return $log->sql;
        };

        $plain = $statements([]);
        $this->assertNotEmpty($plain);
        foreach (['nonsense', '1; DROP TABLE orders', 'CUSTOM', '', '../../etc/passwd', ['x']] as $junk) {
            $this->assertSame($plain, $statements(['period' => $junk]), json_encode($junk));
            [, $props] = $this->render(['period' => $junk]);
            $this->assertSame('today', $props['data']['period']['period'], json_encode($junk));
        }

        // An array where a string belongs is junk in every key, and none of them is a TypeError (the parser's own rule,
        // which the page inherits).
        [, $props] = $this->render(['view' => ['y'], 'menu' => ['z'], 'waiter' => ['w'], 'from' => ['a'], 'to' => ['b']]);
        $this->assertSame('overview', $props['data']['filters']['view']);
    }

    /**
     * Nothing in this application sets PHP's default timezone, so the page has to build its own "now" in Athens. On a
     * host whose php.ini says UTC a bare `new DateTimeImmutable()` would put every trading day's 05:00 at 05:00 UTC.
     */
    public function test_the_trading_day_is_athens_whatever_the_hosts_default_timezone_is(): void
    {
        $before = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            [, $props] = $this->render();
        } finally {
            date_default_timezone_set($before);
        }

        $this->assertMatchesRegularExpression('/T05:00:00\+0[23]:00$/', $props['data']['period']['start']);
    }

    /** A refusal is the API's, a page opens on something: each key the API would 422 is dropped instead. */
    public function test_a_range_the_api_would_refuse_opens_on_today(): void
    {
        foreach ([
            ['period' => 'custom'],
            ['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-02-31'],
            ['period' => 'custom', 'from' => '2026-02-17', 'to' => '2026-02-16'],
            ['period' => 'custom', 'from' => 'x', 'to' => '2026-02-16'],
        ] as $query) {
            [, $props] = $this->render($query);
            $this->assertSame('today', $props['data']['period']['period'], json_encode($query));
            $this->assertNull($props['data']['filters']['from'], json_encode($query));
            $this->assertNull($props['data']['filters']['to'], json_encode($query));
        }
    }

    /** Dropping the range drops the period it belonged to, and only that: the view and the menu are still asked for. */
    public function test_a_range_that_is_refused_keeps_the_view_and_the_menu(): void
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $this->em->flush();

        [, $props] = $this->render(['view' => 'waiters', 'menu' => (string) $menu->getId(), 'period' => 'custom', 'from' => '2026-02-17', 'to' => '2026-02-16']);

        $this->assertSame('today', $props['data']['period']['period']);
        $this->assertSame('waiters', $props['data']['filters']['view']);
        $this->assertSame($menu->getId(), $props['data']['filters']['menu']);
    }

    /** A period that needs no range keeps its own name when only its (unused) dates are junk. */
    public function test_a_junk_date_on_a_period_that_needs_none_keeps_the_period(): void
    {
        [, $props] = $this->render(['period' => 'week', 'from' => 'x']);

        $this->assertSame('week', $props['data']['period']['period']);
        $this->assertNull($props['data']['filters']['from']);
    }

    public function test_an_unknown_or_malformed_waiter_is_dropped_and_the_page_still_renders(): void
    {
        foreach (['2147483647', 'abc', '-3', '0'] as $waiter) {
            [, $props] = $this->render(['view' => 'waiters', 'waiter' => $waiter]);
            $this->assertSame('waiters', $props['data']['filters']['view'], $waiter);
            $this->assertNull($props['data']['filters']['waiter'], $waiter);
            $this->assertArrayHasKey('waiters', $props['data'], $waiter);
        }
    }

    public function test_a_far_past_period_renders_as_itself_with_no_cut_off_fields(): void
    {
        [, $props] = $this->render(['period' => 'custom', 'from' => '2019-05-05', 'to' => '2019-05-06']);

        $this->assertSame('custom', $props['data']['period']['period']);
        $this->assertSame('2019-05-05T05:00:00+03:00', $props['data']['period']['start']);
        $this->assertSame(
            ['period', 'start', 'end', 'comparisonStart', 'comparisonEnd', 'label', 'comparisonLabel'],
            array_keys($props['data']['period'])
        );
    }

    /** The menu is sanitised like the API sanitises it: an id no menu has is "all menus", and says so. */
    public function test_an_unknown_menu_is_all_menus(): void
    {
        [, $props] = $this->render(['menu' => '2147483647']);

        $this->assertNull($props['data']['filters']['menu']);
    }
}
