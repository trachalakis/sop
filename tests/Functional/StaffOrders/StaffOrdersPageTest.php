<?php

declare(strict_types=1);

namespace Tests\Functional\StaffOrders;

use Application\Actions\UsersApp\Api\StaffOrdersData;
use Application\Actions\UsersApp\Orders;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

final class StaffOrdersPageTest extends DatabaseTestCase
{
    use StaffFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
    }

    /** @return string[] */
    private function routes(): array
    {
        $found = [];
        foreach ($this->app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $found[] = $method . ' ' . $route->getPattern();
            }
        }

        return $found;
    }

    public function test_the_page_renders_the_skeleton_for_section_staff_orders_with_the_payload_as_props(): void
    {
        $me = $this->waiter('Page Pat');
        $this->staffOrder($me, '2031-03-05 13:00', [[$this->stuffItem(), 1, null]]);
        $this->em->clear();

        $captured = [];
        $twig = $this->createMock(Twig::class);
        $twig->expects($this->once())->method('render')->willReturnCallback(function ($response, string $template, array $data) use (&$captured) {
            $captured = [$template, $data];

            return $response;
        });
        $action = $this->container->make(Orders::class, ['twig' => $twig]);
        $action((new ServerRequestFactory())->createServerRequest('GET', '/users-app/orders'), new Response());

        $this->assertSame('users_app/app_skeleton.twig', $captured[0]);
        $this->assertSame('staff-orders', $captured[1]['section']);
        $this->assertSame('Οι παραγγελίες μου', $captured[1]['pageTitle']);
        $expected = $this->container->get(StaffOrdersData::class)->payload($this->em->find(\Domain\Entities\User::class, $me->getId()));
        unset($expected['serverNow'], $captured[1]['props']['serverNow']);
        $this->assertSame($expected, $captured[1]['props']);
    }

    public function test_a_session_user_who_is_gone_goes_to_logout(): void
    {
        $this->waiter('Gone Gary');
        $stub = $this->createMock(\Domain\Entities\User::class);
        $stub->method('getId')->willReturn(2147483000);
        $_SESSION['user'] = $stub;

        $response = $this->container->get(Orders::class)((new ServerRequestFactory())->createServerRequest('GET', '/users-app/orders'), new Response());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/logout', $response->getHeaderLine('Location'));
    }

    public function test_the_real_page_renders_the_skeleton_the_section_script_and_the_payload(): void
    {
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
        $me = $this->waiter('Real Rita');
        $this->staffOrder($me, '2031-03-05 13:00', [[$this->stuffItem(), 2, null]]);
        $this->em->clear();

        $response = $this->container->get(Orders::class)((new ServerRequestFactory())->createServerRequest('GET', '/users-app/orders'), new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="users-app"', $html);
        $this->assertStringContainsString('<title>Οι παραγγελίες μου | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/users/staff-orders-[^"]+\.js"#', $html);
        $this->assertStringNotContainsString('bo-sidebar', $html);
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');
        $props = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $expected = $this->container->get(StaffOrdersData::class)->payload($this->em->find(\Domain\Entities\User::class, $me->getId()));
        $this->assertSame(array_keys($expected), array_keys($props));
        unset($expected['serverNow'], $props['serverNow']);
        $this->assertSame($expected, $props);
    }

    public function test_the_build_emits_the_staff_orders_entry_under_its_source_path(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../public/assets/admin/dist/.vite/manifest.json'), true);

        $this->assertArrayHasKey('src/users/sections/staff-orders/main.js', $manifest);
    }

    public function test_the_legacy_form_and_view_pages_are_gone(): void
    {
        $routes = $this->routes();
        $this->assertNotContains('POST /users-app/create-order', $routes);
        $this->assertNotContains('GET /users-app/view-order', $routes);
        $this->waiter('Legacy Lou');

        foreach ([['POST', '/users-app/create-order'], ['GET', '/users-app/view-order'], ['GET', '/users-app/view-order?uuid=x']] as [$method, $path]) {
            try {
                $status = $this->app->handle((new ServerRequestFactory())->createServerRequest($method, $path)->withHeader('X-Requested-With', 'XMLHttpRequest'))->getStatusCode();
            } catch (\Slim\Exception\HttpNotFoundException | \Slim\Exception\HttpMethodNotAllowedException) {
                $status = 404;
            }
            $this->assertContains($status, [404, 405], $method . ' ' . $path);
        }

        $this->assertFalse(class_exists('Application\\Actions\\UsersApp\\CreateOrder'));
        $this->assertFalse(class_exists('Application\\Actions\\UsersApp\\ViewOrder'));
        foreach (['orders', 'create_order', 'view_order'] as $template) {
            $this->assertFileDoesNotExist(__DIR__ . '/../../../src/templates/users_app/' . $template . '.twig');
        }
        $this->assertFileExists(__DIR__ . '/../../../src/templates/users_app/skeleton.twig', 'the PIN page still uses it');
    }

    public function test_routes_exist_and_create_order_get_redirects(): void
    {
        $routes = $this->routes();
        foreach (['GET /users-app/orders', 'GET /users-app/api/orders', 'POST /users-app/api/orders', 'GET /users-app/create-order'] as $r) {
            $this->assertContains($r, $routes);
        }

        $this->waiter('Redirect Ron');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/users-app/create-order');
        $response = $this->app->handle($request);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/users-app/orders', $response->getHeaderLine('Location'));
    }
}
