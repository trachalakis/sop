<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Settings;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/admin/settings` as a page: the Vue shell and nothing else — the screen is layout only, with no props and no API.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class SettingsPageTest extends DatabaseTestCase
{
    public function test_the_page_renders_the_skeleton_with_empty_props_and_its_sidebar_link(): void
    {
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/settings');
        $response = $this->container->get(Settings::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="bo-app" data-props="{}"', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/settings-[^"]+\.js"#', $html);
        $this->assertStringContainsString('<title>Ρυθμίσεις | ', $html);
        $this->assertMatchesRegularExpression('#<a class="bo-sidebar__link is-active" href="/admin/settings" aria-current="page">#', $html);
    }
}
