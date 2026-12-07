<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Predict\ListData;
use Application\Actions\Admin\Predict;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Routing\RoutingResults;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/admin/predict` as a page: the Vue shell with the Forecast read payload as props (the legacy `predict.twig` is
 * gone).
 *
 * Requires a Vite build: cd frontend && npm run build
 */
final class PredictPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    /** @return array{0: string, 1: array} the HTML and its decoded props */
    private function render(array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/predict')->withQueryParams($query);
        $response = $this->container->get(Predict::class)($request, new Response());
        $this->assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m));

        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    /** `serverNow` is the wall clock at build time, so two builds may differ by a second there and nowhere else. */
    private static function withoutClock(array $payload): array
    {
        unset($payload['serverNow']);

        return $payload;
    }

    public function test_the_page_renders_the_skeleton_with_the_api_payload_as_props(): void
    {
        [$html, $props] = $this->render(['date' => '2025-07-12']);

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/predict-[^"]+\.js"#', $html);
        $this->assertStringContainsString('<title>Πρόβλεψη | ', $html);
        $this->assertMatchesRegularExpression('#<a class="bo-sidebar__link is-active is-sub" href="/admin/predict" aria-current="page">#', $html);

        $api = json_decode(json_encode($this->container->get(ListData::class)->payload('2025-07-12'), JSON_THROW_ON_ERROR), true);
        $this->assertSame(self::withoutClock($api), self::withoutClock($props));
        $this->assertSame('2025-07-12', $props['date']);
    }

    public function test_a_garbled_date_opens_today(): void
    {
        [, $props] = $this->render(['date' => 'garbage']);

        $this->assertSame($props['today'], $props['date']);
    }

    public function test_routes(): void
    {
        AppFactory::setContainer($GLOBALS['test_container']);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $GLOBALS['test_container']);
        $resolver = $app->getRouteResolver();

        foreach (['/admin/predict', '/admin/api/predict'] as $path) {
            $this->assertSame(RoutingResults::FOUND, $resolver->computeRoutingResults($path, 'GET')->getRouteStatus(), $path);
        }
    }
}
