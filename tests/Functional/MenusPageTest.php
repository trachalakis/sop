<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Menus;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/** Requires a Vite build: cd frontend && npm run build */
final class MenusPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    private function render(array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/menus')->withQueryParams($query);
        $response = $this->container->get(Menus::class)($request, new Response());
        $html = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        preg_match('/data-props="([^"]*)"/', $html, $m);
        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    public function test_renders_list_and_selected_menu_with_fallbacks(): void
    {
        $a = MenuEntitiesTest::makeMenu($this->em, 'A ' . bin2hex(random_bytes(3)));
        $b = MenuEntitiesTest::makeMenu($this->em, 'B ' . bin2hex(random_bytes(3)));
        MenuEntitiesTest::makeItem($this->em, MenuEntitiesTest::makeSection($this->em, $b, 'S'), 'X');
        $this->em->flush();

        [$html, $props] = $this->render(['menu' => (string) $b->getId()]);
        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('<title>Μενού | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#assets/sections/menus-[^"]+\.js#', $html);
        $this->assertSame(['list', 'menu', 'printUrl'], array_keys($props));
        $this->assertSame(['menus', 'languages', 'printers', 'defaultLanguageId'], array_keys($props['list']));
        $this->assertSame($this->defaultLanguageId(), $props['list']['defaultLanguageId']);
        $this->assertSame($b->getId(), $props['menu']['id']);
        $this->assertCount(1, $props['menu']['items']);
        $this->assertSame('/admin/menu/print?menu={id}&template=menu&lang=el', $props['printUrl']);
        $mine = array_values(array_filter($props['list']['menus'], fn($m) => $m['id'] === $b->getId()))[0];
        $this->assertSame(1, $mine['itemCount']);

        [, $fallback] = $this->render(['menu' => '999999']);
        $this->assertNotNull($fallback['menu'], 'unknown id falls back to the first active menu');
        $this->assertTrue($fallback['menu']['isActive']);
    }
}
