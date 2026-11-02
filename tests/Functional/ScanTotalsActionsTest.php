<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Scans;
use Application\Actions\Admin\UserScans;
use Application\Actions\UsersApp\Homepage;
use DateTime;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * The hours totals the legacy scan screens print must follow the entity (spec 2026-11-03 §0): a shift of 47 h 48 min
 * adds 47 h 48 min, not the 23 h 48 min its h/i interval components say. Driven through the real actions and their
 * real templates; the figure is read off the rendered page.
 */
final class ScanTotalsActionsTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
    }

    private function email(): string
    {
        return 'scan-totals-' . bin2hex(random_bytes(4)) . '@example.test';
    }

    private function get(string $class, string $path, array $query = []): string
    {
        $request  = (new ServerRequestFactory())->createServerRequest('GET', $path)->withQueryParams($query);
        $response = $this->container->get($class)($request, new Response());
        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    public function test_the_admin_day_page_total_counts_the_days(): void
    {
        // A date with no live rows, so the page holds exactly these scans.
        $user = StaffEntitiesTest::makeUser($this->em, 'Day Total', $this->email());
        StaffEntitiesTest::makeScan($this->em, $user, '2031-03-10 08:00:00', '2031-03-12 07:48:00'); // 47 h 48
        StaffEntitiesTest::makeScan($this->em, $user, '2031-03-10 09:00:00', '2031-03-10 10:30:00'); // 1 h 30

        $html = $this->get(Scans::class, '/admin/scans', ['date' => '2031-03-10']);

        // 2868 + 90 = 2958 min = 49 h 18 min; the old h/i arithmetic printed 25h:18m.
        $this->assertStringContainsString('49h:18m:0s', $html);
        $this->assertStringNotContainsString('25h:18m', $html);
        // 47.8 h + 1.5 h at the user's 10.0 rate = 493.0; the salary column already counted the span.
        $this->assertStringContainsString('<td>493</td>', $html);
    }

    public function test_the_admin_user_page_total_counts_the_days(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Month Total', $this->email());
        StaffEntitiesTest::makeScan($this->em, $user, '2031-03-10 08:00:00', '2031-03-12 07:48:00'); // 47 h 48
        StaffEntitiesTest::makeScan($this->em, $user, '2031-03-15 09:00:00', '2031-03-15 10:30:00'); // 1 h 30

        $html = $this->get(UserScans::class, '/admin/scans/user', ['id' => (string) $user->getId(), 'date' => '2031-03-10']);

        $this->assertStringContainsString('49h:18m:0s', $html);
        $this->assertStringNotContainsString('25h:18m', $html);
    }

    public function test_the_admin_user_page_survives_an_open_scan(): void
    {
        // An open shift used to 500 here: getInterval() is null and was dereferenced.
        $user = StaffEntitiesTest::makeUser($this->em, 'Open Shift', $this->email());
        StaffEntitiesTest::makeScan($this->em, $user, '2031-03-10 08:00:00', '2031-03-10 10:00:00'); // 2 h
        StaffEntitiesTest::makeScan($this->em, $user, '2031-03-11 08:00:00', null);

        // Reading ->h off the null interval is a PHP warning, which PHPUnit only reports; make it fail the test the
        // way an error handler turns it into a 500 in production.
        set_error_handler(static function (int $no, string $message): never {
            throw new \ErrorException($message, 0, $no);
        });
        try {
            $html = $this->get(UserScans::class, '/admin/scans/user', ['id' => (string) $user->getId(), 'date' => '2031-03-10']);
        } finally {
            restore_error_handler();
        }

        $this->assertStringContainsString('2h:0m:0s', $html);
    }

    /** The window UsersApp\Homepage reads: today's midnight, or yesterday until 04:59. */
    private function homepageWindowStart(): DateTime
    {
        $start = (new DateTime())->modify('today midnight');
        if ((new DateTime())->format('G') <= 4) {
            $start = new DateTime('yesterday');
        }

        return $start;
    }

    private function homepage(\Domain\Entities\User $user): string
    {
        $_SESSION['user'] = $user;

        return $this->get(Homepage::class, '/users-app');
    }

    public function test_the_employee_homepage_total_counts_the_days(): void
    {
        $user  = StaffEntitiesTest::makeUser($this->em, 'Home Total', $this->email());
        $start = $this->homepageWindowStart()->modify('+1 hour');
        $out   = (clone $start)->modify('+47 hours 48 minutes');
        StaffEntitiesTest::makeScan($this->em, $user, $start->format('Y-m-d H:i:s'), $out->format('Y-m-d H:i:s'));

        $html = $this->homepage($user);

        // The old arithmetic printed 23h 48m.
        $this->assertMatchesRegularExpression('/47h\s+48m/', $html);
    }

    public function test_the_employee_homepage_counts_an_open_shift_up_to_now(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Home Open', $this->email());
        $in   = (new DateTime())->modify('-2 hours');
        StaffEntitiesTest::makeScan($this->em, $user, $in->format('Y-m-d H:i:s'), null);

        $html = $this->homepage($user);

        $this->assertMatchesRegularExpression('/(1h\s+59m|2h\s+0m|2h\s+1m)/', $html);
    }
}
