<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Reservations;

use Application\Actions\Admin\Api\Reservations\DeleteReservation;
use Application\Actions\Admin\Api\Reservations\ListData;
use Application\Actions\Admin\Reservations;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\Reservation;
use Slim\Views\Twig;
use Tests\Support\ApiTestCase;

/**
 * The back-office Reservations page: `GET /admin/api/reservations` (today's trading day as a list) and
 * `DELETE /admin/api/reservations/{id}` (a hard delete). Dates are in May 2037, where no live booking is.
 */
final class AdminReservationsApiTest extends ApiTestCase
{
    private const NOW = '2037-05-05 12:00:00';

    private function book(string $name, string $when, array $tables = [], string $status = 'pending'): int
    {
        $r = new Reservation();
        $r->setName($name);
        $r->setAdults(3);
        $r->setMinors(1);
        $r->setCreatedAt(new DateTime('2037-01-01 10:00:00'));
        $r->setDateTime(new DateTime('2037-01-02 20:00:00'));
        $r->setEmailAddress('guest@example.com');
        $r->setComments('note');
        $r->setIsTableLocked(false);
        $r->setStatus($status);
        $r->setTables($tables);
        $r->setTelephoneNumber('6900000001');
        $r->setCustomerRequests('window');
        $this->em->persist($r);
        $this->em->flush();
        $id = $r->getId();
        $this->em->getConnection()->executeStatement(
            "UPDATE reservations SET date_time = CAST(:t AS timestamptz), created_at = CAST('2037-01-01 10:00:00 Europe/Athens' AS timestamptz) WHERE id = :id",
            ['t' => $when . ' Europe/Athens', 'id' => $id]
        );
        $this->em->clear();

        return $id;
    }

    private function payload(?string $date = null, string $now = self::NOW): array
    {
        return $this->container->get(ListData::class)->payload($date, new DateTimeImmutable($now, HoursSupport::zone()));
    }

    private function request(string $class, string $method, string $path, array $query, array $args = []): \Psr\Http\Message\ResponseInterface
    {
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($method, $path)->withQueryParams($query);

        return $this->container->get($class)($request, new \Slim\Psr7\Response(), $args);
    }

    public function test_another_day_is_listed_when_asked_for_and_today_stays_today(): void
    {
        $this->book('Today', '2037-05-05 20:30:00');
        $future = $this->book('Future', '2037-06-10 21:00:00');
        $past = $this->book('Past', '2037-04-01 13:00:00');

        $payload = $this->payload('2037-06-10');
        $this->assertSame('2037-06-10', $payload['date']);
        $this->assertSame('2037-05-05', $payload['today']);
        $this->assertSame([$future], array_column($payload['reservations'], 'id'));
        $this->assertSame([$past], array_column($this->payload('2037-04-01')['reservations'], 'id'));
    }

    public function test_a_garbled_date_opens_today(): void
    {
        foreach (['abc', '2037-02-31', '2037-5-5', ''] as $bad) {
            $this->assertSame('2037-05-05', $this->payload($bad)['date'], $bad);
        }
        // Before 05:00 "today" is still the night before.
        $this->assertSame('2037-05-04', $this->payload(null, '2037-05-05 03:00:00')['today']);
    }

    public function test_the_endpoints_follow_the_date_in_the_query(): void
    {
        $id = $this->book('Future', '2037-06-10 21:00:00');
        $keep = $this->book('Future too', '2037-06-10 22:00:00');

        $list = $this->json($this->request(ListData::class, 'GET', '/admin/api/reservations', ['date' => '2037-06-10']));
        $this->assertSame([$id, $keep], array_column($list['reservations'], 'id'));

        $after = $this->json($this->request(DeleteReservation::class, 'DELETE', '/admin/api/reservations/' . $id, ['date' => '2037-06-10'], ['id' => (string) $id]));
        $this->assertSame('2037-06-10', $after['date']);
        $this->assertSame([$keep], array_column($after['reservations'], 'id'));

        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);
        $html = (string) $this->request(Reservations::class, 'GET', '/admin/reservations', ['date' => '2037-06-10'])->getBody();
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m));
        $this->assertSame('2037-06-10', json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true)['date']);
    }

    public function test_the_list_is_the_trading_day_earliest_first(): void
    {
        $late = $this->book('Late', '2037-05-06 00:30:00', [], 'cancelled');
        $evening = $this->book('Evening', '2037-05-05 20:30:00', ['12', '13']);
        $this->book('Yesterday night', '2037-05-05 01:00:00');
        $this->book('Tomorrow', '2037-05-06 20:00:00');

        $payload = $this->payload();

        $this->assertSame('2037-05-05', $payload['date']);
        $this->assertSame([$evening, $late], array_column($payload['reservations'], 'id'));
        $this->assertSame([
            'id' => $evening, 'time' => '20:30', 'nextDay' => false, 'name' => 'Evening', 'telephone' => '6900000001',
            'adults' => 3, 'minors' => 1, 'tables' => ['12', '13'], 'status' => 'pending', 'notes' => "window\nnote",
            'day' => '2037-05-05', 'endTime' => '22:30', 'durationMinutes' => 120, 'customerRequests' => 'window',
            'comments' => 'note', 'email' => 'guest@example.com', 'createdAt' => '2037-01-01 10:00',
        ], $payload['reservations'][0]);
        $this->assertSame('2037-05-06', $payload['reservations'][1]['day']);
        $this->assertSame('00:30', $payload['reservations'][1]['time']);
        $this->assertTrue($payload['reservations'][1]['nextDay']);
        $this->assertSame('cancelled', $payload['reservations'][1]['status']);
    }

    public function test_the_endpoint_answers_the_payload(): void
    {
        $response = $this->call(ListData::class, 'GET', '/admin/api/reservations');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['date', 'today', 'serverNow', 'reservations'], array_keys($this->json($response)));
    }

    public function test_delete_removes_the_row_for_good(): void
    {
        $id = $this->book('Gone', '2037-05-05 20:30:00');
        $other = $this->book('Stays', '2037-05-05 21:00:00');

        $response = $this->call(DeleteReservation::class, 'DELETE', '/admin/api/reservations/' . $id, null, ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['date', 'today', 'serverNow', 'reservations'], array_keys($this->json($response)));
        $count = fn(int $x): int => (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM reservations WHERE id = ?', [$x]);
        $this->assertSame(0, $count($id));
        $this->assertSame(1, $count($other));
        $this->assertNotContains($id, array_column($this->payload()['reservations'], 'id'));
    }

    public function test_delete_unlinks_an_order_opened_from_the_booking(): void
    {
        $id = $this->book('Linked', '2037-05-05 20:30:00');
        $conn = $this->em->getConnection();
        $orderId = (int) $conn->fetchOne('SELECT id FROM orders ORDER BY id DESC LIMIT 1');
        $this->assertGreaterThan(0, $orderId);
        $conn->executeStatement('UPDATE orders SET reservation_id = ? WHERE id = ?', [$id, $orderId]);

        $response = $this->call(DeleteReservation::class, 'DELETE', '/admin/api/reservations/' . $id, null, ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $conn->fetchOne('SELECT count(*) FROM orders WHERE id = ?', [$orderId]));
        $this->assertNull($conn->fetchOne('SELECT reservation_id FROM orders WHERE id = ?', [$orderId]));
    }

    public function test_delete_of_a_missing_booking_is_404(): void
    {
        $response = $this->call(DeleteReservation::class, 'DELETE', '/admin/api/reservations/2147483000', null, ['id' => '2147483000']);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not_found', $this->json($response)['error']['code']);
    }

    public function test_the_page_renders_the_skeleton_with_the_payload_as_props(): void
    {
        $twig = $this->container->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);

        $response = $this->call(Reservations::class, 'GET', '/admin/reservations');
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, preg_match('/data-props="([^"]*)"/', $html, $m));
        $props = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertSame(['date', 'today', 'serverNow', 'reservations'], array_keys($props));
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/reservations-[^"]+\.js"#', $html);
        $this->assertStringContainsString('<title>Κρατήσεις | ', $html);
        $this->assertMatchesRegularExpression('#<a class="bo-sidebar__link is-active" href="/admin/reservations" aria-current="page">#', $html);
    }
}
