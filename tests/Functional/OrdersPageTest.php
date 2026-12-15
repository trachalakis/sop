<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Orders;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Routing\RoutingResults;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/admin/orders` as a page: the Vue shell with the read payload as props; the legacy open/delete routes are gone.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class OrdersPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    private function render(array $query = []): string
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/orders')->withQueryParams($query);
        $response = $this->container->get(Orders::class)($request, new Response());
        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    private function app(): App
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);

        return $app;
    }

    public function test_the_page_renders_the_skeleton_with_props(): void
    {
        $html = $this->render(['date' => 'garbage']);

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/orders-[^"]+\.js"#', $html);
        $this->assertStringContainsString('<title>Παραγγελίες | ', $html);
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m));
        $props = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertSame(['serverNow', 'date', 'today', 'minDate', 'menu', 'menus', 'kpis', 'rows', 'total', 'limit', 'offset'], array_keys($props));
        $this->assertSame($props['today'], $props['date']);
    }

    public function test_the_sidebar_links_orders_active_in_the_main_group(): void
    {
        $html = $this->render();

        $this->assertMatchesRegularExpression('#<a class="bo-sidebar__link is-active" href="/admin/orders" aria-current="page">#', $html);
        $dash = strpos($html, 'href="/admin/"');
        $orders = strpos($html, 'href="/admin/orders"');
        $menus = strpos($html, 'href="/admin/menus"');
        // The "Περισσότερα" group label was removed from the sidebar on 2026-12-08 (be1febc); the order still holds.
        $this->assertTrue($dash < $orders && $orders < $menus, 'Dashboard, Orders, then Menus');
    }

    public function test_routes(): void
    {
        $resolver = $this->app()->getRouteResolver();

        foreach (['/admin/orders', '/admin/api/orders'] as $path) {
            $this->assertSame(RoutingResults::FOUND, $resolver->computeRoutingResults($path, 'GET')->getRouteStatus(), $path);
        }
        foreach (['/admin/orders/open', '/admin/orders/delete'] as $path) {
            $this->assertSame(RoutingResults::NOT_FOUND, $resolver->computeRoutingResults($path, 'GET')->getRouteStatus(), $path);
        }
    }
}
