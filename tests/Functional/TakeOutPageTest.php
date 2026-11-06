<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\TakeOutApp\Homepage;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * Task 1 of the Take-away redesign: `/take-out/` renders the lean users-app skeleton with the read payload as props,
 * and `GET /take-out/api/data` is routed.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class TakeOutPageTest extends DatabaseTestCase
{
    private const ROOT = __DIR__ . '/../../';

    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    /** @return string[] "METHOD pattern" for every registered route */
    private function routes(): array
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require self::ROOT . 'app/routes.php')($app, $container);

        $found = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $found[] = $method . ' ' . $route->getPattern();
            }
        }

        return $found;
    }

    public function test_the_page_renders_the_skeleton_with_the_payload_as_props(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/take-out/');
        $response = $this->container->get(Homepage::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="users-app"', $html);
        $this->assertStringContainsString('<title>Take-away | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/users/take-out-[^"]+\.js"#', $html);
        $this->assertStringNotContainsString('bo-sidebar', $html);
        $this->assertStringNotContainsString('bootstrap', $html);

        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');
        $props = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertSame(['serverNow', 'dayLabel', 'summary', 'orders', 'requests'], array_keys($props));
        $this->assertSame(['owedTotal', 'owedCount'], array_keys($props['summary']));
        $this->assertSame(count($props['orders']), $props['summary']['owedCount']);
    }

    public function test_the_new_route_is_registered_and_the_legacy_ones_remain(): void
    {
        $routes = $this->routes();

        foreach (['GET /take-out/', 'GET /take-out/api/data', 'GET /take-out/requests/pending', 'POST /take-out/payment'] as $route) {
            $this->assertContains($route, $routes, $route);
        }
    }

    public function test_the_editor_is_vue_so_update_is_post_only_and_its_template_is_gone(): void
    {
        $routes = $this->routes();

        $this->assertContains('POST /take-out/update', $routes);
        $this->assertNotContains('GET /take-out/update', $routes, 'the editor page is the Vue section; only its write remains');
        $this->assertFileDoesNotExist(self::ROOT . 'src/templates/take_out_app/update_order.twig');
    }

    public function test_the_old_template_is_gone_and_the_build_emits_the_entry_under_its_source_path(): void
    {
        $this->assertFileDoesNotExist(self::ROOT . 'src/templates/take_out_app/homepage.twig');

        $manifest = json_decode((string) file_get_contents(self::ROOT . 'public/assets/admin/dist/.vite/manifest.json'), true);
        $this->assertArrayHasKey('src/users/sections/take-out/main.js', $manifest);
        $this->assertSame('users/take-out', $manifest['src/users/sections/take-out/main.js']['name']);
        $this->assertTrue($manifest['src/users/sections/take-out/main.js']['isEntry']);
    }
}
