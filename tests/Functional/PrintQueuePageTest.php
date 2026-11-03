<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\PrintQueue;
use Application\Settings\Settings;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintJobsRepository;
use Domain\Repositories\ScansRepository;
use Middleware\Globals;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/admin/print-jobs` as a page (spec 2026-11-02-print-queue-page 1.1): the Vue shell with the API's payload embedded,
 * and the sidebar badge that rides on every back-office page.
 *
 * Requires a Vite build: cd frontend && npm run build
 *
 * The install's own queue (37 failed, 1 pending) is the owner's data and is in every count this reads, so no assertion
 * names an absolute number: each is a difference from a baseline read before seeding, or is made over a repository
 * mock. Everything is seeded inside DatabaseTestCase's rolled-back transaction, printers as `label-<8 hex>`.
 */
final class PrintQueuePageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    private function job(PrintJobStatus $status, string $printer = 'label-x'): PrintJob
    {
        $job = new PrintJob();
        $job->setPrinter($printer);
        $job->setXml('<epos-print/>');
        $job->setCreatedAt(new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')));
        $job->setStatus($status);
        if ($status === PrintJobStatus::failed) {
            $job->markFailed(new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')));
        }
        if ($status === PrintJobStatus::cancelled) {
            $job->setStatus(PrintJobStatus::pending);
            $job->cancel('someone', new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')));
        }
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /** @return array{0: string, 1: array} the rendered HTML and the decoded props */
    private function render(): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/print-jobs');
        $response = $this->container->get(PrintQueue::class)($request, new Response());
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m), 'the page carries its props');

        return [$html, json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)];
    }

    /**
     * Runs `Globals` over a request on a fresh Twig and returns the template variables it left, so a test sees exactly what that one
     * request set and nothing an earlier test put on the shared instance.
     */
    private function globalsAfter(string $path, PrintJobsRepository $jobs): array
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/src/templates');
        $middleware = new Globals($this->container->get(Settings::class), $twig, $jobs, $this->createStub(ScansRepository::class));
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };
        $middleware->process((new ServerRequestFactory())->createServerRequest('GET', $path), $handler);

        // Slim's `Twig::offsetSet()` stores a default VARIABLE (merged into every render's context), not an environment global.
        return $twig->offsetExists('printQueueBadge') ? ['printQueueBadge' => $twig->offsetGet('printQueueBadge')] : [];
    }

    /** A repository that answers `badgeCounts()` and records whether it was asked. */
    private function repoAnswering(?array $counts, bool $expectCalled): PrintJobsRepository
    {
        $repo = $this->createMock(PrintJobsRepository::class);
        $repo->expects($expectCalled ? $this->once() : $this->never())
            ->method('badgeCounts')
            ->willReturn($counts ?? ['pending' => 0, 'failed' => 0]);

        return $repo;
    }

    // ---------------------------------------------------------------- the page

    public function test_the_page_renders_the_skeleton_with_the_pending_payload(): void
    {
        $pending = $this->job(PrintJobStatus::pending, 'label-' . bin2hex(random_bytes(4)));
        $failed = $this->job(PrintJobStatus::failed, 'label-' . bin2hex(random_bytes(4)));

        [$html, $props] = $this->render();

        $this->assertStringContainsString('id="bo-app"', $html);
        $this->assertStringContainsString('<title>Ουρά εκτύπωσης | Test Site</title>', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/print-queue-[^"]+\.js"#', $html);
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/admin/dist/assets/shell-[^"]+\.css"#', $html);

        // The payload is the endpoint's, at the default chip: pending is in it, failed is not.
        $this->assertSame(['jobs', 'counts', 'printers', 'serverNow'], array_keys($props));
        $ids = array_column($props['jobs'], 'id');
        $this->assertContains($pending->getId(), $ids);
        $this->assertNotContains($failed->getId(), $ids, 'the default chip is Pending');
        foreach ($props['jobs'] as $row) {
            $this->assertSame('pending', $row['status']);
        }
        $this->assertArrayHasKey('failed', $props['counts'], 'the chip bar shows every chip, whatever the list is');

        // The sidebar: renamed, and this is the active link.
        $this->assertMatchesRegularExpression(
            '#<a class="bo-sidebar__link is-active is-sub" href="/admin/print-jobs" aria-current="page">\s*<span>Ουρά εκτύπωσης</span>#u',
            $html
        );
        $this->assertStringNotContainsString('<span>Εκτυπώσεις</span>', $html, 'the old name is gone');
    }

    // ---------------------------------------------------------------- the badge, counted

    public function test_the_badge_counts_pending_plus_failed(): void
    {
        $repo = $this->em->getRepository(PrintJob::class);
        $before = $repo->badgeCounts();

        $this->job(PrintJobStatus::pending);
        $this->job(PrintJobStatus::pending);
        foreach (range(1, 3) as $_) {
            $this->job(PrintJobStatus::failed);
        }
        // Neither of these is a job that needs a person.
        foreach (range(1, 4) as $_) {
            $this->job(PrintJobStatus::cancelled);
        }
        foreach (range(1, 5) as $_) {
            $this->job(PrintJobStatus::completed);
        }
        $this->em->clear();

        $after = $repo->badgeCounts();
        $this->assertSame(['pending', 'failed'], array_keys($after), 'exactly the two counts the badge sums, whatever else the table holds');
        $this->assertSame($before['pending'] + 2, $after['pending']);
        $this->assertSame($before['failed'] + 3, $after['failed']);

        // And what the shell is handed is their sum, with no cancelled or completed in it. A real repository this time.
        $globals = $this->globalsAfter('/admin/print-jobs', $repo);
        $this->assertSame(
            ['count' => $after['pending'] + $after['failed'], 'hasFailed' => true],
            $globals['printQueueBadge']
        );
        $this->assertSame($before['pending'] + $before['failed'] + 5, $globals['printQueueBadge']['count']);
    }

    public function test_the_badge_is_red_only_when_something_failed(): void
    {
        $waiting = $this->globalsAfter('/admin/print-jobs', $this->repoAnswering(['pending' => 3, 'failed' => 0], true));
        $this->assertSame(['count' => 3, 'hasFailed' => false], $waiting['printQueueBadge']);

        $broken = $this->globalsAfter('/admin/print-jobs', $this->repoAnswering(['pending' => 0, 'failed' => 2], true));
        $this->assertSame(['count' => 2, 'hasFailed' => true], $broken['printQueueBadge']);
    }

    public function test_an_empty_queue_has_no_badge(): void
    {
        $globals = $this->globalsAfter('/admin/print-jobs', $this->repoAnswering(['pending' => 0, 'failed' => 0], true));

        $this->assertArrayHasKey('printQueueBadge', $globals);
        $this->assertNull($globals['printQueueBadge']);
    }

    // ---------------------------------------------------------------- the badge, guarded

    /**
     * The count is for the sidebar and nothing else renders a sidebar. The mock fails the test if `badgeCounts()` is
     * called at all, and the global must be left unset, so a guard that computed it and discarded the answer is caught
     * too.
     *
     * @return array<string, array{0: string}>
     */
    public static function pathsThatRenderNoSidebar(): array
    {
        return [
            'the print queue API poll' => ['/admin/api/print-jobs'],
            'a write on it' => ['/admin/api/print-jobs/12/retry'],
            'the API root' => ['/admin/api'],
            'another section\'s API' => ['/admin/api/printers'],
            'GraphQL, polled by the waiter apps' => ['/admin/graph-ql'],
            'the SDP device poll' => ['/printers/sdp'],
            'the device status post' => ['/printers/status'],
            'the waiter app' => ['/orders-app/tables'],
            'a path that only starts with admin' => ['/administrator'],
            'the login page' => ['/login'],
        ];
    }

    #[DataProvider('pathsThatRenderNoSidebar')]
    public function test_the_badge_is_never_counted_off_the_back_office_pages(string $path): void
    {
        $globals = $this->globalsAfter($path, $this->repoAnswering(null, false));

        $this->assertArrayNotHasKey('printQueueBadge', $globals);
        $this->assertFalse(Globals::rendersTheShell($path));
    }

    /** @return array<string, array{0: string}> */
    public static function pathsThatRenderTheSidebar(): array
    {
        return [
            'the page itself' => ['/admin/print-jobs'],
            'the front door' => ['/admin/'],
            'the bare prefix' => ['/admin'],
            'a section with a query-free path' => ['/admin/printers'],
            'a legacy page' => ['/admin/predict'],
        ];
    }

    /** The guard's other side: a guard that refused everything would pass every test above. */
    #[DataProvider('pathsThatRenderTheSidebar')]
    public function test_the_badge_is_counted_on_the_back_office_pages(string $path): void
    {
        $globals = $this->globalsAfter($path, $this->repoAnswering(['pending' => 1, 'failed' => 0], true));

        $this->assertSame(['count' => 1, 'hasFailed' => false], $globals['printQueueBadge']);
    }

    /** The middleware is built by the container in production, so its new constructor argument must be resolvable there. */
    public function test_the_middleware_is_built_by_the_container(): void
    {
        $this->assertInstanceOf(Globals::class, $this->container->get(Globals::class));
    }

    // ---------------------------------------------------------------- the badge, drawn

    public function test_the_shell_draws_the_badge_where_it_draws_the_link(): void
    {
        $twig = $this->container->get(Twig::class);

        $red = $twig->fetch('admin/partials/bo_shell.twig', ['activeNavLink' => 'x', 'printQueueBadge' => ['count' => 38, 'hasFailed' => true]]);
        $this->assertStringContainsString('<span class="bo-sidebar__badge is-alert">38</span>', $red);
        $this->assertSame(1, substr_count($red, 'bo-sidebar__badge'), 'one badge, on one link');
        // Inside the print queue link, after its label.
        $this->assertMatchesRegularExpression('#href="/admin/print-jobs"[^>]*>\s*<span>Ουρά εκτύπωσης</span>\s*<span class="bo-sidebar__badge is-alert">38</span>#u', $red);

        $dark = $twig->fetch('admin/partials/bo_shell.twig', ['activeNavLink' => 'x', 'printQueueBadge' => ['count' => 1, 'hasFailed' => false]]);
        $this->assertStringContainsString('<span class="bo-sidebar__badge">1</span>', $dark);
        $this->assertStringNotContainsString('is-alert', $dark);

        foreach ([['activeNavLink' => 'x', 'printQueueBadge' => null], ['activeNavLink' => 'x']] as $context) {
            $none = $twig->fetch('admin/partials/bo_shell.twig', $context);
            $this->assertStringNotContainsString('bo-sidebar__badge"', $none);
            $this->assertStringNotContainsString('bo-sidebar__badge ', $none);
        }
    }
}
