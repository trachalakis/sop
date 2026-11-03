<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\ShoppingListsApp\Api\ListData;
use Application\Actions\ShoppingListsApp\ShoppingApp;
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
 * The redesigned Shopping Lists page takes its place (spec 2026-11-04 section 1): `/shopping-lists-app` renders the lean
 * users-app skeleton with `GET /shopping-lists-app/api/data`'s payload as props, the legacy `/update` page redirects to
 * it, and the legacy `POST /save` route and its two classes are gone.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class ShoppingAppPageTest extends DatabaseTestCase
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

    private function userWithRole(string $roleName): User
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => $roleName])
            ?? StaffEntitiesTest::makeRole($this->em, $roleName, $roleName);
        $user = new User(true, 'shop-page-' . bin2hex(random_bytes(4)) . '@example.test', '1234', 'Shopper', 15.0, [$role]);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    public function test_the_page_renders_the_lean_skeleton_with_the_payload_as_props(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/shopping-lists-app');
        $response = $this->container->get(ShoppingApp::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="users-app"', $html);
        $this->assertStringContainsString('<title>Ψώνια | Test Site</title>', $html);
        $this->assertStringNotContainsString('Οι ώρες μου', $html, 'the skeleton must not fall back to the Hours title');
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/users/shopping-[^"]+\.js"#', $html);
        $this->assertStringNotContainsString('bo-sidebar', $html);

        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');
        $props = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        // The props went through JSON (0.0 reads back as 0), so the expected payload takes the same trip.
        $expected = json_decode(json_encode($this->container->get(ListData::class)->payload(), JSON_UNESCAPED_UNICODE), true);
        // serverNow moves between two builds; every other key is the same builder's answer.
        unset($props['serverNow'], $expected['serverNow']);
        $this->assertSame($expected, $props);
    }

    public function test_the_legacy_update_page_redirects_to_the_new_one(): void
    {
        $_SESSION['user'] = $this->userWithRole('webmaster');
        $response = $this->app()->handle((new ServerRequestFactory())->createServerRequest('GET', '/shopping-lists-app/update'));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/shopping-lists-app', $response->getHeaderLine('Location'));
    }

    public function test_the_page_route_is_registered_and_the_legacy_save_route_is_gone(): void
    {
        $routes = [];
        foreach ($this->app()->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $routes[] = $method . ' ' . $route->getPattern();
            }
        }

        $this->assertContains('GET /shopping-lists-app', $routes);
        $this->assertContains('GET /shopping-lists-app/api/data', $routes);
        $this->assertContains('POST /shopping-lists-app/api/list', $routes);
        $this->assertNotContains('POST /shopping-lists-app/save', $routes);

        $_SESSION['user'] = $this->userWithRole('webmaster');
        $post = (new ServerRequestFactory())->createServerRequest('POST', '/shopping-lists-app/save')
            ->withHeader('X-Requested-With', 'XMLHttpRequest');
        $this->expectException(\Slim\Exception\HttpNotFoundException::class);
        $this->app()->handle($post);
    }

    public function test_the_legacy_classes_and_template_no_longer_exist(): void
    {
        $this->assertFalse(class_exists('Application\Actions\ShoppingListsApp\SaveShoppingList'));
        $this->assertFalse(class_exists('Application\Actions\ShoppingListsApp\UpdateShoppingList'));
        $this->assertFileDoesNotExist(__DIR__ . '/../../src/templates/shopping_lists_app/update_shopping_list.twig');
    }

    /**
     * The migration's job, checked against the middleware's own rule: one `shopping-lists-app` row lets a manager reach the
     * page and both API paths, which the legacy `/update` and `/save` rows never matched.
     */
    public function test_one_shopping_lists_app_row_covers_the_page_and_the_api_paths(): void
    {
        $permission = new UserPermission();
        $permission->setPath('shopping-lists-app');
        $permission->setAllowedRoles(['shopping_lists_manager']);
        $this->em->persist($permission);
        $this->em->flush();
        $manager = $this->userWithRole('shopping_lists_manager');
        $_SESSION['user'] = $manager;

        foreach (['/shopping-lists-app', '/shopping-lists-app/api/data'] as $path) {
            $response = $this->app()->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
            $this->assertSame(200, $response->getStatusCode(), $path);
        }
    }

    public function test_the_migration_dry_run_reports_and_writes_nothing(): void
    {
        $script = __DIR__ . '/../../migrations/add_api_permissions_for_shopping_lists_app.php';
        $this->assertFileExists($script);
        $before = $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM user_permissions WHERE path = 'shopping-lists-app'");

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --dry-run 2>&1', $out, $code);
        $text = implode("\n", $out);

        $this->assertSame(0, $code, $text);
        // Whether the row is still to be inserted or already there, the script says so about the Shopping Lists app.
        $this->assertMatchesRegularExpression('/shopping-lists-app|Shopping Lists app/', $text);
        $this->assertStringContainsString('Dry run', $text);
        // Dry run is a different connection; nothing it did can be visible, and nothing may have been committed.
        $after = $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM user_permissions WHERE path = 'shopping-lists-app'");
        $this->assertSame($before, $after);
    }
}
