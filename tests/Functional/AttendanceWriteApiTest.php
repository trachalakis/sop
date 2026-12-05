<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Attendance\DeleteEntry;
use Application\Actions\Admin\Api\Attendance\EditEntry;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\Role;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * The Attendance page's inline writes (spec 2026-12-05-attendance-edit-delete): edit and delete one recorded shift,
 * reusing the Timesheets write core (the person's advisory lock, {@see \Application\Actions\Admin\Api\Timesheets\TimesheetWriter}
 * rules, the hard delete) but answering the attendance DAY payload, not a person's month.
 *
 * Every write runs on an INJECTED clock (NOW = 2019-03-14 12:00:41 Athens, a Thursday), and every seeded shift sits in
 * March 2019: the suite runs against the install's own database (rolled back per test), whose real staff's scans start
 * in 2021, so a 2019 day is empty until a test fills it and exact-set assertions are safe. The attendance rules the
 * writer enforces are proven in depth by TimesheetWriteApiTest; here the point is that they still fire through the
 * attendance actions and that the answer is the attendance day the request was viewing.
 */
final class AttendanceWriteApiTest extends DatabaseTestCase
{
    private const NOW = '2019-03-14 12:00:41';
    private const TODAY = '2019-03-14';

    private function at(string $when): DateTime
    {
        return new DateTime($when, HoursSupport::zone());
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW, HoursSupport::zone());
    }

    private function epoch(string $spelling): int
    {
        return $this->at($spelling)->getTimestamp();
    }

    private function iso(string $athensWall): string
    {
        return $this->at($athensWall)->format('c');
    }

    private function user(string $name, float $rate = 15.0, array $roles = []): User
    {
        $user = new User(true, 'atw-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, $rate, $roles);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function scan(User $user, string $in, ?string $out, float $rate = 15.0): Scan
    {
        $user = $this->em->getRepository(User::class)->find($user->getId());
        $scan = new Scan($rate, $this->at($in), $out === null ? null : $this->at($out), $user);
        $this->em->persist($scan);
        $this->em->flush();

        return $scan;
    }

    /** @return array{0: int, 1: array} status and decoded JSON */
    private function send(string $actionClass, string $method, array $args, mixed $body, ?string $dayQuery = null): array
    {
        $this->em->clear();                         // a request starts with an empty unit of work
        $_SESSION['user'] = $this->user('Manager ' . bin2hex(random_bytes(3)));     // never the person written to
        $uri = '/admin/api/attendance' . ($dayQuery === null ? '' : '?day=' . rawurlencode($dayQuery));
        $request = (new ServerRequestFactory())->createServerRequest($method, $uri);
        if ($dayQuery !== null) {
            $request = $request->withQueryParams(['day' => $dayQuery]);
        }
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $action = $this->container->make($actionClass, ['clock' => fn(): DateTimeImmutable => $this->now()]);
        $response = $action($request, new Response(), $args);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function edit(Scan|int $scan, mixed $body): array
    {
        return $this->send(EditEntry::class, 'PUT', ['scanId' => (string) ($scan instanceof Scan ? $scan->getId() : $scan)], $body);
    }

    private function delete(Scan|int $scan, ?string $dayQuery = null): array
    {
        return $this->send(DeleteEntry::class, 'DELETE', ['scanId' => (string) ($scan instanceof Scan ? $scan->getId() : $scan)], null, $dayQuery);
    }

    private function row(Scan|int $scan): ?array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT id, user_id, EXTRACT(EPOCH FROM check_in)::bigint AS check_in, EXTRACT(EPOCH FROM check_out)::bigint AS check_out, hourly_rate
             FROM scans WHERE id = ?',
            [$scan instanceof Scan ? $scan->getId() : $scan]
        );

        return $row === false ? null : $row;
    }

    /** @return array<int, array> the payload's rows keyed by scan id */
    private function rowsById(array $payload): array
    {
        $out = [];
        foreach ($payload['rows'] as $row) {
            $out[$row['scanId']] = $row;
        }

        return $out;
    }

    // ---------------------------------------------------------------- edit

    public function test_a_valid_edit_updates_the_scan_and_answers_the_attendance_day(): void
    {
        $person = $this->user('Edit Person', 20.0);
        $scan = $this->scan($person, '2019-03-14 09:00', '2019-03-14 11:00', 6.0);
        $elsewhere = $this->scan($person, '2019-03-10 09:00', '2019-03-10 10:00', 6.0);

        // Body carries the viewed day; the shift moves by an hour, overlapping its own old interval (never a clash).
        [$status, $body] = $this->edit($scan, [
            'checkIn' => $this->iso('2019-03-14 10:00'),
            'checkOut' => $this->iso('2019-03-14 12:00'),
            'day' => self::TODAY,
        ]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('edited', $body['result']);
        $row = $this->row($scan);
        $this->assertSame($this->epoch('2019-03-14 10:00'), (int) $row['check_in']);
        $this->assertSame($this->epoch('2019-03-14 12:00'), (int) $row['check_out']);
        $this->assertSame(6.0, (float) $row['hourly_rate'], 'the snapshotted rate stays: edit sets the two instants only');

        // The answer is the attendance DAY payload for the viewed day, not a person's month.
        $this->assertSame(self::TODAY, $body['day']['key']);
        $this->assertArrayHasKey('serverNow', $body);
        $this->assertArrayHasKey('totals', $body);
        $this->assertArrayNotHasKey('month', $body, 'this is the attendance payload, never the timesheets month');
        $rows = $this->rowsById($body);
        $this->assertArrayHasKey($scan->getId(), $rows, 'the edited shift is on the viewed day');
        $this->assertSame('2019-03-14T10:00:00', $rows[$scan->getId()]['checkInAt']);
        $this->assertSame('2019-03-14T12:00:00', $rows[$scan->getId()]['checkOutAt']);
        $this->assertArrayNotHasKey($elsewhere->getId(), $rows, 'a shift on another day is not on this one');
    }

    public function test_an_over_16h_edit_is_422_and_writes_nothing(): void
    {
        $person = $this->user('Span Person');
        $scan = $this->scan($person, '2019-03-14 06:00', '2019-03-14 10:00');
        $before = $this->row($scan);

        [$status, $body] = $this->edit($scan, [
            'checkIn' => $this->iso('2019-03-14 06:00'),
            'checkOut' => $this->iso('2019-03-14 22:01'),       // 16 h 01 min
            'day' => self::TODAY,
        ]);

        $this->assertSame(422, $status, json_encode($body));
        $this->assertSame('validation', $body['error']['code']);
        $this->assertArrayHasKey('checkOut', $body['error']['fields']);
        $this->assertStringContainsString('16', $body['error']['message']);
        $this->assertSame($before, $this->row($scan), 'the refused edit moved nothing');
    }

    public function test_an_edit_overlapping_another_closed_shift_is_409(): void
    {
        $person = $this->user('Overlap Person');
        $neighbour = $this->scan($person, '2019-03-14 09:00', '2019-03-14 13:00');
        $movable = $this->scan($person, '2019-03-14 14:00', '2019-03-14 15:00');
        $before = $this->row($movable);

        [$status, $body] = $this->edit($movable, [
            'checkIn' => $this->iso('2019-03-14 10:00'),
            'checkOut' => $this->iso('2019-03-14 12:00'),       // lands inside the neighbour
            'day' => self::TODAY,
        ]);

        $this->assertSame(409, $status, json_encode($body));
        $this->assertSame('conflict', $body['error']['code']);
        $this->assertSame((string) $neighbour->getId(), $body['error']['fields']['overlap']);
        $this->assertSame($before, $this->row($movable), 'the refused edit left the row where it was');
    }

    // ---------------------------------------------------------------- delete

    public function test_delete_removes_the_row_and_answers_the_day(): void
    {
        $person = $this->user('Delete Person');
        $gone = $this->scan($person, '2019-03-14 09:00', '2019-03-14 17:00');
        $kept = $this->scan($person, '2019-03-14 18:00', '2019-03-14 19:00');
        $goneId = $gone->getId();

        [$status, $body] = $this->delete($gone, self::TODAY);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('deleted', $body['result']);
        $this->assertNull($this->row($goneId), 'the row is gone from the table (a hard delete)');
        $this->assertNotNull($this->row($kept), 'only that row went');
        $this->assertSame(self::TODAY, $body['day']['key']);
        $rows = $this->rowsById($body);
        $this->assertArrayNotHasKey($goneId, $rows, 'the refreshed day no longer lists it');
        $this->assertArrayHasKey($kept->getId(), $rows);

        // Deleting it again is a miss, not a 500.
        [$status, $body] = $this->delete($goneId, self::TODAY);
        $this->assertSame(404, $status);
        $this->assertSame('not_found', $body['error']['code']);
    }

    // ---------------------------------------------------------------- open rows

    public function test_editing_and_deleting_an_open_row_works(): void
    {
        // An anchor earlier than any edited/deleted row keeps the day-range floor fixed (deleting the earliest scan
        // would otherwise raise `min` and push an older viewed day out of range onto today).
        $this->scan($this->user('Anchor'), '2019-03-10 09:00', '2019-03-10 10:00', 1.0);
        $person = $this->user('Open Person');
        $onShift = $this->scan($person, '2019-03-14 08:00', null);           // open, checked in today -> on_shift
        $forgotten = $this->scan($person, '2019-03-13 08:00', null);         // open, a past day -> no_checkout

        // Closing an open on-shift row from the attendance page is an ordinary edit.
        [$status, $body] = $this->edit($onShift, [
            'checkIn' => $this->iso('2019-03-14 08:00'),
            'checkOut' => $this->iso('2019-03-14 12:00'),
            'day' => self::TODAY,
        ]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame($this->epoch('2019-03-14 12:00'), (int) $this->row($onShift)['check_out']);

        // A forgotten (no-checkout) row on a past day is deletable.
        $forgottenId = $forgotten->getId();
        [$status, $body] = $this->delete($forgotten, '2019-03-13');
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('deleted', $body['result']);
        $this->assertNull($this->row($forgottenId));
        $this->assertSame('2019-03-13', $body['day']['key']);
    }

    // ---------------------------------------------------------------- the viewed day

    public function test_a_bad_or_missing_day_opens_today_and_never_422s(): void
    {
        $person = $this->user('Day Person');
        $scan = $this->scan($person, '2019-03-14 09:00', '2019-03-14 11:00');
        $okTimes = ['checkIn' => $this->iso('2019-03-14 10:00'), 'checkOut' => $this->iso('2019-03-14 12:00')];

        // No day in the body at all -> the write succeeds and the answer opens on today.
        [$status, $body] = $this->edit($scan, $okTimes);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(self::TODAY, $body['day']['key']);

        // A garbled day -> today too, still not a 422.
        [$status, $body] = $this->edit($scan, $okTimes + ['day' => 'not-a-day']);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(self::TODAY, $body['day']['key']);

        // On delete the day rides in the query string; a garbled one opens today.
        [$status, $body] = $this->delete($scan, 'xx/yy/zz');
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('deleted', $body['result']);
        $this->assertSame(self::TODAY, $body['day']['key']);
    }

    // ---------------------------------------------------------------- the serializer's raw instants

    public function test_rows_carry_the_raw_wall_time_the_edit_dialog_prefills_from(): void
    {
        $person = $this->user('Wall Person');
        $closed = $this->scan($person, '2019-03-14 09:05', '2019-03-14 17:30');
        $open = $this->scan($person, '2019-03-14 08:00', null);

        // Read the day through a plain edit answer (the payload builder the page and every write share).
        [$status, $body] = $this->edit($closed, [
            'checkIn' => $this->iso('2019-03-14 09:05'),
            'checkOut' => $this->iso('2019-03-14 17:30'),
            'day' => self::TODAY,
        ]);
        $this->assertSame(200, $status, json_encode($body));
        $rows = $this->rowsById($body);

        // Athens wall time, YYYY-MM-DDTHH:MM:SS, NO offset; open shift -> checkOutAt null.
        $this->assertSame('2019-03-14T09:05:00', $rows[$closed->getId()]['checkInAt']);
        $this->assertSame('2019-03-14T17:30:00', $rows[$closed->getId()]['checkOutAt']);
        $this->assertSame('2019-03-14T08:00:00', $rows[$open->getId()]['checkInAt']);
        $this->assertNull($rows[$open->getId()]['checkOutAt'], 'an open shift has no check-out to prefill');
        // Existing display fields are untouched.
        $this->assertSame('09:05', $rows[$closed->getId()]['inAt']);
        $this->assertSame('17:30', $rows[$closed->getId()]['outAt']);
    }

    // ---------------------------------------------------------------- the lock

    /** @return list<string> the advisory locks this backend holds, as "classid:objid" */
    private function heldLocks(): array
    {
        return $this->em->getConnection()->fetchFirstColumn(
            'SELECT classid || \':\' || objid FROM pg_locks WHERE locktype = \'advisory\' AND objsubid = 2 AND pid = pg_backend_pid() ORDER BY 1'
        );
    }

    private function lockKey(int $personId): string
    {
        return HoursSupport::LOCK_NAMESPACE . ':' . $personId;
    }

    public function test_each_write_takes_the_lock_on_the_shifts_person(): void
    {
        $edited = $this->user('Edited Person');
        $deleted = $this->user('Deleted Person');
        $bystander = $this->user('Bystander');
        $editScan = $this->scan($edited, '2019-03-14 09:00', '2019-03-14 17:00');
        $deleteScan = $this->scan($deleted, '2019-03-14 09:00', '2019-03-14 17:00');
        $this->assertSame([], $this->heldLocks(), 'no lock held before any write (a fixture insert takes none)');

        // Each write locks (NAMESPACE, the SHIFT's person) - not the session user (send() sets a throwaway manager).
        $this->edit($editScan, ['checkIn' => $this->iso('2019-03-14 10:00'), 'checkOut' => $this->iso('2019-03-14 18:00'), 'day' => self::TODAY]);
        $this->delete($deleteScan, self::TODAY);

        $held = $this->heldLocks();
        $expected = [$this->lockKey($edited->getId()), $this->lockKey($deleted->getId())];
        sort($held);
        sort($expected);
        $this->assertSame($expected, $held, 'edit and delete each took exactly their shift-person\'s lock; the bystander\'s was never taken');
        $this->assertNotContains($this->lockKey($bystander->getId()), $held);
    }

    // ---------------------------------------------------------------- through the real middleware

    private function webmaster(): User
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => 'webmaster'])
            ?? StaffEntitiesTest::makeRole($this->em, 'webmaster', 'Webmaster');

        return $this->user('Web Master', 0.0, [$role]);
    }

    public function test_the_routes_run_through_the_real_middleware(): void
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $this->container);
        $person = $this->user('Routed Person');
        $scan = $this->scan($person, '2019-03-14 09:00', '2019-03-14 17:00');
        $scanId = $scan->getId();
        $_SESSION['user'] = $this->webmaster();
        $call = function (string $method, string $path, ?array $body, bool $header = true) use ($app) {
            $request = (new ServerRequestFactory())->createServerRequest($method, $path);
            if ($header) {
                $request = $request->withHeader('X-Requested-With', 'XMLHttpRequest');
            }
            if ($body !== null) {
                $request = $request->withParsedBody($body);
            }

            return $app->handle($request);
        };
        $times = ['checkIn' => $this->iso('2019-03-14 08:00'), 'checkOut' => $this->iso('2019-03-14 16:00'), 'day' => self::TODAY];

        // A write without the AJAX header is refused before the action runs (the Authentication middleware).
        foreach ([['PUT', "/admin/api/attendance/entries/{$scan->getId()}"], ['DELETE', "/admin/api/attendance/entries/{$scan->getId()}"]] as [$method, $path]) {
            $this->assertSame(403, $call($method, $path, $times, false)->getStatusCode(), "$method $path");
        }
        $this->assertNotNull($this->row($scan));

        $response = $call('PUT', "/admin/api/attendance/entries/{$scan->getId()}", $times);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('edited', json_decode((string) $response->getBody(), true)['result']);
        $this->assertSame($this->epoch('2019-03-14 08:00'), (int) $this->row($scan)['check_in']);

        $response = $call('DELETE', "/admin/api/attendance/entries/{$scan->getId()}?day=" . self::TODAY, null);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull($this->row($scanId));

        // The route patterns only take digits.
        $this->expectException(\Slim\Exception\HttpNotFoundException::class);
        $call('DELETE', '/admin/api/attendance/entries/abc', null);
    }
}
