<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\ReservationsApp\Api\ReservationWriter;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\Reservation;
use Domain\Entities\Role;
use Domain\Entities\Table;
use Domain\Entities\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\DatabaseTestCase;

/**
 * Task 3 of the Reservations redesign: the write API (create, edit, status, tables, duration), every call through
 * the real routes and middleware as a webmaster.
 *
 * Every date is in May 2037 (no live booking is there; the live table is read, so assertions are on seeded ids) and
 * Athens is on summer time then (+03:00). The trading day of 2037-05-05 runs 05:00 on the 5th to 05:00 on the 6th;
 * its service ends at 02:00 on the 6th.
 *
 * CLAMP, derived by hand (start -> room to 02:00 -> cap, a whole number of 15-minute steps):
 *   19:00 on the 5th -> 7 h  = 420 -> cap 420        23:00 -> 3 h = 180 -> cap 180
 *   19:10            -> 6 h 50 = 410 -> cap 405 (the cap is floored to a step, 01:55)
 *   01:00 on the 6th -> 1 h  = 60  -> cap 60  (the SAME trading day, not the 6th's: 02:00 on the 7th is 25 h away)
 *   01:50 on the 6th -> 10 min -> cap 0 -> the 30-minute floor wins (ends 02:20)      03:00 on the 6th -> past 02:00 -> floor
 * The snap is round-to-nearest-15 with the half rounding up, on whole minutes: 37 -> 30, 38 -> 45, 52 -> 45, 53 -> 60.
 * Each clamp fixture sits where ONE rule decides, so a rule that quietly vanished flips a named row: 600 at 19:00 is
 * capped (not left at 600, not floored); 45 at 01:00 is untouched by the cap (60) and by the floor (30); 600 at
 * 01:00 is cut to 60 (neither 600 nor 30); 38 snaps UP to 45 while the floor alone would leave 38.
 */
final class ReservationsWriteApiTest extends DatabaseTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        AppFactory::setContainer($this->container);
        $this->app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($this->app, $this->container);

        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => 'webmaster'])
            ?? StaffEntitiesTest::makeRole($this->em, 'webmaster', 'Webmaster');
        $user = new User(true, 'rsv-' . bin2hex(random_bytes(4)) . '@example.test', '1234', 'Rsv Master', 0.0, [$role]);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();
        $_SESSION['user'] = $user;
    }

    /** @return array{0: int, 1: array} status and decoded body */
    private function send(string $method, string $path, ?array $body = null, bool $header = true): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($header) {
            $request = $request->withHeader('X-Requested-With', 'XMLHttpRequest');
        }
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $this->em->clear();                     // a request starts with an empty unit of work
        $response = $this->app->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function table(string $name, bool $active = true): void
    {
        $t = new Table();
        $t->setName($name);
        $t->setPosition(900);
        $t->setIsActive($active);
        $this->em->persist($t);
        $this->em->flush();
    }

    /** A booking written the way the app writes one (Athens wall digits), at an Athens instant. */
    private function book(string $name, string $when, array $tables, string $status = 'pending', int $duration = 120): int
    {
        $r = new Reservation();
        $r->setName($name);
        $r->setAdults(2);
        $r->setMinors(0);
        $r->setCreatedAt(new DateTime('2037-01-01 10:00:00'));
        $r->setDateTime(new DateTime($when, HoursSupport::zone()));
        $r->setEmailAddress(null);
        $r->setComments('note');
        $r->setIsTableLocked(false);
        $r->setStatus($status);
        $r->setTables($tables);
        $r->setTelephoneNumber('6900000001');
        $r->setDurationMinutes($duration);
        $this->em->persist($r);
        $this->em->flush();

        return $r->getId();
    }

    /** @return array<string, mixed> the stored row, the instant as an Athens wall spelling */
    private function row(int $id): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            "SELECT name, telephone_number, adults, minors, status, tables, duration_minutes, customer_requests, comments,
                    to_char(date_time AT TIME ZONE 'Europe/Athens', 'YYYY-MM-DD HH24:MI') AS at
             FROM reservations WHERE id = ?",
            [$id]
        );
        $this->assertIsArray($row, "reservation $id exists");

        return $row;
    }

    private function find(array $answer, int $id): array
    {
        foreach ($answer['reservations'] as $r) {
            if ($r['id'] === $id) {
                return $r;
            }
        }
        $this->fail("reservation $id is not in the answer");
    }

    private function createBody(array $over = []): array
    {
        return $over + ['name' => 'Papadopoulos', 'telephone' => '6912345678', 'adults' => 2, 'minors' => 1, 'dateTime' => '2037-05-05T20:00'];
    }

    // ---------------------------------------------------------------- create

    public function test_create_is_pending_with_120_minutes_and_answers_the_days_payload_with_the_new_id(): void
    {
        $this->table('ZW1');
        $body = $this->createBody(['tables' => ['ZW1'], 'customerRequests' => 'high chair', 'comments' => 'birthday']);

        [$status, $answer] = $this->send('POST', '/reservations-app/api/reservations', $body);

        $this->assertSame(200, $status, json_encode($answer));
        $this->assertSame('created', $answer['result']);
        $id = $answer['reservationId'];
        $this->assertGreaterThan(0, $id);
        $this->assertSame('2037-05-05', $answer['date']);
        $row = $this->find($answer, $id);
        $this->assertSame('pending', $row['status']);
        $this->assertSame(120, $row['durationMinutes']);
        $this->assertSame(['ZW1'], $row['tables']);
        $this->assertSame('2037-05-05T20:00:00+03:00', $row['dateTime']);
        $this->assertSame('2037-05-05T22:00:00+03:00', $row['endTime']);
        $this->assertFalse($row['overlap']);
        $this->assertSame('high chair', $row['customerRequests']);
        $this->assertSame('birthday', $row['comments']);

        $stored = $this->row($id);
        $this->assertSame('pending', $stored['status']);
        $this->assertSame(120, $stored['duration_minutes']);
        $this->assertSame('2037-05-05 20:00', $stored['at']);
        $this->assertSame(2, $stored['adults']);
        $this->assertSame(1, $stored['minors']);
    }

    public function test_telephone_is_optional_and_a_blank_or_missing_one_is_stored_as_an_empty_string(): void
    {
        $missing = $this->createBody();
        unset($missing['telephone']);
        foreach ([['missing', $missing], ['blank', $this->createBody(['telephone' => '   '])], ['null', $this->createBody(['telephone' => null])]] as [$label, $body]) {
            [$status, $answer] = $this->send('POST', '/reservations-app/api/reservations', $body);
            $this->assertSame(200, $status, $label);
            $this->assertSame('', $this->row($answer['reservationId'])['telephone_number'], $label);
            $this->assertSame('', $this->find($answer, $answer['reservationId'])['telephone'], $label);
        }

        [, $answer] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody(['telephone' => ' 6900 ']));
        $this->assertSame('6900', $this->row($answer['reservationId'])['telephone_number'], 'a given one is trimmed');
    }

    public function test_name_is_required_and_a_refusal_writes_nothing(): void
    {
        $before = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM reservations');
        foreach ([['name' => ''], ['name' => '   '], ['name' => null], ['name' => 5]] as $bad) {
            [$status, $answer] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody($bad));
            $this->assertSame(422, $status, json_encode($bad));
            $this->assertSame('validation', $answer['error']['code']);
            $this->assertArrayHasKey('name', $answer['error']['fields']);
        }
        $noName = $this->createBody();
        unset($noName['name']);
        [$status] = $this->send('POST', '/reservations-app/api/reservations', $noName);
        $this->assertSame(422, $status);
        $this->assertSame($before, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM reservations'));
    }

    public function test_other_bad_fields_are_422_and_name_the_field(): void
    {
        foreach ([
            'adults' => ['adults' => 'two'], 'minors' => ['minors' => -1], 'dateTime' => ['dateTime' => '2037-02-31T20:00'],
        ] as $field => $bad) {
            [$status, $answer] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody($bad));
            $this->assertSame(422, $status, $field);
            $this->assertArrayHasKey($field, $answer['error']['fields'], $field);
        }
        foreach ([['dateTime' => 'tomorrow'], ['dateTime' => ''], ['dateTime' => 5], ['dateTime' => '2037-05-05T25:00']] as $bad) {
            [$status] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody($bad));
            $this->assertSame(422, $status, json_encode($bad));
        }
        [$status] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody(['name' => str_repeat('x', 129)]));
        $this->assertSame(422, $status, 'the column is varchar(128): a longer name is a 422, not a 500');
    }

    public function test_the_text_is_trimmed_and_never_uppercased(): void
    {
        [, $answer] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody([
            'name' => '  Maria Παπαδοπούλου ', 'comments' => ' near the window ', 'customerRequests' => ' vegan ',
        ]));
        $stored = $this->row($answer['reservationId']);
        $this->assertSame('Maria Παπαδοπούλου', $stored['name']);
        $this->assertSame('near the window', $stored['comments']);
        $this->assertSame('vegan', $stored['customer_requests']);
    }

    public function test_a_past_datetime_is_allowed(): void
    {
        [$status, $answer] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody(['dateTime' => '2001-03-04 12:30']));

        $this->assertSame(200, $status);
        $this->assertSame('2001-03-04', $answer['date']);
        $this->assertSame('2001-03-04 12:30', $this->row($answer['reservationId'])['at']);
    }

    public function test_the_answer_is_the_day_the_booking_is_on_a_0100_booking_is_the_night_before(): void
    {
        [, $answer] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody(['dateTime' => '2037-05-06T01:00']));

        $this->assertSame('2037-05-05', $answer['date'], 'the trading day, not the calendar date');
        $this->assertSame('2037-05-06T01:00:00+03:00', $this->find($answer, $answer['reservationId'])['dateTime']);
    }

    public function test_a_datetime_with_an_offset_is_re_expressed_in_athens(): void
    {
        [, $answer] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody(['dateTime' => '2037-05-05T17:00:00Z']));

        $this->assertSame('2037-05-05 20:00', $this->row($answer['reservationId'])['at']);
    }

    public function test_create_with_unknown_inactive_or_malformed_tables_is_422_and_writes_nothing(): void
    {
        $this->table('ZW2');
        $this->table('ZW2OFF', false);
        $before = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM reservations');
        foreach ([['ZW2OFF'], ['NOPE'], ['ZW2', 'NOPE'], 'ZW2', [5], [['ZW2']]] as $tables) {
            [$status, $answer] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody(['tables' => $tables]));
            $this->assertSame(422, $status, json_encode($tables));
            $this->assertArrayHasKey('tables', $answer['error']['fields']);
        }
        $this->assertSame($before, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM reservations'));
    }

    // ---------------------------------------------------------------- edit

    public function test_edit_changes_the_fields_it_carries_and_keeps_the_rest(): void
    {
        $this->table('ZW3');
        $id = $this->book('Old Name', '2037-05-05 20:00', ['ZW3'], 'arrived', 90);

        [$status, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id", ['name' => ' New Name ', 'adults' => 5, 'comments' => 'x']);

        $this->assertSame(200, $status);
        $this->assertSame('updated', $answer['result']);
        $stored = $this->row($id);
        $this->assertSame('New Name', $stored['name']);
        $this->assertSame(5, $stored['adults']);
        $this->assertSame('x', $stored['comments']);
        $this->assertSame('6900000001', $stored['telephone_number'], 'an absent key is left alone');
        $this->assertSame('arrived', $stored['status'], 'an edit does not touch the status');
        $this->assertSame(90, $stored['duration_minutes']);
        $this->assertSame('ZW3', $stored['tables']);
        $this->assertSame('2037-05-05 20:00', $stored['at']);
    }

    public function test_edit_moving_the_datetime_answers_the_new_day_and_a_blank_name_is_422(): void
    {
        $id = $this->book('Mover', '2037-05-05 20:00', []);

        [$status, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id", ['dateTime' => '2037-05-08 19:30', 'telephone' => '']);
        $this->assertSame(200, $status);
        $this->assertSame('2037-05-08', $answer['date']);
        $this->assertSame('2037-05-08 19:30', $this->row($id)['at']);
        $this->assertSame('', $this->row($id)['telephone_number']);

        [$status, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id", ['name' => '  ']);
        $this->assertSame(422, $status);
        $this->assertSame('Mover', $this->row($id)['name']);
    }

    public function test_every_write_on_an_unknown_id_is_404(): void
    {
        $missing = 2000000000;
        foreach ([
            ['PUT', "/reservations-app/api/reservations/$missing", ['name' => 'x']],
            ['PUT', "/reservations-app/api/reservations/$missing/status", ['status' => 'arrived']],
            ['PUT', "/reservations-app/api/reservations/$missing/tables", ['tables' => []]],
            ['PUT', "/reservations-app/api/reservations/$missing/duration", ['durationMinutes' => 60]],
        ] as [$method, $path, $body]) {
            [$status, $answer] = $this->send($method, $path, $body);
            $this->assertSame(404, $status, $path);
            $this->assertSame('not_found', $answer['error']['code'], $path);
        }
    }

    // ---------------------------------------------------------------- status

    public function test_set_status_takes_each_of_the_four_values(): void
    {
        $id = $this->book('Status', '2037-05-05 20:00', []);
        foreach (['arrived', 'no_show', 'cancelled', 'pending'] as $value) {
            [$status, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id/status", ['status' => $value]);
            $this->assertSame(200, $status, $value);
            $this->assertSame($value, $this->find($answer, $id)['status'], $value);
            $this->assertSame($value, $this->row($id)['status'], $value);
        }
    }

    public function test_cancelling_or_no_showing_clears_the_tables_so_the_booking_leaves_the_grid(): void
    {
        foreach (['no_show', 'cancelled'] as $closing) {
            $id = $this->book('Close ' . $closing, '2037-05-05 20:00', ['31'], 'arrived');
            [$status, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id/status", ['status' => $closing]);
            $this->assertSame(200, $status, $closing);
            $this->assertSame([], $this->find($answer, $id)['tables'], "$closing clears the tables in the payload");
            $this->assertEmpty($this->row($id)['tables'], "$closing clears the tables in the DB");
        }

        foreach (['arrived', 'pending'] as $live) {
            $id = $this->book('Keep ' . $live, '2037-05-05 20:00', ['31'], 'pending');
            [$status, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id/status", ['status' => $live]);
            $this->assertSame(200, $status, $live);
            $this->assertSame(['31'], $this->find($answer, $id)['tables'], "$live keeps the table");
        }
    }

    public function test_an_invalid_status_is_422_and_changes_nothing(): void
    {
        $id = $this->book('Status', '2037-05-05 20:00', [], 'arrived');
        foreach ([['status' => 'PENDING'], ['status' => 'confirmed'], ['status' => ''], ['status' => 3], ['status' => null], []] as $bad) {
            [$status, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id/status", $bad);
            $this->assertSame(422, $status, json_encode($bad));
            $this->assertArrayHasKey('status', $answer['error']['fields']);
        }
        $this->assertSame('arrived', $this->row($id)['status']);
    }

    public function test_there_is_no_delete_route(): void
    {
        $id = $this->book('Keep', '2037-05-05 20:00', []);
        $this->expectException(\Slim\Exception\HttpMethodNotAllowedException::class);
        try {
            $this->send('DELETE', "/reservations-app/api/reservations/$id");
        } finally {
            $this->assertSame('Keep', $this->row($id)['name']);
        }
    }

    // ---------------------------------------------------------------- tables

    public function test_assign_tables_one_assigns_two_joins_empty_clears(): void
    {
        $this->table('ZW4');
        $this->table('ZW5');
        $id = $this->book('Tables', '2037-05-05 20:00', []);
        $path = "/reservations-app/api/reservations/$id/tables";

        [$status, $answer] = $this->send('PUT', $path, ['tables' => ['ZW4']]);
        $this->assertSame(200, $status);
        $this->assertSame(['ZW4'], $this->find($answer, $id)['tables']);
        $this->assertSame('ZW4', $this->row($id)['tables']);

        [, $answer] = $this->send('PUT', $path, ['tables' => ['ZW4', 'ZW5']]);
        $this->assertSame(['ZW4', 'ZW5'], $this->find($answer, $id)['tables'], 'two names are a joined booking');
        $this->assertSame('ZW4,ZW5', $this->row($id)['tables']);

        [, $answer] = $this->send('PUT', $path, ['tables' => ['ZW5', 'ZW5']]);
        $this->assertSame(['ZW5'], $this->find($answer, $id)['tables'], 'a repeated name is one table');

        [$status, $answer] = $this->send('PUT', $path, ['tables' => []]);
        $this->assertSame(200, $status);
        $this->assertSame([], $this->find($answer, $id)['tables']);
        $this->assertSame('', (string) $this->row($id)['tables']);
    }

    public function test_assigning_an_unknown_inactive_or_malformed_table_is_422_and_writes_nothing(): void
    {
        $this->table('ZW6');
        $this->table('ZW6OFF', false);
        $id = $this->book('Tables', '2037-05-05 20:00', ['ZW6']);
        $path = "/reservations-app/api/reservations/$id/tables";

        foreach ([['ZW6OFF'], ['NOPE'], ['ZW6', 'NOPE'], ['zw6'], 'ZW6', [7]] as $tables) {
            [$status, $answer] = $this->send('PUT', $path, ['tables' => $tables]);
            $this->assertSame(422, $status, json_encode($tables));
            $this->assertSame('validation', $answer['error']['code']);
            $this->assertSame('ZW6', $this->row($id)['tables'], json_encode($tables) . ' wrote nothing');
        }
        [$status] = $this->send('PUT', $path, []);
        $this->assertSame(422, $status, 'a body with no tables key is not "clear"');
        $this->assertSame('ZW6', $this->row($id)['tables']);
    }

    // ---------------------------------------------------------------- duration clamp

    /** @return array<string, array{0: string, 1: int, 2: int}> start (Athens), requested, expected */
    public static function clampCases(): array
    {
        return [
            // the snap (start 19:00, room 420: no cap in play below 420)
            'snap 29 -> floor 30'     => ['2037-05-05 19:00', 29, 30],
            'snap 37 down to 30'      => ['2037-05-05 19:00', 37, 30],
            'snap 38 UP to 45'        => ['2037-05-05 19:00', 38, 45],
            'snap 52 down to 45'      => ['2037-05-05 19:00', 52, 45],
            'snap 53 up to 60'        => ['2037-05-05 19:00', 53, 60],
            'a step is kept'          => ['2037-05-05 19:00', 90, 90],
            'default 120 is kept'     => ['2037-05-05 19:00', 120, 120],
            // the floor
            'zero -> 30'              => ['2037-05-05 19:00', 0, 30],
            'negative -> 30'          => ['2037-05-05 19:00', -45, 30],
            'one -> 30'               => ['2037-05-05 19:00', 1, 30],
            // the 02:00 cap
            '19:00 + 600 capped 420'  => ['2037-05-05 19:00', 600, 420],
            '19:00 exactly 420 kept'  => ['2037-05-05 19:00', 420, 420],
            '19:00 + 428 snaps 420'   => ['2037-05-05 19:00', 428, 420],
            '19:00 + 435 capped 420'  => ['2037-05-05 19:00', 435, 420],
            '23:00 + 200 -> 180'      => ['2037-05-05 23:00', 200, 180],
            '23:00 + 170 -> 165'      => ['2037-05-05 23:00', 170, 165],
            '19:10 + 600 -> 405'      => ['2037-05-05 19:10', 600, 405],
            '01:00 + 600 -> 60'       => ['2037-05-06 01:00', 600, 60],
            '01:00 + 120 -> 60'       => ['2037-05-06 01:00', 120, 60],
            '01:00 + 45 kept'         => ['2037-05-06 01:00', 45, 45],
            '01:00 + 60 kept'         => ['2037-05-06 01:00', 60, 60],
            // the floor beats the cap
            '01:50 + 600 -> floor 30' => ['2037-05-06 01:50', 600, 30],
            '03:00 + 600 -> floor 30' => ['2037-05-06 03:00', 600, 30],
        ];
    }

    #[DataProvider('clampCases')]
    public function test_set_duration_clamps_server_side(string $start, int $requested, int $expected): void
    {
        $id = $this->book('Resize', $start, []);

        [$status, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id/duration", ['durationMinutes' => $requested]);

        $this->assertSame(200, $status);
        $this->assertSame('duration', $answer['result']);
        $this->assertSame($expected, $this->find($answer, $id)['durationMinutes']);
        $this->assertSame($expected, $this->row($id)['duration_minutes']);
    }

    public function test_a_capped_booking_ends_at_0200_on_the_next_day(): void
    {
        $id = $this->book('Cap', '2037-05-05 19:00', []);
        [, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id/duration", ['durationMinutes' => 999]);

        $this->assertSame('2037-05-06T02:00:00+03:00', $this->find($answer, $id)['endTime']);

        $late = $this->book('Late', '2037-05-06 01:00', []);
        [, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$late/duration", ['durationMinutes' => 999]);
        $this->assertSame('2037-05-06T02:00:00+03:00', $this->find($answer, $late)['endTime'], '01:00 on the 6th is still the 5th\'s service');
    }

    public function test_the_service_end_is_the_writers_constant_not_the_payloads_window_end(): void
    {
        $this->assertSame('02:00', ReservationWriter::SERVICE_ENDS_AT);
        $id = $this->book('Cap', '2037-05-05 19:00', []);
        [, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$id/duration", ['durationMinutes' => 999]);

        $this->assertSame('2037-05-06T05:00:00+03:00', $answer['window']['end'], 'the window ends at 05:00 ...');
        $this->assertSame('2037-05-06T02:00:00+03:00', $this->find($answer, $id)['endTime'], '... the cap does not follow it');
    }

    public function test_duration_accepts_an_integer_string_and_refuses_anything_else(): void
    {
        $id = $this->book('Resize', '2037-05-05 19:00', [], 'pending', 120);
        $path = "/reservations-app/api/reservations/$id/duration";

        [$status, $answer] = $this->send('PUT', $path, ['durationMinutes' => '60']);
        $this->assertSame(200, $status);
        $this->assertSame(60, $this->find($answer, $id)['durationMinutes']);

        foreach ([['durationMinutes' => 'long'], ['durationMinutes' => 60.5], ['durationMinutes' => null], ['durationMinutes' => true], []] as $bad) {
            [$status, $answer] = $this->send('PUT', $path, $bad);
            $this->assertSame(422, $status, json_encode($bad));
            $this->assertArrayHasKey('durationMinutes', $answer['error']['fields']);
        }
        $this->assertSame(60, $this->row($id)['duration_minutes']);
    }

    public function test_clamp_is_pure_and_independent_of_the_php_zone(): void
    {
        $start = new DateTimeImmutable('2037-05-05 19:00', HoursSupport::zone());
        $this->assertSame(420, ReservationWriter::clampDuration(600, $start));
        $this->assertSame(420, ReservationWriter::clampDuration(600, $start->setTimezone(new \DateTimeZone('UTC'))));
    }

    // ---------------------------------------------------------------- overlap: a warning, never a block

    public function test_a_save_that_overlaps_answers_overlap_on_both_rows_and_still_persists(): void
    {
        $this->table('ZW7');
        $first = $this->book('First', '2037-05-05 20:00', ['ZW7']);        // 20:00-22:00

        [$status, $answer] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody([
            'name' => 'Second', 'dateTime' => '2037-05-05 21:00', 'tables' => ['ZW7'],
        ]));

        $this->assertSame(200, $status);
        $second = $answer['reservationId'];
        $this->assertTrue($this->find($answer, $first)['overlap']);
        $this->assertTrue($this->find($answer, $second)['overlap']);
        $this->assertSame('Second', $this->row($second)['name'], 'the conflict did not block the save');
        $this->assertSame('ZW7', $this->row($second)['tables']);
    }

    public function test_every_write_kind_reports_the_clash_it_creates_and_the_near_misses_stay_clear(): void
    {
        $this->table('ZW8');
        $this->table('ZW9');
        $anchor = $this->book('Anchor', '2037-05-05 20:00', ['ZW8']);                  // 20:00-22:00 on ZW8
        $touch = $this->book('Touch', '2037-05-05 22:00', ['ZW8']);                    // starts as Anchor ends: no clash
        $other = $this->book('Other', '2037-05-05 20:30', ['ZW9']);                    // overlaps in time, other table
        $freed = $this->book('Freed', '2037-05-05 20:30', ['ZW8'], 'cancelled');       // same table + time, but cancelled

        [, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$touch/duration", ['durationMinutes' => 60]);
        foreach ([$anchor, $touch, $other, $freed] as $id) {
            $this->assertFalse($this->find($answer, $id)['overlap'], "$id starts clear");
        }

        // assign: Other moves onto ZW8 -> clashes with Anchor (and not with Touch: 20:30-22:30 vs 22:00-23:00 does!)
        [, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$other/tables", ['tables' => ['ZW8']]);
        $this->assertTrue($this->find($answer, $other)['overlap']);
        $this->assertTrue($this->find($answer, $anchor)['overlap']);
        $this->assertTrue($this->find($answer, $touch)['overlap'], '22:00 is inside Other\'s 20:30-22:30');
        $this->assertFalse($this->find($answer, $freed)['overlap'], 'a cancelled booking is never in a clash');

        // status: cancelling Other frees all three
        [, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$other/status", ['status' => 'cancelled']);
        foreach ([$anchor, $touch, $other] as $id) {
            $this->assertFalse($this->find($answer, $id)['overlap'], "$id is clear once the clash is cancelled");
        }

        // reviving the cancelled one on the same table brings the clash back
        [, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$freed/status", ['status' => 'arrived']);
        $this->assertTrue($this->find($answer, $freed)['overlap']);
        $this->assertTrue($this->find($answer, $anchor)['overlap']);

        // duration: stretching Touch ... and editing a time moves a booking out of the clash again
        [, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$freed", ['dateTime' => '2037-05-05 23:30']);
        $this->assertFalse($this->find($answer, $freed)['overlap']);
        $this->assertFalse($this->find($answer, $anchor)['overlap']);
        $this->assertSame('2037-05-05 23:30', $this->row($freed)['at']);

        [, $answer] = $this->send('PUT', "/reservations-app/api/reservations/$anchor/duration", ['durationMinutes' => 150]);   // 20:00-22:30 runs into Touch (22:00-23:00)
        $this->assertTrue($this->find($answer, $anchor)['overlap']);
        $this->assertTrue($this->find($answer, $touch)['overlap']);
        $this->assertSame(150, $this->row($anchor)['duration_minutes'], 'the clash did not block the resize');
    }

    // ---------------------------------------------------------------- the middleware

    public function test_a_write_without_x_requested_with_is_refused_before_the_action_runs(): void
    {
        $this->table('ZWA');
        $id = $this->book('Guarded', '2037-05-05 20:00', []);
        $before = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM reservations');

        foreach ([
            ['POST', '/reservations-app/api/reservations', $this->createBody()],
            ['PUT', "/reservations-app/api/reservations/$id", ['name' => 'Hacked']],
            ['PUT', "/reservations-app/api/reservations/$id/status", ['status' => 'cancelled']],
            ['PUT', "/reservations-app/api/reservations/$id/tables", ['tables' => ['ZWA']]],
            ['PUT', "/reservations-app/api/reservations/$id/duration", ['durationMinutes' => 45]],
        ] as [$method, $path, $body]) {
            [$status, $answer] = $this->send($method, $path, $body, false);
            $this->assertSame(403, $status, "$method $path");
            $this->assertSame('forbidden', $answer['error']['code']);
        }
        $stored = $this->row($id);
        $this->assertSame('Guarded', $stored['name']);
        $this->assertSame('pending', $stored['status']);
        $this->assertSame(120, $stored['duration_minutes']);
        $this->assertSame('', (string) $stored['tables']);
        $this->assertSame($before, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM reservations'));
    }

    public function test_a_write_with_no_session_is_a_401_and_the_route_only_takes_digits(): void
    {
        unset($_SESSION['user']);
        [$status] = $this->send('POST', '/reservations-app/api/reservations', $this->createBody());
        $this->assertSame(401, $status);

        $_SESSION['user'] = $this->em->getRepository(User::class)->findOneBy([]);
        $this->expectException(\Slim\Exception\HttpNotFoundException::class);
        $this->send('PUT', '/reservations-app/api/reservations/abc/status', ['status' => 'arrived']);
    }
}
