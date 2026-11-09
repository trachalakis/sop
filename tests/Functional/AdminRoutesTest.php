<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Homepage;
use Application\Actions\Admin\Permissions;
use Application\Actions\Admin\Printers as PrintersPage;
use Application\Actions\Admin\PrintQueue;
use Application\Actions\Admin\Roles;
use Application\Actions\Admin\UpdateUser;
use Application\Actions\Admin\Users;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Interfaces\RouteInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Routing\RoutingResults;

/** The legacy menu, supplies and recipe editing routes are gone; the page, statistics and JSON API routes stay. The menu-print page was dropped 2026-11-09. */
final class AdminRoutesTest extends TestCase
{
    private function app(): App
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);
        return $app;
    }

    /** @return string[] "METHOD pattern" for every registered route */
    private function routes(): array
    {
        $app = $this->app();
        $out = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            /** @var RouteInterface $route */
            foreach ($route->getMethods() as $method) {
                $out[] = $method . ' ' . $route->getPattern();
            }
        }
        return $out;
    }

    public function test_legacy_menu_editing_routes_are_not_registered(): void
    {
        $routes = $this->routes();
        $removed = [
            '/admin/menus/create', '/admin/menus/update', '/admin/menus/delete', '/admin/menu',
            '/admin/menu-sections/create', '/admin/menu-sections/update', '/admin/menu-sections/sort', '/admin/menu-sections/copy', '/admin/menu-sections/delete',
            '/admin/menu-items/create', '/admin/menu-items/copy', '/admin/menu-items/update', '/admin/menu-items/toggle-archive', '/admin/menu-items/toggle', '/admin/menu-items/sort', '/admin/menu-items/delete',
        ];
        foreach ($removed as $pattern) {
            foreach ($routes as $route) {
                $this->assertStringEndsNotWith(' ' . $pattern, $route, "$pattern should be gone");
            }
        }
        foreach (['GET /admin/menus', 'GET /admin/menu-sections/statistics', 'GET /admin/menu-items/statistics', 'GET /admin/api/menus', 'PUT /admin/api/items/{id:[0-9]+}'] as $kept) {
            $this->assertContains($kept, $routes);
        }
        // The menu-print subsystem (GET /admin/menu/print) was dropped 2026-11-09; to be reimplemented later.
        $this->assertNotContains('GET /admin/menu/print', $routes);
    }

    public function test_legacy_recipe_routes_are_not_registered(): void
    {
        $routes = $this->routes();
        $removed = [
            '/admin/recipes/create', '/admin/recipes/update', '/admin/recipes/delete', '/admin/menu-items/recipe',
        ];
        foreach ($removed as $pattern) {
            foreach ($routes as $route) {
                $this->assertStringEndsNotWith(' ' . $pattern, $route, "$pattern should be gone");
            }
        }
        // Every recipes API test calls its action through the container, so a wrong path or verb here
        // would ship green: the whole surface is pinned.
        foreach ([
            'GET /admin/recipes',
            'GET /admin/recipes/print',
            'GET /admin/api/recipes',
            'POST /admin/api/recipes',
            'GET /admin/api/recipes/{id:[0-9]+}',
            'PUT /admin/api/recipes/{id:[0-9]+}',
            'DELETE /admin/api/recipes/{id:[0-9]+}',
            'POST /admin/api/recipes/{id:[0-9]+}/duplicate',
            'POST /admin/api/recipes/{id:[0-9]+}/ingredients',
            'PUT /admin/api/ingredients/{id:[0-9]+}',
            'DELETE /admin/api/ingredients/{id:[0-9]+}',
            'PUT /admin/api/menu-items/{id:[0-9]+}/recipe',
            'GET /admin/invoices',
            'GET /admin/supplies',
        ] as $kept) {
            $this->assertContains($kept, $routes);
        }
    }

    public function test_legacy_supplies_routes_are_not_registered(): void
    {
        $routes = $this->routes();
        $removed = [
            '/admin/supplies/create', '/admin/supplies/update', '/admin/supplies/delete', '/admin/supply-groups/sort',
            '/admin/suppliers/create', '/admin/suppliers/update', '/admin/suppliers/delete',
        ];
        foreach ($removed as $pattern) {
            foreach ($routes as $route) {
                $this->assertStringEndsNotWith(' ' . $pattern, $route, "$pattern should be gone");
            }
        }
        foreach (['GET /admin/supplies', 'GET /admin/suppliers', 'GET /admin/invoices', 'GET /admin/supply-aliases', 'GET /admin/api/supplies', 'PUT /admin/api/supply-groups/order', 'DELETE /admin/api/suppliers/{id:[0-9]+}'] as $kept) {
            $this->assertContains($kept, $routes);
        }
    }

    public function test_legacy_staff_routes_are_not_registered(): void
    {
        $routes = $this->routes();
        $removed = [
            '/admin/users/create',
            '/admin/roles/create', '/admin/roles/update', '/admin/roles/delete',
            '/admin/permissions/create', '/admin/permissions/update', '/admin/permissions/delete',
        ];
        foreach ($removed as $pattern) {
            foreach ($routes as $route) {
                $this->assertStringEndsNotWith(' ' . $pattern, $route, "$pattern should be gone (any method)");
            }
        }
        // The old URLs answer a GET with a redirect only: a stale form POST must not reach an action.
        $this->assertNotContains('POST /admin/users/update', $routes);

        // Every staff API test calls its action through the container, so a wrong path or verb here
        // would ship green: the whole surface is pinned, and so are the routes that must survive the sweep.
        foreach ([
            'GET /admin/staff',
            'GET /admin/users',
            'GET /admin/users/update',
            'GET /admin/roles',
            'GET /admin/permissions',
            'GET /admin/users/orders',
            'GET /admin/scans/user',
            'GET /admin/timesheets',
            'GET /admin/attendance',
            'GET /admin/api/staff',
            'POST /admin/api/staff',
            'PUT /admin/api/staff/{id:[0-9]+}',
            'DELETE /admin/api/staff/{id:[0-9]+}',
            'POST /admin/api/roles',
            'PUT /admin/api/roles/{id:[0-9]+}',
            'DELETE /admin/api/roles/{id:[0-9]+}',
            'PUT /admin/api/permissions/{id:[0-9]+}',
        ] as $kept) {
            $this->assertContains($kept, $routes);
        }
    }

    public function test_a_stale_post_to_a_legacy_staff_url_is_refused_not_redirected(): void
    {
        $resolver = $this->app()->getRouteResolver();
        foreach (['/admin/users/update', '/admin/users', '/admin/roles', '/admin/permissions'] as $path) {
            $this->assertSame(
                RoutingResults::METHOD_NOT_ALLOWED,
                $resolver->computeRoutingResults($path, 'POST')->getRouteStatus(),
                "POST $path"
            );
            $this->assertSame(
                RoutingResults::FOUND,
                $resolver->computeRoutingResults($path, 'GET')->getRouteStatus(),
                "GET $path"
            );
        }
        foreach (['/admin/users/create', '/admin/roles/create', '/admin/permissions/delete'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $this->assertSame(
                    RoutingResults::NOT_FOUND,
                    $resolver->computeRoutingResults($path, $method)->getRouteStatus(),
                    "$method $path"
                );
            }
        }
    }

    public function test_the_legacy_language_toggle_route_is_gone_and_the_languages_surface_is_pinned(): void
    {
        // GET /admin/languages/toggle flipped languages.is_active with no guard, so it could deactivate the
        // default language and bypass the 409 that PUT /admin/api/languages/{id} raises. It must not resolve
        // for any verb: this goes through the router itself, not through a list of patterns.
        $resolver = $this->app()->getRouteResolver();
        foreach (['GET', 'POST', 'PUT', 'DELETE'] as $method) {
            $this->assertSame(
                RoutingResults::NOT_FOUND,
                $resolver->computeRoutingResults('/admin/languages/toggle', $method)->getRouteStatus(),
                "$method /admin/languages/toggle"
            );
        }
        // The check above can only fail if it can see a route that is there: the page must still resolve.
        $this->assertSame(
            RoutingResults::FOUND,
            $resolver->computeRoutingResults('/admin/languages', 'GET')->getRouteStatus()
        );

        // Every API test calls its action through the container, so a wrong path or verb here would ship green.
        $routes = $this->routes();
        foreach ([
            'GET /admin/languages',
            'GET /admin/api/languages',
            'POST /admin/api/languages',
            'PUT /admin/api/languages/{id:[0-9]+}/default',
            'PUT /admin/api/languages/{id:[0-9]+}',
            'DELETE /admin/api/languages/{id:[0-9]+}',
            'GET /admin/api/strings',
            'PUT /admin/api/strings/{id:[0-9]+}',
        ] as $kept) {
            $this->assertContains($kept, $routes);
        }
        foreach ($routes as $route) {
            $this->assertStringEndsNotWith('/admin/languages/toggle', $route);
        }
    }

    /**
     * The printers surface. The new page **is** `/admin/printers`, so the legacy list action was replaced in place
     * and nothing redirects (spec 2026-10-30-printers-page-design 1.8): the path resolves to the Vue page action
     * itself. The API test calls `ListPrinters` through the container, so a wrong path or verb here would ship
     * green.
     */
    public function test_the_printers_page_takes_the_legacy_path_and_the_api_is_pinned(): void
    {
        $routes = $this->routes();
        foreach ([
            'GET /admin/printers',
            'GET /admin/api/printers',
            'POST /admin/api/printers',
            'PUT /admin/api/printers/{id:[0-9]+}',
            'DELETE /admin/api/printers/{id:[0-9]+}',
            'GET /admin/printers/requests',
            'GET /admin/print-jobs',
        ] as $kept) {
            $this->assertContains($kept, $routes);
        }

        // Routing is a property of the menu, so the matrix's three routes are gone. This goes through the router
        // itself, not through a list of patterns, and for every verb: a route that came back under another verb, or
        // under a widened pattern, would still be a way to write routing from the Printers page. The list, the
        // `apply-all` sub-path and the `{sectionId}` write are each tried.
        $resolver = $this->app()->getRouteResolver();
        foreach ([
            '/admin/api/printer-routes',
            '/admin/api/printer-routes/apply-all',
            '/admin/api/printer-routes/1',
        ] as $path) {
            foreach (['GET', 'POST', 'PUT', 'DELETE'] as $method) {
                $this->assertSame(
                    RoutingResults::NOT_FOUND,
                    $resolver->computeRoutingResults($path, $method)->getRouteStatus(),
                    "$method $path"
                );
            }
        }
        // The check above can only fail if it can see a route that is there: the page must still resolve.
        $this->assertSame(
            RoutingResults::FOUND,
            $resolver->computeRoutingResults('/admin/printers', 'GET')->getRouteStatus()
        );
        foreach ($routes as $route) {
            $this->assertStringNotContainsString('printer-routes', $route);
        }

        $callables = [];
        foreach ($this->app()->getRouteCollector()->getRoutes() as $route) {
            if ($route->getPattern() === '/admin/printers' && $route->getMethods() === ['GET']) {
                $callables[] = $route->getCallable();
            }
        }
        $this->assertSame([PrintersPage::class], $callables, 'one GET route, and it is the Vue page action');
    }

    /**
     * The legacy printer editors are gone for EVERY verb, so a bookmarked form cannot reach an action.
     *
     * `/admin/printers/create` was a 500 on submission (it called a setter that assigned a dynamic property, so
     * `is_receipt_printer NOT NULL` got NULL) and hard-coded `'0.0.0.0'` as every printer's address;
     * `/admin/printers/update` let the name be edited with nothing moving the queue it addresses, and
     * `/admin/printers/delete` removed a printer on a GET — no confirmation, no queue check, and no cleanup of the
     * `menu_items_printers` rows that have no foreign key to clean them (spec 1.4, 1.6). The JSON API replaces all
     * three, so these paths must not resolve at all: this goes through the router itself, not a list of patterns.
     */
    public function test_the_legacy_printer_editor_routes_are_gone_for_every_verb(): void
    {
        $resolver = $this->app()->getRouteResolver();
        foreach (['/admin/printers/create', '/admin/printers/update', '/admin/printers/delete'] as $path) {
            foreach (['GET', 'POST', 'PUT', 'DELETE'] as $method) {
                $this->assertSame(
                    RoutingResults::NOT_FOUND,
                    $resolver->computeRoutingResults($path, $method)->getRouteStatus(),
                    "$method $path"
                );
            }
        }
        // The checks above can only fail if they can see routes that are there: the page and the two legacy
        // printer pages that survive the sweep must still resolve.
        foreach (['/admin/printers', '/admin/printers/requests', '/admin/print-jobs'] as $path) {
            $this->assertSame(
                RoutingResults::FOUND,
                $resolver->computeRoutingResults($path, 'GET')->getRouteStatus(),
                "GET $path"
            );
        }
        foreach ($this->routes() as $route) {
            foreach (['/admin/printers/create', '/admin/printers/update', '/admin/printers/delete'] as $pattern) {
                $this->assertStringEndsNotWith(' ' . $pattern, $route, "$pattern should be gone (any method)");
            }
        }
    }

    /**
     * The legacy print-jobs editors are gone for EVERY verb, and the page that replaced the list is the one GET route.
     *
     * `/admin/print-jobs/update` offered every status in a dropdown and set it through a plain setter, which is how
     * `cancelled` could be written with no `cancelled_at` or `cancelled_by`; `/admin/print-jobs/delete` removed a job on a
     * GET. The JSON API replaces both, so neither path may resolve at all: this goes through the router itself, not a
     * list of patterns. `POST /admin/print-jobs/create` stays -- it is the floor's write path.
     */
    public function test_the_legacy_routes_are_gone(): void
    {
        $resolver = $this->app()->getRouteResolver();
        foreach (['/admin/print-jobs/update', '/admin/print-jobs/delete'] as $path) {
            foreach (['GET', 'POST', 'PUT', 'DELETE'] as $method) {
                $this->assertSame(
                    RoutingResults::NOT_FOUND,
                    $resolver->computeRoutingResults($path, $method)->getRouteStatus(),
                    "$method $path"
                );
            }
        }
        foreach ($this->routes() as $route) {
            foreach (['/admin/print-jobs/update', '/admin/print-jobs/delete'] as $pattern) {
                $this->assertStringEndsNotWith(' ' . $pattern, $route, "$pattern should be gone (any method)");
            }
        }

        // The checks above can only fail if they can see routes that are there.
        $this->assertSame(RoutingResults::FOUND, $resolver->computeRoutingResults('/admin/print-jobs', 'GET')->getRouteStatus());
        $this->assertSame(RoutingResults::FOUND, $resolver->computeRoutingResults('/admin/print-jobs/create', 'POST')->getRouteStatus());

        $callables = [];
        foreach ($this->app()->getRouteCollector()->getRoutes() as $route) {
            if ($route->getPattern() === '/admin/print-jobs' && $route->getMethods() === ['GET']) {
                $callables[] = $route->getCallable();
            }
        }
        $this->assertSame([PrintQueue::class], $callables, 'one GET route, and it is the Vue page action');
    }

    /**
     * The print queue permissions migration grants the paths the routes actually have.
     *
     * The migration is a bare PDO script with no autoloader, so nothing else holds its path strings to the router: a
     * typo in `admin/api/print-jobs` would insert a row that guards nothing and leave every API call of the page a 403
     * for a granted role. This reads the strings out of the script and runs the Authorization middleware's own matching
     * rule (an unanchored regex, `migrations/lib/permission_roles.php`) over every print-jobs route the app registers.
     */
    public function test_the_print_queue_permissions_migration_covers_every_print_jobs_route(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/add_api_permissions_for_print_queue.php');
        $this->assertSame(1, preg_match('/\$targetPaths = \[([^\]]*)\];/', $source, $targets));
        $this->assertSame(1, preg_match('/\$removedPaths = \[([^\]]*)\];/', $source, $removed));
        preg_match_all("/'([^']+)'/", $targets[1], $targetMatches);
        preg_match_all("/'([^']+)'/", $removed[1], $removedMatches);
        $rows = array_map(fn(string $path) => ['path' => $path, 'allowed_roles' => 'probe'], $targetMatches[1]);
        $rule = require dirname(__DIR__, 2) . '/migrations/lib/permission_roles.php';

        $this->assertSame(['/admin/print-jobs', 'admin/api/print-jobs'], $targetMatches[1]);
        $this->assertSame(['/print-jobs/update', '/print-jobs/delete'], $removedMatches[1], 'never /print-jobs/create');

        $checked = 0;
        foreach ($this->routes() as $route) {
            [, $pattern] = explode(' ', $route, 2);
            if (!str_contains($pattern, 'print-jobs') || $pattern === '/admin/print-jobs/create') {
                continue;
            }
            $concrete = preg_replace('/\{[^}]*:[^}]*\}/', '1', $pattern);
            $this->assertSame(['probe'], $rule($concrete, $rows), "$route is not covered by the migration's rows");
            $checked++;
        }
        // The page, the list, one job, and the six writes.
        $this->assertGreaterThanOrEqual(9, $checked);
    }

    /** Asserts a 302 and returns its Location. */
    private function redirectOf(object $action, string $uri, array $query = []): string
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $uri)->withQueryParams($query);
        $response = $action($request, new Response());
        $this->assertSame(302, $response->getStatusCode());
        return $response->getHeaderLine('Location');
    }

    /**
     * The back office opens on the Dashboard: `/admin/` is rendered by `Admin\Homepage` (it used to 302 to
     * Reports, which stays at `/admin/reports`). The rendering itself is `DashboardPageTest`'s; this pins the
     * binding, and that the dashboard's read API is a GET beside it.
     *
     * The house icon on every legacy admin page points at `/admin/`, so this is also what those links now reach.
     */
    public function test_the_back_office_root_is_the_dashboard_and_reports_keeps_its_own_path(): void
    {
        $routes = $this->routes();

        $this->assertContains('GET /admin/', $routes);
        $this->assertContains('GET /admin/api/dashboard', $routes);
        $this->assertContains('GET /admin/reports', $routes);

        $resolver = $this->app()->getRouteResolver();
        $root = $resolver->computeRoutingResults('/admin/', 'GET');
        $this->assertSame(RoutingResults::FOUND, $root->getRouteStatus());
        $this->assertSame(Homepage::class, $resolver->resolveRoute($root->getRouteIdentifier())->getCallable());
    }

    public function test_the_legacy_staff_urls_redirect(): void
    {
        $this->assertSame('/admin/staff', $this->redirectOf(new Users(), '/admin/users'));
        $this->assertSame('/admin/staff?tab=roles', $this->redirectOf(new Roles(), '/admin/roles'));
        $this->assertSame('/admin/staff?tab=roles', $this->redirectOf(new Permissions(), '/admin/permissions'));

        $update = new UpdateUser();
        $this->assertSame('/admin/staff?person=7', $this->redirectOf($update, '/admin/users/update', ['id' => '7']));
        $this->assertSame('/admin/staff?person=12', $this->redirectOf($update, '/admin/users/update', ['id' => '012']));
        foreach ([[], ['id' => ''], ['id' => 'abc'], ['id' => '7abc'], ['id' => '0'], ['id' => '-3'], ['id' => '1.5'], ['id' => ['7']], ['id' => '7&tab=roles']] as $query) {
            $this->assertSame(
                '/admin/staff',
                $this->redirectOf($update, '/admin/users/update', $query),
                'junk id ' . json_encode($query)
            );
        }
    }
}
