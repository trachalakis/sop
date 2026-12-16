<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Settings\ListSettings;
use Application\Actions\Admin\Settings;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/admin/settings` as a page: the Vue shell with the settings API's own payload (the stored sections) as props.
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class SettingsPageTest extends DatabaseTestCase
{
    public function test_the_page_renders_the_skeleton_with_the_api_payload_as_props(): void
    {
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/settings');
        $response = $this->container->get(Settings::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m));
        $props = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        // Through JSON, as the props travel: a VAT rate of 13.0 is the number 13 on the page.
        $payload = json_decode(json_encode($this->container->get(ListSettings::class)->payload(), JSON_UNESCAPED_UNICODE), true);
        $this->assertEquals($payload, $props);
        $this->assertArrayHasKey('reservations', $props['sections']);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/settings-[^"]+\.js"#', $html);
        $this->assertStringContainsString('<title>Ρυθμίσεις | ', $html);
        $this->assertMatchesRegularExpression('#<a class="bo-sidebar__link is-active" href="/admin/settings" aria-current="page">#', $html);
    }
}
