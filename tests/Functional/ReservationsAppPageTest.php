<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\ReservationsApp\ReservationsApp;
use Domain\Entities\Role;
use Domain\Entities\User;
use Slim\App;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * Task 4 of the Reservations redesign: `/reservations-app/` renders the lean users-app skeleton with the read
 * payload as its props, and the legacy page, its four endpoints and its actions are gone.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class ReservationsAppPageTest extends DatabaseTestCase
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

    private function app(): App
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);
        $app->addRoutingMiddleware();

        return $app;
    }

    private function userWithRole(string $roleName): User
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => $roleName])
            ?? StaffEntitiesTest::makeRole($this->em, $roleName, ucfirst($roleName));
        $user = new User(true, 'resv-page-' . bin2hex(random_bytes(4)) . '@example.test', '1234', 'Resv ' . $roleName, 15.0, [$role]);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();
        $_SESSION['user'] = $user;

        return $user;
    }

    /** @return string[] "METHOD pattern" for every registered route */
    private function routes(): array
    {
        $found = [];
        foreach ($this->app()->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $found[] = $method . ' ' . $route->getPattern();
            }
        }

        return $found;
    }

    public function test_the_page_renders_the_skeleton_with_the_payload_as_props(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/reservations-app/');
        $response = $this->container->get(ReservationsApp::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="users-app"', $html);
        $this->assertStringContainsString('<title>Κρατήσεις | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/users/reservations-[^"]+\.js"#', $html);
        $this->assertStringNotContainsString('bo-sidebar', $html);
        $this->assertStringNotContainsString('bootstrap', $html);

        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');
        $props = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertSame(['date', 'serverNow', 'window', 'tables', 'reservations'], array_keys($props));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $props['date']);
    }

    public function test_the_page_is_reached_through_the_real_middleware_by_employee_and_terminal(): void
    {
        foreach (['employee', 'terminal'] as $role) {
            $this->userWithRole($role);
            $response = $this->app()->handle((new ServerRequestFactory())->createServerRequest('GET', '/reservations-app/'));
            $this->assertSame(200, $response->getStatusCode(), $role);
            $this->assertStringContainsString('id="users-app"', (string) $response->getBody(), $role);
        }
    }

    public function test_a_role_outside_the_permission_row_is_redirected_to_login(): void
    {
        $this->userWithRole('cleaning');
        $response = $this->app()->handle((new ServerRequestFactory())->createServerRequest('GET', '/reservations-app/'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
        $this->assertStringNotContainsString('id="users-app"', (string) $response->getBody());
    }

    public function test_the_legacy_routes_are_gone_and_the_new_ones_remain(): void
    {
        $routes = $this->routes();

        foreach (['GET /reservations-app/data', 'GET /reservations-app/create', 'POST /reservations-app/create',
                  'GET /reservations-app/update', 'POST /reservations-app/update', 'POST /reservations-app/assign-tables',
                  'GET /reservations-app/toggle-table-lock'] as $legacy) {
            $this->assertNotContains($legacy, $routes, $legacy);
        }
        foreach (['GET /reservations-app/', 'GET /reservations-app/api/data', 'POST /reservations-app/api/reservations'] as $kept) {
            $this->assertContains($kept, $routes, $kept);
        }
    }

    public function test_the_legacy_urls_do_not_resolve_through_the_app(): void
    {
        $this->userWithRole('employee');
        foreach (['GET' => ['/reservations-app/data', '/reservations-app/create', '/reservations-app/update'], 'POST' => ['/reservations-app/assign-tables', '/reservations-app/create']] as $verb => $paths) {
            foreach ($paths as $path) {
                try {
                    $status = $this->app()->handle((new ServerRequestFactory())->createServerRequest($verb, $path))->getStatusCode();
                } catch (HttpNotFoundException | HttpMethodNotAllowedException) {
                    $status = 404;
                }
                $this->assertSame(404, $status, $verb . ' ' . $path);
            }
        }
    }

    public function test_the_legacy_actions_and_templates_no_longer_exist(): void
    {
        foreach (['Homepage', 'CreateReservation', 'UpdateReservation', 'AssignReservationTables', 'ToggleTableLock', 'ReservationsData'] as $action) {
            $this->assertFileDoesNotExist(self::ROOT . 'src/Application/Actions/ReservationsApp/' . $action . '.php', $action);
        }
        foreach (['homepage', 'create_reservation', 'update_reservation'] as $template) {
            $this->assertFileDoesNotExist(self::ROOT . 'src/templates/reservations_app/' . $template . '.twig', $template);
        }
        // The new page and the API actions live on.
        $this->assertFileExists(self::ROOT . 'src/Application/Actions/ReservationsApp/ReservationsApp.php');
        $this->assertFileExists(self::ROOT . 'src/Application/Actions/ReservationsApp/Api/ListData.php');
    }

    public function test_the_build_emits_the_users_reservations_entry_under_its_source_path(): void
    {
        $manifest = json_decode((string) file_get_contents(self::ROOT . 'public/assets/admin/dist/.vite/manifest.json'), true);

        $this->assertArrayHasKey('src/users/sections/reservations/main.js', $manifest);
        $this->assertSame('users/reservations', $manifest['src/users/sections/reservations/main.js']['name']);
        $this->assertTrue($manifest['src/users/sections/reservations/main.js']['isEntry']);
    }
}
