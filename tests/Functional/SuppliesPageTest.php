<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Suppliers;
use Application\Actions\Admin\Supplies;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/** Requires a Vite build: cd frontend && npm run build */
final class SuppliesPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    public function test_renders_the_vue_shell_with_the_api_payload(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/supplies');
        $response = $this->container->get(Supplies::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('<title>Προμήθειες | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#assets/sections/supplies-[^"]+\.js#', $html);

        preg_match('/data-props="([^"]*)"/', $html, $m);
        $props = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertSame(['data'], array_keys($props));
        $this->assertSame(['groups', 'supplies', 'suppliers', 'units'], array_keys($props['data']));
    }

    public function test_suppliers_redirects_to_the_suppliers_tab(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/suppliers');
        $response = $this->container->get(Suppliers::class)($request, new Response());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin/supplies?tab=suppliers', $response->getHeaderLine('Location'));
    }

    public function test_highlights_the_suppliers_sidebar_link_on_the_suppliers_tab(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/supplies')
            ->withQueryParams(['tab' => 'suppliers']);
        $response = $this->container->get(Supplies::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertStringContainsString('class="bo-sidebar__link is-active is-sub" href="/admin/supplies?tab=suppliers"', $html);
        $this->assertStringContainsString('class="bo-sidebar__link" href="/admin/supplies"', $html);
    }

    public function test_highlights_the_supplies_sidebar_link_by_default(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/supplies');
        $response = $this->container->get(Supplies::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertStringContainsString('class="bo-sidebar__link is-active" href="/admin/supplies"', $html);
        $this->assertStringContainsString('class="bo-sidebar__link is-sub" href="/admin/supplies?tab=suppliers"', $html);
    }
}
