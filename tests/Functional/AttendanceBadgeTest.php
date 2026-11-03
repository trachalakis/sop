<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Settings\Settings;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\Scan;
use Domain\Entities\User;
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
 * The "Who's working" sidebar badge: the count of people on shift now, riding on the same sidebar-page guard as the
 * print-queue badge. The count query runs against the database inside DatabaseTestCase's rolled-back transaction, on
 * 2019 days so the install's own scans never enter it; the middleware is exercised over a repository mock.
 */
final class AttendanceBadgeTest extends DatabaseTestCase
{
    private const NOW = '2019-03-14 12:00:41';

    private function at(string $when): DateTime
    {
        return new DateTime($when, HoursSupport::zone());
    }

    private function user(): User
    {
        $user = new User(true, 'ab-' . bin2hex(random_bytes(4)) . '@example.test', '1234', 'Badge Test', 10.0, []);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function scan(User $user, string $in, ?string $out): void
    {
        $this->em->persist(new Scan(10.0, $this->at($in), $out === null ? null : $this->at($out), $user));
        $this->em->flush();
    }

    private function repo(): ScansRepository
    {
        return $this->em->getRepository(Scan::class);
    }

    private function now(string $when = self::NOW): DateTimeImmutable
    {
        return new DateTimeImmutable($when, HoursSupport::zone());
    }

    // ---------------------------------------------------------------- the query

    public function test_it_counts_open_scans_checked_in_on_the_athens_day_of_now(): void
    {
        $this->assertSame(0, $this->repo()->countOnShiftNow($this->now()));

        $a = $this->user();
        $b = $this->user();
        $this->scan($a, '2019-03-14 09:00', null);
        $this->scan($b, '2019-03-14 11:30', null);

        $this->assertSame(2, $this->repo()->countOnShiftNow($this->now()));
    }

    public function test_closed_forgotten_and_other_day_scans_do_not_count(): void
    {
        $user = $this->user();
        $this->scan($user, '2019-03-14 09:00', '2019-03-14 10:00');   // closed today
        $this->scan($user, '2019-03-13 18:00', null);                 // forgotten: open from yesterday
        $this->scan($user, '2019-03-15 09:00', null);                 // tomorrow's day
        $this->scan($user, '2019-03-14 09:00', null);                 // the one running

        $this->assertSame(1, $this->repo()->countOnShiftNow($this->now()));
    }

    public function test_the_day_is_the_athens_day_whatever_zone_now_is_expressed_in(): void
    {
        $this->scan($this->user(), '2019-03-14 00:30', null);   // 22:30 UTC on the 13th

        // 00:45 Athens on the 14th, handed over as UTC (22:45 on the 13th): still the Athens 14th.
        $utc = new DateTimeImmutable('2019-03-13 22:45:00', new \DateTimeZone('UTC'));
        $this->assertSame(1, $this->repo()->countOnShiftNow($utc));
        // 23:30 Athens on the 13th is the previous day.
        $this->assertSame(0, $this->repo()->countOnShiftNow($this->now('2019-03-13 23:30:00')));
    }

    // ---------------------------------------------------------------- the middleware

    /** @return array<string, mixed> the template variables `Globals` left after one request */
    private function globalsAfter(string $path, ScansRepository $scans): array
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/src/templates');
        $jobs = $this->createStub(PrintJobsRepository::class);
        $jobs->method('badgeCounts')->willReturn(['pending' => 0, 'failed' => 0]);
        $middleware = new Globals($this->container->get(Settings::class), $twig, $jobs, $scans);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };
        $middleware->process((new ServerRequestFactory())->createServerRequest('GET', $path), $handler);

        return $twig->offsetExists('attendanceBadge') ? ['attendanceBadge' => $twig->offsetGet('attendanceBadge')] : [];
    }

    private function scansAnswering(int $count, bool $expectCalled): ScansRepository
    {
        $repo = $this->createMock(ScansRepository::class);
        $repo->expects($expectCalled ? $this->once() : $this->never())
            ->method('countOnShiftNow')
            ->willReturn($count);

        return $repo;
    }

    public function test_the_badge_is_the_count_without_an_alert_flag(): void
    {
        $globals = $this->globalsAfter('/admin/attendance', $this->scansAnswering(3, true));

        $this->assertSame(['count' => 3], $globals['attendanceBadge']);
    }

    public function test_nobody_on_shift_means_no_badge(): void
    {
        $globals = $this->globalsAfter('/admin/attendance', $this->scansAnswering(0, true));

        $this->assertArrayHasKey('attendanceBadge', $globals);
        $this->assertNull($globals['attendanceBadge']);
    }

    public function test_it_is_asked_for_athens_now(): void
    {
        $repo = $this->createMock(ScansRepository::class);
        $repo->expects($this->once())->method('countOnShiftNow')
            ->with($this->callback(static fn($now) => $now instanceof \DateTimeInterface
                && abs($now->getTimestamp() - time()) < 5
                && $now->getTimezone()->getName() === 'Europe/Athens'))
            ->willReturn(1);

        $this->globalsAfter('/admin/attendance', $repo);
    }

    /** @return array<string, array{0: string}> */
    public static function pathsThatRenderNoSidebar(): array
    {
        return [
            'the attendance API poll' => ['/admin/api/attendance'],
            'another section\'s API' => ['/admin/api/printers'],
            'the API root' => ['/admin/api'],
            'GraphQL' => ['/admin/graph-ql'],
            'the SDP device poll' => ['/printers/sdp'],
            'the device status post' => ['/printers/status'],
            'the waiter app' => ['/orders-app/tables'],
            'the employee app' => ['/users-app/hours'],
            'a path that only starts with admin' => ['/administrator'],
        ];
    }

    #[DataProvider('pathsThatRenderNoSidebar')]
    public function test_the_count_is_not_queried_where_no_sidebar_renders(string $path): void
    {
        $globals = $this->globalsAfter($path, $this->scansAnswering(5, false));

        $this->assertArrayNotHasKey('attendanceBadge', $globals);
    }

    /** @return array<string, array{0: string}> */
    public static function pathsThatRenderTheSidebar(): array
    {
        return [
            'the page itself' => ['/admin/attendance'],
            'the front door' => ['/admin/'],
            'a legacy page' => ['/admin/predict'],
        ];
    }

    #[DataProvider('pathsThatRenderTheSidebar')]
    public function test_the_count_is_taken_on_the_back_office_pages(string $path): void
    {
        $globals = $this->globalsAfter($path, $this->scansAnswering(2, true));

        $this->assertSame(['count' => 2], $globals['attendanceBadge']);
    }

    // ---------------------------------------------------------------- drawn

    public function test_the_shell_draws_a_green_badge_on_the_attendance_link_only(): void
    {
        $twig = $this->container->get(Twig::class);

        $html = $twig->fetch('admin/partials/bo_shell.twig', ['activeNavLink' => 'x', 'attendanceBadge' => ['count' => 4]]);

        $this->assertMatchesRegularExpression('#href="/admin/attendance"[^>]*>\s*<svg.*?</svg><span>Ποιος δουλεύει</span>\s*<span class="bo-sidebar__badge">4</span>#us', $html);
        $this->assertSame(1, substr_count($html, 'bo-sidebar__badge'), 'one badge, on one link');
        $this->assertStringNotContainsString('is-alert', $html);

        foreach ([['activeNavLink' => 'x', 'attendanceBadge' => null], ['activeNavLink' => 'x']] as $context) {
            $none = $twig->fetch('admin/partials/bo_shell.twig', $context);
            $this->assertStringNotContainsString('bo-sidebar__badge', $none);
        }
    }

    public function test_the_middleware_is_built_by_the_container(): void
    {
        $this->assertInstanceOf(Globals::class, $this->container->get(Globals::class));
    }
}
