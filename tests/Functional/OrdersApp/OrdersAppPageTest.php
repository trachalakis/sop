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
 * The Vite entry for section `orders` is built in a later task, so the skeleton cannot render here yet (`vite_asset()`
 * throws on a missing entry). The page action is therefore checked against a Twig double that records what it was
 * asked to render, and the props are compared with {@see BoardData::payload()} / the routed `GET /api/data` answer.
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

    public function test_the_new_routes_are_registered_and_the_legacy_ones_remain_until_task_10(): void
    {
        $routes = $this->routes();

        foreach ([
            'GET /orders-app/', 'GET /orders-app/api/data', 'GET /orders-app/api/orders/{id:[0-9]+}', 'GET /orders-app/api/menu',
            'POST /orders-app/api/orders', 'PUT /orders-app/api/orders/{id:[0-9]+}/guests',
            'POST /orders-app/create', 'POST /orders-app/update', 'GET /orders-app/payment',
        ] as $route) {
            $this->assertContains($route, $routes, $route);
        }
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
