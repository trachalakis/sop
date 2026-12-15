<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Staff\ListStaff;
use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use Application\Actions\Admin\Staff;
use Domain\Entities\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/** Requires a Vite build: cd frontend && npm run build */
final class StaffPageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    private function support(?int $sessionUserId = null): StaffApiSupport
    {
        return new StaffApiSupport(
            $this->container->get(\Domain\Repositories\UsersRepository::class),
            $this->container->get(\Domain\Repositories\RolesRepository::class),
            $this->container->get(\Domain\Repositories\UserPermissionsRepository::class),
            $this->container->get(\Domain\Repositories\ScansRepository::class),
            $this->em,
            fn() => $sessionUserId
        );
    }

    /** @return array{0: string, 1: array} the rendered HTML and the decoded props */
    private function render(array $query = [], ?int $sessionUserId = null): array
    {
        $support = $this->support($sessionUserId);
        $action = new Staff($this->container->get(Twig::class), new ListStaff($support), $support);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/staff')->withQueryParams($query);
        $response = $action($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');

        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    private function person(string $name): int
    {
        return StaffEntitiesTest::makeUser($this->em, $name, 'page-' . bin2hex(random_bytes(4)) . '@example.test')->getId();
    }

    public function test_renders_the_vue_shell_with_the_api_payload(): void
    {
        [$html, $props] = $this->render();

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('<title>Προσωπικό | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#assets/sections/staff-[^"]+\.js#', $html);
        $this->assertSame(['data', 'selected', 'currentUserId', 'reservedRoles', 'canManageManagers'], array_keys($props));
        $this->assertFalse($props['canManageManagers'], 'nobody is signed in here, so nobody is the owner');
        $this->assertSame(['people', 'roles', 'permissions', 'summary'], array_keys($props['data']));
        $this->assertNull($props['selected']);
        $this->assertNull($props['currentUserId']);
    }

    public function test_the_payload_is_the_list_endpoints_own(): void
    {
        $id = $this->person('Page Payload Person');
        [, $props] = $this->render();

        $this->assertContains($id, array_column($props['data']['people'], 'id'));
    }

    public function test_person_query_selects_that_person(): void
    {
        $id = $this->person('Page Selected Person');

        [, $props] = $this->render(['person' => (string) $id]);

        $this->assertSame($id, $props['selected']);
    }

    #[DataProvider('unusableIds')]
    public function test_an_id_that_names_nobody_selects_nobody(string $value): void
    {
        $this->person('Page Bystander');

        [, $props] = $this->render(['person' => $value]);

        $this->assertNull($props['selected']);
    }

    public static function unusableIds(): array
    {
        return [
            'past int4, so not an id at all' => ['3000000000'],
            'not a number' => ['abc'],
            'zero' => ['0'],
            'negative' => ['-4'],
            'in range, but nobody has it' => ['2147483647'],
            'empty' => [''],
        ];
    }

    /**
     * The one case that needs RouteId: a value a bare (int) cast turns into a real person's id. Built from a fixture, so it
     * cannot be a provider row. `abc` or `3000000000` are absent from the payload and fail the membership check without
     * RouteId's help; these two are present once cast.
     */
    public function test_a_value_that_only_casts_to_a_real_id_selects_nobody(): void
    {
        $id = $this->person('Page Cast Target');

        foreach ([$id . 'abc', $id . '.5', ' ' . $id, $id . ' '] as $value) {
            [, $props] = $this->render(['person' => $value]);
            $this->assertNull($props['selected'], "'$value' must not select person $id");
        }
        // The same person is selected by the clean id, so the nulls above are the guard working and not an empty payload.
        [, $props] = $this->render(['person' => (string) $id]);
        $this->assertSame($id, $props['selected']);
    }

    public function test_the_signed_in_user_is_passed_as_current_user_id(): void
    {
        $id = $this->person('Page Self');

        [, $props] = $this->render([], $id);

        $this->assertSame($id, $props['currentUserId']);
    }

    public function test_reserved_roles_are_the_entitys_own_list(): void
    {
        [, $props] = $this->render();

        $this->assertSame(Role::RESERVED_NAMES, $props['reservedRoles']);
    }

    public function test_the_page_is_routed_under_the_admin_group(): void
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $this->container);
        $routes = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $routes[] = $method . ' ' . $route->getPattern();
            }
        }

        $this->assertContains('GET /admin/staff', $routes);
    }

    public function test_the_container_builds_the_action(): void
    {
        $this->assertInstanceOf(Staff::class, $this->container->get(Staff::class));
    }
}
