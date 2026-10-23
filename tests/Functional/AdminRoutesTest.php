<?php

declare(strict_types=1);

namespace Tests\Functional;

use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Interfaces\RouteInterface;

/** The legacy menu, supplies and recipe editing routes are gone; the page, print, statistics and JSON API routes stay. */
final class AdminRoutesTest extends TestCase
{
    /** @return string[] "METHOD pattern" for every registered route */
    private function routes(): array
    {
        $container = $GLOBALS['test_container'];
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $container);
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
        foreach (['GET /admin/menus', 'GET /admin/menu/print', 'GET /admin/menu-sections/statistics', 'GET /admin/menu-items/statistics', 'GET /admin/api/menus', 'PUT /admin/api/items/{id:[0-9]+}'] as $kept) {
            $this->assertContains($kept, $routes);
        }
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
}
