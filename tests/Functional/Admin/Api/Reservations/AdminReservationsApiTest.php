<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Reservations;

use Application\Actions\Admin\Api\Reservations\DeleteReservation;
use Application\Actions\Admin\Api\Reservations\EditReservation;
use Application\Actions\Admin\Api\Reservations\ListData;
use Application\Actions\Admin\Api\Reservations\SearchReservations;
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
        $this->assertSame(['date', 'today', 'serverNow', 'tables', 'reservations'], array_keys($this->json($response)));
    }

    public function test_delete_removes_the_row_for_good(): void
    {
        $id = $this->book('Gone', '2037-05-05 20:30:00');
        $other = $this->book('Stays', '2037-05-05 21:00:00');

        $response = $this->call(DeleteReservation::class, 'DELETE', '/admin/api/reservations/' . $id, null, ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['date', 'today', 'serverNow', 'tables', 'reservations'], array_keys($this->json($response)));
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
        $this->assertSame(['date', 'today', 'serverNow', 'tables', 'reservations'], array_keys($props));
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/admin/dist/assets/sections/reservations-[^"]+\.js"#', $html);
        $this->assertStringContainsString('<title>Κρατήσεις | ', $html);
        $this->assertMatchesRegularExpression('#<a class="bo-sidebar__link is-active" href="/admin/reservations" aria-current="page">#', $html);
    }

    // --- GET /admin/api/reservations/search ---

    private function bookAs(string $name, string $telephone, string $when, string $status = 'pending'): int
    {
        $id = $this->book($name, $when, [], $status);
        $this->em->getConnection()->executeStatement(
            'UPDATE reservations SET telephone_number = :t WHERE id = :id',
            ['t' => $telephone, 'id' => $id]
        );

        return $id;
    }

    private function search(string $q): array
    {
        $this->em->clear();

        return $this->container->get(SearchReservations::class)->payload($q);
    }

    public function test_search_finds_a_name_across_the_whole_history_latest_first(): void
    {
        $old = $this->bookAs('Ζωή Ξυλοκοπάκη-Τεστ', '6900000001', '2031-03-01 20:00:00', 'cancelled');
        $future = $this->bookAs('ΞΥΛΟΚΟΠΑΚΗΣ-τεστ Νίκος', '6900000002', '2038-08-08 21:00:00');
        $this->bookAs('Άλλος', '6900000003', '2037-05-05 20:00:00');

        // Case and Greek accents are ignored, in the query and in the stored name alike.
        foreach (['ξυλοκοπακη', 'Ξυλοκοπάκη', 'ΞΥΛΟΚΟΠΑΚΗ', '  ξυλοκοπακη '] as $q) {
            $found = $this->search($q);
            $this->assertSame([$future, $old], array_column($found['results'], 'id'), $q);
            $this->assertSame(2, $found['total']);
        }
        $found = $this->search('ξυλοκοπακη');
        $this->assertSame(['q', 'results', 'total', 'limit'], array_keys($found));
        // A result is the day list's own row, so the page lists and opens it the same way.
        $this->assertSame(array_keys($this->payload()['reservations'][0] ?? ListData::row($this->em->find(Reservation::class, $old))), array_keys($found['results'][1]));
        $this->assertSame(['2031-03-01', '20:00', 'cancelled'], [$found['results'][1]['day'], $found['results'][1]['time'], $found['results'][1]['status']]);
    }

    public function test_search_matches_a_phone_number_by_its_digits(): void
    {
        $spaced = $this->bookAs('Spaced', '+30 697 555 0199', '2031-03-01 20:00:00');
        $plain = $this->bookAs('Plain', '6975550199', '2031-03-02 20:00:00');
        $this->bookAs('Other', '2821012345', '2031-03-03 20:00:00');

        $this->assertSame([$plain, $spaced], array_column($this->search('6975550199')['results'], 'id'));
        $this->assertSame([$plain, $spaced], array_column($this->search('697 555-0199')['results'], 'id'));
        $this->assertSame([$plain, $spaced], array_column($this->search('75550199')['results'], 'id'), 'a part of the number is enough');
        // Digits inside a name query are text, not a number: «Plain 697» must not list every phone containing 697.
        $this->assertSame([], $this->search('nobody 697')['results']);
    }

    public function test_search_treats_like_wildcards_as_text_and_short_queries_answer_nothing(): void
    {
        $percent = $this->bookAs('Zz100%Qq', '6900000001', '2031-03-01 20:00:00');
        $this->bookAs('Zz100xQq', '6900000002', '2031-03-02 20:00:00');

        $this->assertSame([$percent], array_column($this->search('zz100%q')['results'], 'id'));
        $this->assertSame([], $this->search('zz100_qq-nope')['results']);
        foreach (['', ' ', 'ζ', "\0"] as $short) {
            $this->assertSame(['results' => [], 'total' => 0], array_intersect_key($this->search($short), ['results' => 1, 'total' => 1]));
        }
    }

    public function test_search_caps_the_rows_and_still_counts_every_match(): void
    {
        for ($i = 0; $i < SearchReservations::LIMIT + 2; $i++) {
            $this->bookAs('Qqcapqq ' . $i, '6900000001', sprintf('2031-03-%02d 20:00:00', ($i % 28) + 1));
        }
        $found = $this->search('qqcapqq');
        $this->assertCount(SearchReservations::LIMIT, $found['results']);
        $this->assertSame(SearchReservations::LIMIT + 2, $found['total']);
        $this->assertSame(SearchReservations::LIMIT, $found['limit']);
    }

    public function test_the_search_endpoint_answers_the_payload(): void
    {
        $id = $this->bookAs('Qqendpointqq', '6900000001', '2031-03-01 20:00:00');
        $body = $this->json($this->request(SearchReservations::class, 'GET', '/admin/api/reservations/search', ['q' => 'qqendpointqq']));
        $this->assertSame([$id], array_column($body['results'], 'id'));
        $this->assertSame([], $this->json($this->request(SearchReservations::class, 'GET', '/admin/api/reservations/search', ['q' => ['x']]))['results']);
    }

    // --- PUT /admin/api/reservations/{id} ---

    private function edit(int $id, mixed $body, array $query = []): \Psr\Http\Message\ResponseInterface
    {
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('PUT', '/admin/api/reservations/' . $id)
            ->withQueryParams($query)->withParsedBody($body);

        return $this->container->get(EditReservation::class)($request, new \Slim\Psr7\Response(), ['id' => (string) $id]);
    }

    private function activeTable(string $name): string
    {
        $table = new \Domain\Entities\Table();
        $table->setName($name);
        $table->setPosition(1);
        $table->setIsActive(true);
        $this->em->persist($table);
        $this->em->flush();

        return $name;
    }

    private function stored(int $id): array
    {
        $this->em->clear();

        return ListData::row($this->em->find(Reservation::class, $id));
    }

    public function test_edit_changes_every_field_in_one_write_and_answers_the_day_on_screen(): void
    {
        $id = $this->book('Before', '2037-06-10 21:00:00');
        $other = $this->book('Other', '2037-06-10 22:00:00');
        $t1 = $this->activeTable('Zq' . bin2hex(random_bytes(3)));
        $t2 = $this->activeTable('Zq' . bin2hex(random_bytes(3)));

        $response = $this->edit($id, [
            'name' => '  After  ', 'telephone' => '2821099999', 'adults' => 6, 'minors' => 2, 'dateTime' => '2037-06-10T19:30',
            'customerRequests' => 'quiet', 'comments' => 'vip', 'status' => 'arrived', 'tables' => [$t1, $t2], 'durationMinutes' => 100,
        ], ['date' => '2037-06-10']);

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame('2037-06-10', $body['date']);
        $this->assertContains($t1, $body['tables']);
        $this->assertSame([$id, $other], array_column($body['reservations'], 'id'), 'earliest first: the edited booking moved up');
        $row = $this->stored($id);
        $this->assertSame(
            ['After', '2821099999', 6, 2, '2037-06-10', '19:30', 'quiet', 'vip', 'arrived', [$t1, $t2], 105],
            [$row['name'], $row['telephone'], $row['adults'], $row['minors'], $row['day'], $row['time'], $row['customerRequests'], $row['comments'], $row['status'], $row['tables'], $row['durationMinutes']],
            'the duration is snapped to a quarter of an hour by the app\'s own rule'
        );
        $this->assertSame($row, $body['reservations'][0]);
    }

    public function test_edit_writes_only_what_the_body_carries_and_can_move_the_booking_to_another_day(): void
    {
        $id = $this->book('Mover', '2037-06-10 21:00:00', ['Old inactive name']);

        $body = $this->json($this->edit($id, ['dateTime' => '2037-06-12 20:15'], ['date' => '2037-06-10']));

        $this->assertSame('2037-06-10', $body['date']);
        $this->assertSame([], $body['reservations'], 'it left the day on screen');
        $row = $this->stored($id);
        $this->assertSame(['2037-06-12', '20:15', 'Mover', 3, 1, ['Old inactive name'], 'pending', 'window', 'note'],
            [$row['day'], $row['time'], $row['name'], $row['adults'], $row['minors'], $row['tables'], $row['status'], $row['customerRequests'], $row['comments']]);
    }

    public function test_edit_to_a_closing_status_frees_the_tables(): void
    {
        $t = $this->activeTable('Zq' . bin2hex(random_bytes(3)));
        $id = $this->book('Closer', '2037-06-10 21:00:00', [$t]);

        $this->assertSame(200, $this->edit($id, ['status' => 'no_show', 'tables' => [$t]])->getStatusCode());
        $this->assertSame(['no_show', []], [$this->stored($id)['status'], $this->stored($id)['tables']]);
    }

    public function test_edit_refusals_change_nothing(): void
    {
        $id = $this->book('Keeper', '2037-06-10 21:00:00');
        $before = $this->stored($id);

        foreach ([
            'name' => ['name' => ' ', 'adults' => 9],
            'adults' => ['name' => 'X', 'adults' => -1],
            'dateTime' => ['name' => 'X', 'dateTime' => '2037-02-31T20:00'],
            'status' => ['name' => 'X', 'status' => 'CONFIRMED'],
            'tables' => ['name' => 'X', 'tables' => ['no such table ' . bin2hex(random_bytes(3))]],
            'durationMinutes' => ['name' => 'X', 'durationMinutes' => 'long'],
        ] as $field => $body) {
            $response = $this->edit($id, $body);
            $this->assertSame(422, $response->getStatusCode(), $field);
            $this->assertArrayHasKey($field, $this->json($response)['error']['fields'], $field);
            $this->assertSame($before, $this->stored($id), $field);
        }
        $this->assertSame(400, $this->edit($id, null)->getStatusCode());
        $this->assertSame(400, $this->edit($id, ['x'])->getStatusCode());
        $this->assertSame(404, $this->edit(2147483000, ['name' => 'X'])->getStatusCode());
        $this->assertSame($before, $this->stored($id));
    }
}
