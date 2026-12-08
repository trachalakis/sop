<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\OrdersApp\Api\BoardData;
use Application\Actions\OrdersApp\Homepage;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/orders-app/` renders the users-app skeleton with the board payload as props, and the new API routes exist.
 *
 * The page is checked twice: against a Twig double that records what it was asked to render, and rendered for real
 * through the skeleton (needs a Vite build: cd frontend && npm run build). Props are compared with
 * {@see BoardData::payload()} / the routed `GET /api/data` answer.
 */
final class OrdersAppPageTest extends DatabaseTestCase
{
    use OrdersFixtures;

    private const ROOT = __DIR__ . '/../../../';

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

    /** Strips the one value that is the clock. */
    private function withoutClock(array $payload): array
    {
        unset($payload['serverNow']);

        return $payload;
    }

    public function test_the_page_renders_the_skeleton_for_section_orders_with_the_board_payload_as_props(): void
    {
        $this->waiter('Wendy Waiter');
        $this->openOrder($this->table(), [[$this->item(), 1, []]]);
        $this->em->clear();

        $captured = [];
        $twig = $this->createMock(Twig::class);
        $twig->expects($this->once())->method('render')->willReturnCallback(
            function ($response, string $template, array $data) use (&$captured) {
                $captured = [$template, $data];

                return $response;
            }
        );
        $action = $this->container->make(Homepage::class, ['twig' => $twig]);
        $action((new ServerRequestFactory())->createServerRequest('GET', '/orders-app/'), new Response());

        $this->assertSame('users_app/app_skeleton.twig', $captured[0]);
        $this->assertSame('orders', $captured[1]['section']);
        $this->assertNotSame('', $captured[1]['pageTitle']);
        $this->assertSame(
            $this->withoutClock($this->container->get(BoardData::class)->payload()),
            $this->withoutClock($captured[1]['props']),
            'props == the board payload that GET /api/data answers',
        );
    }

    public function test_the_api_data_route_answers_the_same_payload(): void
    {
        $this->waiter('Wendy Waiter');
        $this->em->clear();

        $response = $this->container->get(BoardData::class)(
            (new ServerRequestFactory())->createServerRequest('GET', '/orders-app/api/data'),
            new Response(),
        );
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(array_keys($this->container->get(BoardData::class)->payload()), array_keys($body));
        $this->assertSame('Wendy Waiter', $body['user']['name']);
    }

    public function test_the_new_routes_are_registered_and_the_legacy_ones_are_gone(): void
    {
        $routes = $this->routes();

        foreach ([
            'GET /orders-app/', 'GET /orders-app/api/data', 'GET /orders-app/api/orders/{id:[0-9]+}', 'GET /orders-app/api/menu',
            'POST /orders-app/api/orders', 'PUT /orders-app/api/orders/{id:[0-9]+}/guests',
        ] as $route) {
            $this->assertContains($route, $routes, $route);
        }
        $legacy = ['/create', '/payment', '/print-receipt', '/catch-of-the-day', '/update', '/transfer-entry'];
        foreach ($routes as $route) {
            foreach ($legacy as $path) {
                $this->assertStringNotContainsString(' /orders-app' . $path, $route . ' ', 'legacy route still registered: ' . $route);
            }
        }
    }

    public function test_the_legacy_waiter_paths_no_longer_resolve(): void
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require self::ROOT . 'app/routes.php')($app, $container);

        foreach (['/create', '/payment', '/print-receipt', '/catch-of-the-day', '/update', '/transfer-entry'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                try {
                    $status = $app->handle((new ServerRequestFactory())->createServerRequest($method, '/orders-app' . $path))->getStatusCode();
                } catch (\Slim\Exception\HttpNotFoundException | \Slim\Exception\HttpMethodNotAllowedException) {
                    $status = 404;
                }
                $this->assertContains($status, [404, 405], $method . ' /orders-app' . $path);
            }
        }
    }

    public function test_the_real_page_renders_the_skeleton_the_section_script_and_the_board_payload(): void
    {
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
        $this->waiter('Wendy Waiter');
        $this->openOrder($this->table(), [[$this->item(), 1, []]]);
        $this->em->clear();

        $response = $this->container->get(Homepage::class)((new ServerRequestFactory())->createServerRequest('GET', '/orders-app/'), new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="users-app"', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/users/orders-[^"]+\.js"#', $html);
        $this->assertStringNotContainsString('bo-sidebar', $html);
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');
        $props = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $expected = $this->container->get(BoardData::class)->payload();
        $this->assertSame(array_keys($expected), array_keys($props));
        $this->assertSame($this->withoutClock($expected), $this->withoutClock($props));
    }

    public function test_the_routed_endpoints_answer_for_a_webmaster(): void
    {
        $this->waiter('Wendy Waiter');
        $order = $this->openOrder($this->table(), [[$this->item(), 1, []]]);
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require self::ROOT . 'app/routes.php')($app, $container);

        foreach (['/orders-app/api/data', '/orders-app/api/orders/' . $order->getId(), '/orders-app/api/menu'] as $path) {
            $this->em->clear();
            $response = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
            $this->assertSame(200, $response->getStatusCode(), $path);
            $this->assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'), $path);
        }
        $this->em->clear();
        $missing = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/orders-app/api/orders/2147480000'));
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame('not_found', json_decode((string) $missing->getBody(), true)['error']['code']);
    }

    public function test_the_api_requires_a_session(): void
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require self::ROOT . 'app/routes.php')($app, $container);
        unset($_SESSION['user']);

        $response = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/orders-app/api/data'));

        $this->assertSame(401, $response->getStatusCode(), 'JSON 401, not a redirect to /login');
    }
}
