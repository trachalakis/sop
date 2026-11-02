<?php

declare(strict_types=1);

namespace Tests\Functional;

use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;

/** Requires a Vite build: cd frontend && npm run build */
final class AdminShellRenderTest extends TestCase
{
    private Twig $twig;

    protected function setUp(): void
    {
        $this->twig = $GLOBALS['test_container']->get(Twig::class);
        $this->twig->offsetSet('siteName', 'Test Site');
        $this->twig->offsetSet('currentUser', null);
        $this->twig->offsetSet('menus', []);
    }

    public function test_bo_skeleton_mounts_app_with_props_and_assets(): void
    {
        $html = $this->twig->fetch('admin/bo_skeleton.twig', [
            'section' => 'tables',
            'pageTitle' => 'Τραπέζια',
            'activeNavLink' => 'tables',
            'props' => ['tables' => [['id' => 1, 'name' => 'A "1"']]],
        ]);

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('data-props="{&quot;tables&quot;', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/tables-[^"]+\.js"#', $html);
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/admin/dist/assets/shell-[^"]+\.css"#', $html);
        $this->assertStringContainsString('class="bo-sidebar__link is-active"', $html);
        $this->assertStringContainsString('<title>Τραπέζια | Test Site</title>', $html);
        $this->assertStringNotContainsString('bootstrap', $html);
    }

    /**
     * The specimen is `skeleton.twig` itself, the base every remaining legacy page extends (`predict.twig`, `scans.twig`,
     * `invoices.twig` and the rest), rendered bare. It used to be `print_jobs.twig`, and before that `printers.twig`; each
     * was replaced in place by a Vue page and deleted, and a test is the wrong reason to keep a dead file alive. The base
     * outlives any one page, so this should not have to move again until the last legacy page does.
     */
    public function test_legacy_skeleton_keeps_bootstrap_and_uses_shared_shell(): void
    {
        $html = $this->twig->fetch('admin/skeleton.twig', ['menus' => []]);

        $this->assertStringContainsString('bootstrap@5.3.3/dist/css/bootstrap.min.css', $html);
        $this->assertStringContainsString('class="bo-sidebar', $html);
        $this->assertStringContainsString('/assets/admin/css/dashboard.css', $html);
        $this->assertStringNotContainsString('admin-sidebar', $html);
    }
}
