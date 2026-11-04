<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Timesheets;
use Application\Actions\Admin\TimesheetsRedirect;
use Application\Actions\Admin\Api\Timesheets\ListTimesheet;
use Application\Actions\UsersApp\Api\HoursSupport;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Routing\RoutingResults;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/admin/timesheets` as a page (spec 2026-11-03-timesheets-page-design 1.1): the Vue shell with the read API's
 * payload embedded, and the legacy per-user scans page retired into a redirect. The raw `/admin/scans` list and its
 * create/update/delete stay exactly where they were.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class TimesheetPageTest extends DatabaseTestCase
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
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/timesheets')->withQueryParams($query);
        $response = $this->container->get(Timesheets::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');

        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    private function app(): App
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        return $app;
    }

    private function redirect(array $query): string
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/scans/user')->withQueryParams($query);
        $response = $this->container->get(TimesheetsRedirect::class)($request, new Response());

        $this->assertSame(302, $response->getStatusCode());

        return $response->getHeaderLine('Location');
    }

    public function test_the_page_renders_the_skeleton_with_the_payload_as_props(): void
    {
        [$html, $props] = $this->render();

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('bo-sidebar', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/timesheets-[^"]+\.js"#', $html);
        $this->assertSame(['person', 'roster', 'month', 'kpis', 'days', 'issues', 'serverNow'], array_keys($props));
        $this->assertSame(HoursSupport::now()->format('Y-m'), $props['month']['key']);
    }

    public function test_the_props_are_the_one_builders_answer(): void
    {
        // Through JSON, as the page sees it: 0.0 travels as 0.
        $expected = json_decode(json_encode($this->container->get(ListTimesheet::class)->payload(null, '2019-03')), true);
        [, $props] = $this->render(['month' => '2019-03']);

        unset($expected['serverNow'], $props['serverNow']);
        $this->assertSame($expected, $props);
    }

    public function test_a_garbled_person_and_month_open_the_defaults_never_an_error(): void
    {
        [, $props] = $this->render(['person' => 'abc', 'month' => 'nonsense']);
        $this->assertSame(HoursSupport::now()->format('Y-m'), $props['month']['key']);

        // Beyond int4 and not a string at all: no person is asked for, so the page opens its own default pick.
        [, $props] = $this->render(['person' => '3000000000', 'month' => ['x']]);
        $this->assertSame(HoursSupport::now()->format('Y-m'), $props['month']['key']);
        [, $defaults] = $this->render();
        $this->assertSame($defaults['person'], $props['person']);
    }

    public function test_the_sidebar_links_the_page_and_marks_it_active(): void
    {
        [$html] = $this->render();

        $this->assertMatchesRegularExpression('#<a class="bo-sidebar__link is-active" href="/admin/timesheets" aria-current="page">#', $html);
        $this->assertStringContainsString('Ώρες εργασίας', $html);
    }

    public function test_the_legacy_user_scans_url_redirects_with_the_person_and_the_month(): void
    {
        $this->assertSame('/admin/timesheets?person=7&month=2026-10', $this->redirect(['id' => '7', 'date' => '2026-10-01']));
        $this->assertSame('/admin/timesheets?person=7&month=2026-10', $this->redirect(['id' => '7', 'date' => '2026-10-31']));
    }

    public function test_the_redirect_keeps_only_what_it_can_vouch_for(): void
    {
        $this->assertSame('/admin/timesheets', $this->redirect([]));
        $this->assertSame('/admin/timesheets?person=7', $this->redirect(['id' => '7']));
        $this->assertSame('/admin/timesheets?month=2026-10', $this->redirect(['date' => '2026-10-15']));
        $this->assertSame('/admin/timesheets', $this->redirect(['id' => '7; DROP', 'date' => 'yesterday']));
        $this->assertSame('/admin/timesheets', $this->redirect(['id' => ['7'], 'date' => ['2026-10-01']]));
        $this->assertSame('/admin/timesheets', $this->redirect(['id' => '3000000000', 'date' => '2026-13-01']));
    }

    public function test_the_routes_resolve_to_the_new_page_and_the_redirect(): void
    {
        $resolver = $this->app()->getRouteResolver();

        $page = $resolver->computeRoutingResults('/admin/timesheets', 'GET');
        $this->assertSame(RoutingResults::FOUND, $page->getRouteStatus());
        $this->assertSame(Timesheets::class, $resolver->resolveRoute($page->getRouteIdentifier())->getCallable());

        $legacy = $resolver->computeRoutingResults('/admin/scans/user', 'GET');
        $this->assertSame(RoutingResults::FOUND, $legacy->getRouteStatus());
        $this->assertSame(TimesheetsRedirect::class, $resolver->resolveRoute($legacy->getRouteIdentifier())->getCallable());
        $this->assertFalse(class_exists('Application\\Actions\\Admin\\UserScans'), 'the legacy action is deleted');
    }

    public function test_the_raw_scans_list_and_its_writes_are_dropped(): void
    {
        $resolver = $this->app()->getRouteResolver();

        // The raw scans list and its create/update/delete were dropped 2026-11-04 (editing is on Timesheets now).
        foreach ([['/admin/scans', 'GET'], ['/admin/scans/create', 'GET'], ['/admin/scans/create', 'POST'],
                  ['/admin/scans/update', 'GET'], ['/admin/scans/update', 'POST'], ['/admin/scans/delete', 'GET']] as [$path, $method]) {
            $this->assertNotSame(
                RoutingResults::FOUND,
                $resolver->computeRoutingResults($path, $method)->getRouteStatus(),
                "$method $path should no longer resolve"
            );
        }

        // ...but the per-employee redirect to the Timesheets page stays (bookmarks).
        $this->assertSame(
            RoutingResults::FOUND,
            $resolver->computeRoutingResults('/admin/scans/user', 'GET')->getRouteStatus()
        );
    }
}
