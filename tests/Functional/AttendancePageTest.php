<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Attendance\ListAttendance;
use Application\Actions\Admin\Attendance;
use Application\Actions\UsersApp\Api\HoursSupport;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Routing\RoutingResults;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/admin/attendance` as a page (spec 2026-11-03-whos-working-attendance-design): the Vue shell with the read API's
 * payload embedded as props. A brand-new screen, so nothing redirects and nothing is retired.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class AttendancePageTest extends DatabaseTestCase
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
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/attendance')->withQueryParams($query);
        $response = $this->container->get(Attendance::class)($request, new Response());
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

    public function test_the_page_renders_the_skeleton_with_the_payload_as_props(): void
    {
        [$html, $props] = $this->render();

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('bo-sidebar', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/attendance-[^"]+\.js"#', $html);
        $this->assertSame(['day', 'serverNow', 'summary', 'onShiftNow', 'rows', 'totals', 'flaggedCount', 'banner'], array_keys($props));
        $this->assertSame(HoursSupport::now()->format('Y-m-d'), $props['day']['key']);
    }

    public function test_the_props_are_the_one_builders_answer(): void
    {
        // Through JSON, as the page sees it.
        $expected = json_decode(json_encode($this->container->get(ListAttendance::class)->payload('2019-03-04')), true);
        [, $props] = $this->render(['day' => '2019-03-04']);

        unset($expected['serverNow'], $props['serverNow']);
        $this->assertSame($expected, $props);
    }

    public function test_a_garbled_day_opens_today_never_an_error(): void
    {
        $today = HoursSupport::now()->format('Y-m-d');

        [, $props] = $this->render(['day' => 'nonsense']);
        $this->assertSame($today, $props['day']['key']);

        [, $props] = $this->render(['day' => ['2026-10-01']]);
        $this->assertSame($today, $props['day']['key']);

        [, $props] = $this->render(['day' => '2999-01-01']);
        $this->assertSame($today, $props['day']['key']);
    }

    public function test_the_sidebar_links_the_page_between_staff_and_timesheets_and_marks_it_active(): void
    {
        [$html] = $this->render();

        $this->assertMatchesRegularExpression('#<a class="bo-sidebar__link is-active" href="/admin/attendance" aria-current="page">#', $html);
        $this->assertStringContainsString('Ποιος δουλεύει', $html);

        $staff = strpos($html, 'href="/admin/staff"');
        $attendance = strpos($html, 'href="/admin/attendance"');
        $timesheets = strpos($html, 'href="/admin/timesheets"');
        $this->assertNotFalse($staff);
        $this->assertTrue($staff < $attendance && $attendance < $timesheets, 'Staff, then Who\'s working, then Timesheets');
    }

    public function test_the_route_resolves_to_the_page(): void
    {
        $resolver = $this->app()->getRouteResolver();

        $page = $resolver->computeRoutingResults('/admin/attendance', 'GET');
        $this->assertSame(RoutingResults::FOUND, $page->getRouteStatus());
        $this->assertSame(Attendance::class, $resolver->resolveRoute($page->getRouteIdentifier())->getCallable());
    }
}
