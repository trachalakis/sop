<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Dashboard\ListData;
use Application\Actions\Admin\Homepage;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/admin/` as the Dashboard: the Vue shell with the read API's payload embedded as props. No longer a redirect.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class DashboardPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    /** @return array{0: string, 1: array, 2: int} the rendered HTML, the decoded props and the status */
    private function render(): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/');
        $response = $this->container->get(Homepage::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), 'rendered, not redirected');
        $this->assertSame('', $response->getHeaderLine('Location'));
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');

        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true), $response->getStatusCode()];
    }

    public function test_the_front_door_renders_the_dashboard_skeleton_with_the_payload_as_props(): void
    {
        [$html, $props] = $this->render();

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('bo-sidebar', $html);
        $this->assertStringContainsString('<title>Dashboard | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/dashboard-[^"]+\.js"#', $html);
        $this->assertSame(['serverNow', 'dateLine', 'kpis', 'chart', 'topItems', 'rightNow', 'staff'], array_keys($props));
    }

    public function test_the_props_are_the_one_builders_answer(): void
    {
        $expected = json_decode(json_encode($this->container->get(ListData::class)->payload()), true);
        [, $props] = $this->render();

        // Two clocks, so the instant and the line derived from it may differ by a tick; the shape may not.
        foreach (['serverNow', 'dateLine'] as $key) {
            unset($expected[$key], $props[$key]);
        }
        $this->assertSame(array_keys($expected), array_keys($props));
        $this->assertSame(array_keys($expected['kpis']), array_keys($props['kpis']));
    }

    public function test_the_sidebar_links_the_dashboard_first_and_marks_it_active(): void
    {
        [$html] = $this->render();

        $this->assertMatchesRegularExpression('#<a class="bo-sidebar__link is-active" href="/admin/" aria-current="page">#', $html);
        $this->assertDoesNotMatchRegularExpression('#href="/admin/reports"[^>]*aria-current="page"#', $html);
        $this->assertLessThan(strpos($html, 'href="/admin/menus"'), strpos($html, 'class="bo-sidebar__link is-active" href="/admin/"'));
    }
}
