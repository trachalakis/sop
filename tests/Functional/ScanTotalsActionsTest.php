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
        // A date before the earliest live check-in (2021) and in the past, so the page holds exactly these scans and a check-out is never "in the future".
        $user = StaffEntitiesTest::makeUser($this->em, 'Day Total', $this->email());
        $this->scan($user, '2015-03-10 08:00:00', '2015-03-12 07:48:00'); // 47 h 48
        $this->scan($user, '2015-03-10 09:00:00', '2015-03-10 10:30:00'); // 1 h 30

        $html = $this->get(Scans::class, '/admin/scans', ['date' => '2015-03-10']);

        // 2868 + 90 = 2958 min = 49 h 18 min; the old h/i arithmetic printed 25h:18m.
        $this->assertStringContainsString('49h:18m:0s', $html);
        $this->assertStringNotContainsString('25h:18m', $html);
        // 47.8 h + 1.5 h at the user's 10.0 rate = 493.0; the salary column already counted the span.
        $this->assertStringContainsString('<td>493</td>', $html);
    }

    public function test_the_admin_user_page_total_counts_the_days(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Month Total', $this->email());
        $this->scan($user, '2015-03-10 08:00:00', '2015-03-12 07:48:00'); // 47 h 48
        $this->scan($user, '2015-03-15 09:00:00', '2015-03-15 10:30:00'); // 1 h 30

        $html = $this->get(UserScans::class, '/admin/scans/user', ['id' => (string) $user->getId(), 'date' => '2015-03-10']);

        $this->assertStringContainsString('49h:18m:0s', $html);
        $this->assertStringNotContainsString('25h:18m', $html);
    }

    public function test_the_admin_user_page_survives_an_open_scan(): void
    {
        // An open shift used to 500 here: getInterval() is null and was dereferenced.
        $user = StaffEntitiesTest::makeUser($this->em, 'Open Shift', $this->email());
        $this->scan($user, '2015-03-10 08:00:00', '2015-03-10 10:00:00'); // 2 h
        $this->scan($user, '2015-03-11 08:00:00', null);

        // Reading ->h off the null interval is a PHP warning, which PHPUnit only reports; make it fail the test the
        // way an error handler turns it into a 500 in production.
        set_error_handler(static function (int $no, string $message): never {
            throw new \ErrorException($message, 0, $no);
        });
        try {
            $html = $this->get(UserScans::class, '/admin/scans/user', ['id' => (string) $user->getId(), 'date' => '2015-03-10']);
        } finally {
            restore_error_handler();
        }

        $this->assertStringContainsString('2h:0m:0s', $html);
    }

    private function athens(string $when): DateTime
    {
        return new DateTime($when, new \DateTimeZone('Europe/Athens'));
    }

    /**
     * A scan whose instants are ATHENS instants, whatever PHP's default zone is. `StaffEntitiesTest::makeScan()`
     * spells them in the default zone: the database stores the same digits as Athens time (the session zone is
     * pinned), but the entity the page then reads back from the identity map keeps the default-zone DateTime, so a
     * UTC-default PHP counts every duration it measures against an Athens `now` two hours out.
     */
    private function scan(\Domain\Entities\User $user, string $checkIn, ?string $checkOut): \Domain\Entities\Scan
    {
        $scan = new \Domain\Entities\Scan(
            $user->getHourlyRate() ?? 0.0,
            $this->athens($checkIn),
            $checkOut === null ? null : $this->athens($checkOut),
            $user
        );
        $this->em->persist($scan);
        $this->em->flush();

        return $scan;
    }

    /**
     * The employee homepage with a fixed clock. Its window is today's midnight, or yesterday's until 04:59, so an
     * employee whose shift crosses 24 h is only visible before 05:00 - which is why the clock has to be injectable.
     */
    private function homepage(\Domain\Entities\User $user, string $now): string
    {
        $_SESSION['user'] = $user;
        $clock = fn() => $this->athens($now);
        $action = new Homepage(
            $this->container->get(\Domain\Repositories\OrdersRepository::class),
            $this->container->get(\Domain\Repositories\ScansRepository::class),
            $this->container->get(Twig::class),
            $clock
        );
        $response = $action((new ServerRequestFactory())->createServerRequest('GET', '/users-app'), new Response());
        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    public function test_the_employee_homepage_total_counts_the_days(): void
    {
        // Now is 04:00, so the window is yesterday 00:00 -> today 00:00. 00:30 -> 03:30 next day is 27 h, which the
        // old h/i arithmetic printed as 3h 0m.
        $user = StaffEntitiesTest::makeUser($this->em, 'Home Total', $this->email());
        $this->scan($user, '2015-03-11 00:30:00', '2015-03-12 03:30:00');

        $html = $this->homepage($user, '2015-03-12 04:00:00');

        $this->assertMatchesRegularExpression('/27h\s+0m/', $html);
    }

    public function test_the_employee_homepage_renders_for_a_user_with_two_open_scans(): void
    {
        // Two open scans is the state the toggle refuses as `two_open`; it can still exist in rows, and the front door
        // must not 500 on it (the retired clock threw "Scan table is corrupt" there, and nothing reads its answer).
        $user = StaffEntitiesTest::makeUser($this->em, 'Home Two Open', $this->email());
        $this->scan($user, '2015-03-12 01:00:00', null);
        $this->scan($user, '2015-03-12 02:00:00', null);

        $html = $this->homepage($user, '2015-03-12 04:00:00');

        $this->assertStringContainsString('/users-app/hours', $html);
    }

    public function test_the_employee_homepage_counts_an_open_shift_up_to_now_past_24_hours(): void
    {
        // Open since yesterday 00:30, now 04:00: 27 h 30 min of running time. The old `(now)->diff(checkIn)` h/i said 3h 30m.
        $user = StaffEntitiesTest::makeUser($this->em, 'Home Open Long', $this->email());
        $this->scan($user, '2015-03-11 00:30:00', null);

        $html = $this->homepage($user, '2015-03-12 04:00:00');

        $this->assertMatchesRegularExpression('/27h\s+30m/', $html);
        $this->assertDoesNotMatchRegularExpression('/\b3h\s+30m/', $html);
    }

    public function test_the_employee_homepage_counts_a_short_open_shift_in_the_daytime_window(): void
    {
        // Now 12:00: the window is today. The check-in is built from that rule (today's midnight + 10 h), never from "now minus a bit".
        $user = StaffEntitiesTest::makeUser($this->em, 'Home Open Short', $this->email());
        $this->scan($user, '2015-03-12 10:00:00', null);

        $html = $this->homepage($user, '2015-03-12 12:00:00');

        $this->assertMatchesRegularExpression('/2h\s+0m/', $html);
    }

    public function test_the_employee_homepage_ignores_a_check_out_in_the_future(): void
    {
        // Now is 04:00, so the window is yesterday 00:00 -> today 00:00. Checked in at 23:00 yesterday (inside it),
        // "checked out" at 09:00 - five hours after the clock, though long before the real now. Counts nothing.
        $user = StaffEntitiesTest::makeUser($this->em, 'Home Future', $this->email());
        $this->scan($user, '2015-03-11 23:00:00', '2015-03-12 09:00:00');

        $html = $this->homepage($user, '2015-03-12 04:00:00');

        $this->assertMatchesRegularExpression('/\b0h\s+0m/', $html);
    }

    public function test_the_container_still_builds_the_homepage_with_the_real_clock(): void
    {
        // The optional Closure clock must not trip autowiring: production resolves the action with no clock at all.
        $this->assertInstanceOf(Homepage::class, $this->container->make(Homepage::class));
    }
}
