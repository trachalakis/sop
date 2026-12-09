<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\UsersApp\Api\HomeData;
use Application\Actions\UsersApp\Home;
use Domain\Entities\Role;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * The employee's front door (spec 2026-11-05 employee home): `GET /users-app/` renders the lean phone skeleton with
 * `GET /users-app/api/home`'s own payload as props, and the legacy Bootstrap homepage is gone.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class EmployeeHomePageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    private function app(): App
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);
        $app->addRoutingMiddleware();

        return $app;
    }

    private function employee(string $name): User
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => 'employee'])
            ?? StaffEntitiesTest::makeRole($this->em, 'employee', 'Employee');
        $user = new User(true, 'home-page-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, 15.0, [$role]);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();
        $_SESSION['user'] = $user;

        return $user;
    }

    private function grantUsersAppToEmployee(): void
    {
        $this->em->getConnection()->executeStatement("DELETE FROM user_permissions WHERE path = '/users-app/*'");
        $row = new UserPermission();
        $row->setPath('/users-app/*');
        $row->setAllowedRoles(['employee']);
        $this->em->persist($row);
        $this->em->flush();
    }

    /** @return array{0: string, 1: array} */
    private function props(string $html): array
    {
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');

        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    public function test_the_home_page_renders_the_skeleton_with_the_payload_as_props(): void
    {
        $user = $this->employee('Home Owner');

        $response = $this->container->get(Home::class)(
            (new ServerRequestFactory())->createServerRequest('GET', '/users-app/'),
            new Response()
        );
        $this->assertSame(200, $response->getStatusCode());
        [$html, $props] = $this->props((string) $response->getBody());

        $this->assertStringContainsString('id="users-app"', $html);
        $this->assertStringContainsString('<title>Αρχική | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/users/home-[^"]+\.js"#', $html);
        $this->assertSame(['serverNow', 'user', 'shift', 'minutesToday', 'apps'], array_keys($props));
        $this->assertSame(['name' => 'Home Owner'], $props['user']);
        $this->assertSame(
            $this->container->get(HomeData::class)->payload($this->em->getRepository(User::class)->find($user->getId()), new \DateTimeImmutable($props['serverNow']))['apps'],
            $props['apps']
        );
    }

    public function test_an_employee_reaches_the_page_through_the_real_middleware_and_a_stranger_does_not(): void
    {
        $this->grantUsersAppToEmployee();
        $this->employee('Through Middleware');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/users-app/');

        $response = $this->app()->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="users-app"', (string) $response->getBody());

        $stranger = new User(true, 'home-page-' . bin2hex(random_bytes(4)) . '@example.test', '1234', 'No Role', 15.0, []);
        $stranger->setNotes(null);
        $this->em->persist($stranger);
        $this->em->flush();
        $_SESSION['user'] = $stranger;
        $denied = $this->app()->handle($request);
        $this->assertSame(302, $denied->getStatusCode());
        $this->assertSame('/login', $denied->getHeaderLine('Location'));
    }

    public function test_the_page_renders_for_a_user_with_two_open_scans(): void
    {
        // The state the toggle refuses as `two_open`; the front door must still open (the retired page did).
        $user = $this->employee('Two Open');
        $now = new \DateTime('now', new \DateTimeZone('Europe/Athens'));
        foreach ([1, 2] as $hoursAgo) {
            $this->em->persist(new \Domain\Entities\Scan(10.0, (clone $now)->modify("-$hoursAgo minutes"), null, $user));
        }
        $this->em->flush();

        $response = $this->container->get(Home::class)(
            (new ServerRequestFactory())->createServerRequest('GET', '/users-app/'),
            new Response()
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_the_legacy_homepage_is_gone(): void
    {
        $this->assertFalse(class_exists('Application\\Actions\\UsersApp\\Homepage'));
        $this->assertFileDoesNotExist(__DIR__ . '/../../src/Application/Actions/UsersApp/Homepage.php');
        $this->assertFileDoesNotExist(__DIR__ . '/../../src/templates/users_app/homepage.twig');
    }

    public function test_the_routes_keep_the_self_order_pages_and_point_the_front_door_at_home(): void
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $this->container);
        $handlers = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $handlers[$method . ' ' . $route->getPattern()] = $route->getCallable();
            }
        }

        $this->assertSame(Home::class, $handlers['GET /users-app/']);
        foreach (['GET /users-app/orders', 'GET /users-app/create-order', 'GET /users-app/hours', 'GET /users-app/api/home'] as $key) {
            $this->assertArrayHasKey($key, $handlers);
        }
    }

    public function test_my_orders_renders_for_an_employee_and_the_old_form_address_redirects_there(): void
    {
        $this->grantUsersAppToEmployee();
        $this->employee('Self Orders');

        $page = $this->app()->handle((new ServerRequestFactory())->createServerRequest('GET', '/users-app/orders'));
        $this->assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        $this->assertStringContainsString('id="users-app"', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/users/staff-orders-[^"]+\.js"#', $html);

        $response = $this->app()->handle((new ServerRequestFactory())->createServerRequest('GET', '/users-app/create-order'));
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/users-app/orders', $response->getHeaderLine('Location'));
    }

    public function test_the_build_emits_the_users_home_entry_under_its_source_path(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../public/assets/admin/dist/.vite/manifest.json'), true);

        $this->assertArrayHasKey('src/users/sections/home/main.js', $manifest);
    }
}
