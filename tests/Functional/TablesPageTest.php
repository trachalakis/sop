<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Tables;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/** Requires a Vite build: cd frontend && npm run build */
final class TablesPageTest extends DatabaseTestCase
{
    public function test_renders_bo_skeleton_with_serialized_tables(): void
    {
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);

        $response = $this->container->get(Tables::class)((new ServerRequestFactory())->createServerRequest('GET', '/admin/tables'), new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('data-props="{&quot;tables&quot;:[', $html);
        $this->assertStringContainsString('class="bo-sidebar__link is-active" href="/admin/tables"', $html);
        $this->assertStringNotContainsString('bootstrap', $html);
    }
}
