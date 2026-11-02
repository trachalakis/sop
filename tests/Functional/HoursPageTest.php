<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Actions\UsersApp\Hours;
use DateTime;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * The employee Hours page takes its place (spec 2026-11-03 §1.1, §3): `/users-app/hours` renders the lean phone
 * skeleton with the API's payload as props, `/users-app/scans` redirects to it, the GET-that-mutates `/users-app/clock`
 * is gone, and the homepage no longer carries the jQuery start/stop button.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class HoursPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    private function user(string $name): User
    {
        $user = new User(true, 'hours-page-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, 15.0, []);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /** @return array{0: string, 1: array} the rendered HTML and the decoded props */
    private function render(User $user, array $query = []): array
    {
        $_SESSION['user'] = $user;
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/users-app/hours')->withQueryParams($query);
        $response = $this->container->get(Hours::class)($request, new Response());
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
        $app->addRoutingMiddleware();

        return $app;
    }

    private function asEmployee(string $name): User
    {
        $role = $this->em->getRepository(\Domain\Entities\Role::class)->findOneBy(['name' => 'employee'])
            ?? StaffEntitiesTest::makeRole($this->em, 'employee', 'Employee');
        $user = $this->user($name);
        $user->setRoles([$role]);
        $this->em->flush();
        $_SESSION['user'] = $user;

        return $user;
    }

    public function test_the_page_renders_the_lean_skeleton_with_the_payload_as_props(): void
    {
        $user = $this->user('Page Owner');

        [$html, $props] = $this->render($user);

        $this->assertStringContainsString('id="users-app"', $html);
        $this->assertStringContainsString('<title>Οι ώρες μου | Test Site</title>', $html);
        $this->assertStringContainsString('name="viewport"', $html);
        // The entry the skeleton asks for is the one the build emits: users/hours, keyed by its source path.
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/users/hours-[^"]+\.js"#', $html);
        // Lean: no admin shell, no sidebar, no legacy framework.
        $this->assertStringNotContainsString('bo-sidebar', $html);
        $this->assertStringNotContainsString('bo-shell', $html);
        $this->assertStringNotContainsString('bootstrap', $html);
        $this->assertStringNotContainsString('assets/shell-', $html);

        $this->assertSame(['me', 'openShift', 'months', 'detail', 'serverNow'], array_keys($props));
        $this->assertSame('Page Owner', $props['me']['name']);
        $this->assertSame(HoursSupport::now()->format('Y-m'), $props['detail']['month']);
        $this->assertNull($props['openShift']);
    }

    public function test_month_passes_through_and_a_garbled_one_opens_the_current_month(): void
    {
        $lastMonth = HoursSupport::now()->modify('first day of last month')->format('Y-m');
        $user = $this->user('Month Walker');
        $scan = new Scan(8.0, new DateTime($lastMonth . '-02 09:00', HoursSupport::zone()), new DateTime($lastMonth . '-02 10:00', HoursSupport::zone()), $user);
        $this->em->persist($scan);
        $this->em->flush();

        [, $props] = $this->render($user, ['month' => $lastMonth]);
        $this->assertSame($lastMonth, $props['detail']['month']);
        $this->assertSame(60, $props['detail']['minutes']);

        $current = HoursSupport::now()->format('Y-m');
        foreach (['nonsense', '2026-13', ['2026-11'], ''] as $garbled) {
            [, $props] = $this->render($user, ['month' => $garbled]);
            $this->assertSame($current, $props['detail']['month'], 'garbled month: ' . json_encode($garbled));
        }
    }

    public function test_an_employee_reaches_the_page_through_the_real_middleware_and_a_stranger_does_not(): void
    {
        $this->asEmployee('Through Middleware');
        $app = $this->app();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/users-app/hours');

        $response = $app->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="users-app"', (string) $response->getBody());

        $_SESSION['user'] = $this->user('No Role');
        $denied = $this->app()->handle($request);
        $this->assertSame(302, $denied->getStatusCode(), 'the wildcard row is for the employee role only; a page denial redirects');
        $this->assertSame('/login', $denied->getHeaderLine('Location'));
        $this->assertStringNotContainsString('id="users-app"', (string) $denied->getBody());
    }

    public function test_scans_redirects_to_hours(): void
    {
        $this->asEmployee('Old Bookmark');
        $response = $this->app()->handle((new ServerRequestFactory())->createServerRequest('GET', '/users-app/scans'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/users-app/hours', $response->getHeaderLine('Location'));
    }

    public function test_clock_is_gone_for_every_verb(): void
    {
        $this->asEmployee('Clock Puncher');
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            try {
                $status = $this->app()->handle((new ServerRequestFactory())->createServerRequest($verb, '/users-app/clock'))->getStatusCode();
            } catch (HttpNotFoundException) {
                $status = 404;
            }
            $this->assertSame(404, $status, $verb . ' /users-app/clock');
        }
    }

    public function test_the_route_table_names_hours_and_neither_clock_nor_a_scans_page(): void
    {
        $patterns = [];
        foreach ($this->app()->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $patterns[] = $method . ' ' . $route->getPattern();
            }
        }
        $this->assertContains('GET /users-app/hours', $patterns);
        $this->assertContains('GET /users-app/scans', $patterns);
        foreach ($patterns as $pattern) {
            $this->assertStringNotContainsString('/users-app/clock', $pattern);
        }
        $this->assertFileDoesNotExist(__DIR__ . '/../../src/Application/Actions/UsersApp/Clock.php');
        $this->assertFileDoesNotExist(__DIR__ . '/../../src/Application/Actions/UsersApp/Scans.php');
        $this->assertFileDoesNotExist(__DIR__ . '/../../src/templates/users_app/scans.twig');
    }

    public function test_the_homepage_links_to_hours_and_carries_no_start_stop_button(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../src/templates/users_app/homepage.twig');

        $this->assertStringContainsString('href="/users-app/hours">Ώρες εργασίας', $source);
        $this->assertStringNotContainsString('/users-app/scans', $source);
        $this->assertStringNotContainsString('start-stop', $source);
        $this->assertStringNotContainsString('bootbox', $source);
        $this->assertStringNotContainsString('/users-app/clock', $source);
        $this->assertStringNotContainsString('axios', $source, 'nothing on the page uses it any more');
        $this->assertStringNotContainsString('code.jquery.com', $source, 'the base skeleton already loads jQuery');
    }

    public function test_the_build_emits_the_users_hours_entry_under_its_source_path(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../public/assets/admin/dist/.vite/manifest.json'), true);

        $this->assertArrayHasKey('src/users/sections/hours/main.js', $manifest);
        $this->assertSame('users/hours', $manifest['src/users/sections/hours/main.js']['name']);
        $this->assertTrue($manifest['src/users/sections/hours/main.js']['isEntry']);
        $this->assertArrayHasKey('src/admin/sections/tables/main.js', $manifest, 'the admin sections still build');
        $this->assertFileExists(__DIR__ . '/../../frontend/src/users/messages/el.js');
    }
}
