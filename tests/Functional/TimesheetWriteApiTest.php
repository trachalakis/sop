<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Timesheets\AddEntry;
use Application\Actions\Admin\Api\Timesheets\DeleteEntry;
use Application\Actions\Admin\Api\Timesheets\EditEntry;
use Application\Actions\Admin\Api\Timesheets\TimesheetWriter;
use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Actions\UsersApp\Api\ToggleShift;
use DateTime;
use DateTimeImmutable;
use DI\Container;
use DI\ContainerBuilder;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Role;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;
use Tests\Support\QueryLog;

/**
 * The manager-facing writes of recorded shifts (spec 2026-11-03-timesheets-page §1.4/§1.5): add, edit, delete.
 *
 * Every write runs on an INJECTED clock (NOW = 2026-11-15 12:00 Athens, a Sunday), so "future" and "today" are exact.
 * Fixtures keep the populations that the rules distinguish APART, so a rule cannot pass by satisfying the wrong one:
 *  - a CLOSED neighbour and an OPEN neighbour are never the same row, and each test that proves an open one does not
 *    block builds the same window with a closed one that does;
 *  - the person under edit and a second person have the same hours on the same days (a clash must not cross people);
 *  - the pre-existing overlap sits between two entries that are NOT the one being saved.
 * Three rates are in play in the add test (a row's old snapshot, the person's current one, and 0).
 */
final class TimesheetWriteApiTest extends DatabaseTestCase
{
    private const NOW = '2026-11-15 12:00:00';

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

    private function user(string $name, float $rate = 15.0, array $roles = []): User
    {
        $user = new User(true, 'tsw-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, $rate, $roles);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function role(string $name): Role
    {
        return StaffEntitiesTest::makeRole($this->em, $name . '-' . bin2hex(random_bytes(3)), 'Timesheet role');
    }

    private function scan(User $user, string $in, ?string $out, float $rate = 15.0, ?array $roles = null): Scan
    {
        $user = $this->em->getRepository(User::class)->find($user->getId());
        $scan = new Scan($rate, $this->at($in), $out === null ? null : $this->at($out), $user, $roles);
        $this->em->persist($scan);
        $this->em->flush();

        return $scan;
    }

    /** @return array{0: int, 1: array} */
    private function send(string $actionClass, string $method, array $args, mixed $body, ?Container $container = null, ?callable $clock = null): array
    {
        $this->em->clear();                     // a request starts with an empty unit of work
        $_SESSION['user'] = $this->user('Manager ' . bin2hex(random_bytes(3)));     // never the person written to
        $request = (new ServerRequestFactory())->createServerRequest($method, '/admin/api/timesheets');
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $action = ($container ?? $this->container)->make($actionClass, ['clock' => $clock ?? fn(): DateTimeImmutable => $this->now()]);
        $response = $action($request, new Response(), $args);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function add(User $person, mixed $body): array
    {
        return $this->send(AddEntry::class, 'POST', ['personId' => (string) $person->getId()], $body);
    }

    private function edit(Scan|int $scan, mixed $body): array
    {
        return $this->send(EditEntry::class, 'PUT', ['scanId' => (string) ($scan instanceof Scan ? $scan->getId() : $scan)], $body);
    }

    private function delete(Scan|int $scan): array
    {
        return $this->send(DeleteEntry::class, 'DELETE', ['scanId' => (string) ($scan instanceof Scan ? $scan->getId() : $scan)], null);
    }

    private function iso(string $athensWall): string
    {
        return $this->at($athensWall)->format('c');
    }

    /** @return list<array<string, mixed>> every scan of the user, oldest id first, instants as epoch seconds */
    private function rows(User|int $user): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, user_id, EXTRACT(EPOCH FROM check_in)::bigint AS check_in, EXTRACT(EPOCH FROM check_out)::bigint AS check_out,
                    hourly_rate, roles
             FROM scans WHERE user_id = ? ORDER BY id',
            [$user instanceof User ? $user->getId() : $user]
        );
    }

    private function row(Scan|int $scan): ?array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT id, user_id, EXTRACT(EPOCH FROM check_in)::bigint AS check_in, EXTRACT(EPOCH FROM check_out)::bigint AS check_out,
                    hourly_rate, roles
             FROM scans WHERE id = ?',
            [$scan instanceof Scan ? $scan->getId() : $scan]
        );

        return $row === false ? null : $row;
    }

    private function totalScans(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM scans');
    }

    /** @return array<string, array> the payload's shifts keyed by the check-in's date and time */
    private function shiftsByIn(array $payload): array
    {
        $out = [];
        foreach ($payload['days'] as $day) {
            foreach ($day['shifts'] as $shift) {
                $out[substr($shift['in'], 0, 16)] = $shift;
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- the three writes

    public function test_add_creates_a_scan_with_current_rate_and_roles(): void
    {
        $waiter = $this->role('waiter');
        $cook = $this->role('cook');
        // Three rates: the person earns 17.5 now, an older row carries 6.0, and a colleague earns 22.0.
        $person = $this->user('Add Person', 17.5, [$waiter, $cook]);
        $this->scan($person, '2026-11-01 09:00', '2026-11-01 13:00', 6.0, ['old-role']);
        $colleague = $this->user('Add Colleague', 22.0, [$waiter]);
        $before = $this->totalScans();

        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 09:00'), 'checkOut' => $this->iso('2026-11-03 17:30')]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('added', $body['result']);
        $this->assertSame($before + 1, $this->totalScans());
        $rows = $this->rows($person);
        $this->assertCount(2, $rows);
        $new = $rows[1];
        $this->assertSame(17.5, (float) $new['hourly_rate'], 'the person\'s CURRENT rate, not the older row\'s 6.0 and not 0');
        $this->assertEqualsCanonicalizing([$waiter->getName(), $cook->getName()], json_decode($new['roles'], true), 'current role names, not the older row\'s');
        $this->assertSame($this->epoch('2026-11-03 09:00'), (int) $new['check_in']);
        $this->assertSame($this->epoch('2026-11-03 17:30'), (int) $new['check_out']);
        $this->assertSame((int) $new['id'], $body['entryId']);
        $this->assertSame([], $this->rows($colleague), 'nobody else gained a row');

        // The answer is the person's refreshed page for the entry's month.
        $this->assertSame($person->getId(), $body['person']['id']);
        $this->assertSame('2026-11', $body['month']['key']);
        $shift = $this->shiftsByIn($body)['2026-11-03T09:00'];
        $this->assertSame(510, $shift['minutes']);
        $this->assertEquals(148.75, $shift['pay'], '8.5 h at the 17.5 snapshot');
        $this->assertSame(['pay' => 148.75 + 24.0, 'minutes' => 510 + 240], ['pay' => $body['kpis']['pay'], 'minutes' => $body['kpis']['minutes']]);
    }

    public function test_add_with_no_checkout_is_an_open_entry(): void
    {
        $person = $this->user('Open Add', 12.0);

        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-15 08:00'), 'checkOut' => null]);

        $this->assertSame(200, $status, json_encode($body));
        $row = $this->rows($person)[0];
        $this->assertNull($row['check_out']);
        $this->assertSame(12.0, (float) $row['hourly_rate']);
        $shift = $this->shiftsByIn($body)['2026-11-15T08:00'];
        $this->assertTrue($shift['open']);
        $this->assertTrue($shift['onShift'], 'open with a check-in today');

        // '' is empty too.
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-14 08:00'), 'checkOut' => '']);
        $this->assertSame(200, $status);
        $this->assertCount(2, $this->rows($person), 'a manager may leave a second open entry');
    }

    public function test_edit_sets_the_times_and_nothing_else(): void
    {
        $role = $this->role('waiter');
        $person = $this->user('Edit Person', 20.0, [$role]);         // earns 20 now
        $scan = $this->scan($person, '2026-11-03 09:00', '2026-11-03 17:00', 6.0, ['snap-role']);
        $untouched = $this->scan($person, '2026-11-05 09:00', '2026-11-05 11:00', 7.0, ['other']);
        $other = $this->user('Edit Other', 30.0);
        $otherScan = $this->scan($other, '2026-11-03 09:00', '2026-11-03 17:00', 9.0);
        $before = $this->totalScans();
        $untouchedBefore = $this->row($untouched);
        $otherBefore = $this->row($otherScan);

        // A shift moved by an hour overlaps its OWN old interval: the subject must never clash with itself.
        [$status, $body] = $this->edit($scan, ['checkIn' => $this->iso('2026-11-03 10:00'), 'checkOut' => $this->iso('2026-11-03 18:00')]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('edited', $body['result']);
        $this->assertSame($before, $this->totalScans());
        $row = $this->row($scan);
        $this->assertSame($this->epoch('2026-11-03 10:00'), (int) $row['check_in']);
        $this->assertSame($this->epoch('2026-11-03 18:00'), (int) $row['check_out']);
        $this->assertSame(6.0, (float) $row['hourly_rate'], 'the snapshotted rate stays');
        $this->assertSame(['snap-role'], json_decode($row['roles'], true), 'the snapshotted roles stay');
        $this->assertSame($person->getId(), (int) $row['user_id']);
        $this->assertSame($untouchedBefore, $this->row($untouched));
        $this->assertSame($otherBefore, $this->row($otherScan));
        $this->assertSame($person->getId(), $body['person']['id'], 'the answer is the entry\'s person, not the manager');
        $this->assertEquals(48.0 + 14.0, $body['kpis']['pay'], '8 h at 6.0 + 2 h at 7.0');

        // Closing an open entry and re-opening a closed one are edits too.
        $open = $this->scan($person, '2026-11-08 09:00', null, 6.5);
        [$status] = $this->edit($open, ['checkIn' => $this->iso('2026-11-08 09:00'), 'checkOut' => $this->iso('2026-11-08 12:00')]);
        $this->assertSame(200, $status);
        $this->assertSame($this->epoch('2026-11-08 12:00'), (int) $this->row($open)['check_out']);
        [$status] = $this->edit($open, ['checkIn' => $this->iso('2026-11-08 09:00'), 'checkOut' => null]);
        $this->assertSame(200, $status);
        $this->assertNull($this->row($open)['check_out']);
    }

    public function test_a_write_answers_the_month_the_entry_sits_in(): void
    {
        $person = $this->user('Month Person');
        $scan = $this->scan($person, '2026-11-03 09:00', '2026-11-03 17:00');

        // Moving an entry into October answers October, not the month it left.
        [$status, $body] = $this->edit($scan, ['checkIn' => $this->iso('2026-10-28 09:00'), 'checkOut' => $this->iso('2026-10-28 17:00')]);
        $this->assertSame(200, $status);
        $this->assertSame('2026-10', $body['month']['key']);
        $this->assertArrayHasKey('2026-10-28T09:00', $this->shiftsByIn($body));
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-10-29 09:00'), 'checkOut' => $this->iso('2026-10-29 10:00')]);
        $this->assertSame('2026-10', $body['month']['key']);
        // Deleting answers the month the deleted entry was in.
        [$status, $body] = $this->delete($scan);
        $this->assertSame(200, $status);
        $this->assertSame('2026-10', $body['month']['key']);
        $this->assertSame(60, $body['kpis']['minutes']);
    }

    public function test_delete_removes_the_row_from_the_database(): void
    {
        $person = $this->user('Delete Person', 15.0);
        $gone = $this->scan($person, '2026-11-03 09:00', '2026-11-03 17:00', 15.0);
        $kept = $this->scan($person, '2026-11-04 09:00', '2026-11-04 12:00', 15.0);
        $goneId = $gone->getId();
        $before = $this->totalScans();

        [$status, $body] = $this->delete($gone);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('deleted', $body['result']);
        $this->assertNull($this->row($goneId), 'the row is not in the table any more');
        $this->em->clear();
        $this->assertNull($this->em->find(Scan::class, $goneId), 're-finding it through the ORM answers null');
        $this->assertSame($before - 1, $this->totalScans());
        $this->assertNotNull($this->row($kept), 'only that row went');
        $this->assertSame($person->getId(), $body['person']['id']);
        $this->assertArrayNotHasKey('2026-11-03T09:00', $this->shiftsByIn($body), 'the refreshed page no longer lists it');
        $this->assertArrayHasKey('2026-11-04T09:00', $this->shiftsByIn($body));
        $this->assertSame(180, $body['kpis']['minutes']);

        // Deleting it again is a miss, not a 500.
        [$status, $body] = $this->delete($goneId);
        $this->assertSame(404, $status);
        $this->assertSame('not_found', $body['error']['code']);
    }

    // ---------------------------------------------------------------- overlap

    public function test_overlap_with_a_closed_shift_is_409_and_writes_nothing(): void
    {
        $person = $this->user('Overlap Person');
        $closed = $this->scan($person, '2026-11-03 09:00', '2026-11-03 13:00');
        $lateNight = $this->scan($person, '2026-11-04 01:00', '2026-11-04 05:00');
        $movable = $this->scan($person, '2026-11-06 09:00', '2026-11-06 10:00');
        // A colleague with the very same hours: a clash must not cross people.
        $colleague = $this->user('Overlap Colleague');
        $this->scan($colleague, '2026-11-03 09:00', '2026-11-03 13:00');
        $this->scan($colleague, '2026-11-04 01:00', '2026-11-04 05:00');
        $before = $this->rows($person);
        $total = $this->totalScans();

        // Plain overlap, partial overlap at either end, and containment, each as an add.
        foreach ([['12:00', '16:00'], ['07:00', '10:00'], ['10:00', '11:00'], ['08:00', '14:00']] as [$a, $b]) {
            [$status, $body] = $this->add($person, ['checkIn' => $this->iso("2026-11-03 $a"), 'checkOut' => $this->iso("2026-11-03 $b")]);
            $this->assertSame(409, $status, "$a-$b: " . json_encode($body));
            $this->assertSame('conflict', $body['error']['code']);
            $this->assertSame((string) $closed->getId(), $body['error']['fields']['overlap'], 'the clash is named');
            $this->assertStringContainsString('09:00-13:00', $body['error']['message']);
        }
        // 22:00 -> 02:00 (checked out "earlier" the same day, so it rolls) clashes with a 01:00 start NEXT day.
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 22:00'), 'checkOut' => $this->iso('2026-11-03 02:00')]);
        $this->assertSame(409, $status, json_encode($body));
        $this->assertSame((string) $lateNight->getId(), $body['error']['fields']['overlap']);
        // An edit into someone else's window is refused the same way, and leaves the row where it was.
        [$status, $body] = $this->edit($movable, ['checkIn' => $this->iso('2026-11-03 12:00'), 'checkOut' => $this->iso('2026-11-03 14:00')]);
        $this->assertSame(409, $status);
        $this->assertSame((string) $closed->getId(), $body['error']['fields']['overlap']);

        $this->assertSame($before, $this->rows($person), 'nothing was written');
        $this->assertSame($total, $this->totalScans());

        // The boundaries are half-open: ending where another starts, or starting where one ends, is fine.
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 13:00'), 'checkOut' => $this->iso('2026-11-03 15:00')]);
        $this->assertSame(200, $status, 'starts exactly when the other ends');
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 06:00'), 'checkOut' => $this->iso('2026-11-03 09:00')]);
        $this->assertSame(200, $status, 'ends exactly when the other starts');
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 20:00'), 'checkOut' => $this->iso('2026-11-04 01:00')]);
        $this->assertSame(200, $status, 'a midnight crossing that ends where the 01:00 shift starts');
        // And the colleague's identical hours never blocked anything above: they are a different person.
        [$status] = $this->add($colleague, ['checkIn' => $this->iso('2026-11-03 15:00'), 'checkOut' => $this->iso('2026-11-03 16:00')]);
        $this->assertSame(200, $status);
    }

    public function test_an_open_entry_neither_blocks_nor_is_blocked(): void
    {
        // Same window, two neighbours: a CLOSED 08:00-12:00 on the 3rd, an OPEN one from 08:00 on the 5th.
        $person = $this->user('Open Neighbour');
        $closed = $this->scan($person, '2026-11-03 08:00', '2026-11-03 12:00');
        $open = $this->scan($person, '2026-11-05 08:00', null);

        // Same proposal on both days: 09:00-11:00. The closed neighbour blocks it; the open one (which would cover
        // 08:00 -> forever if it counted) does not.
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 09:00'), 'checkOut' => $this->iso('2026-11-03 11:00')]);
        $this->assertSame(409, $status, 'the closed neighbour blocks');
        $this->assertSame((string) $closed->getId(), $body['error']['fields']['overlap']);
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-05 09:00'), 'checkOut' => $this->iso('2026-11-05 11:00')]);
        $this->assertSame(200, $status, 'the open neighbour does not block: ' . json_encode($body));
        // Nor does it block a shift that starts long after it, or one that ends before it.
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-07 09:00'), 'checkOut' => $this->iso('2026-11-07 11:00')]);
        $this->assertSame(200, $status);

        // An open SUBJECT is not blocked either: a closed 09:00-13:00 sits right under the open check-in below.
        $this->scan($person, '2026-11-09 09:00', '2026-11-09 13:00');
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-09 10:00'), 'checkOut' => null]);
        $this->assertSame(200, $status, 'an open entry is never checked against closed ones');
        // ... and editing the existing open one onto that same hour is allowed too.
        [$status] = $this->edit($open, ['checkIn' => $this->iso('2026-11-09 11:00'), 'checkOut' => null]);
        $this->assertSame(200, $status);
        // A second open entry beside an open one: the manager may.
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-09 11:30'), 'checkOut' => null]);
        $this->assertSame(200, $status);
    }

    public function test_a_pre_existing_overlap_does_not_block_editing_a_third_entry(): void
    {
        $person = $this->user('Pre Existing');
        $a = $this->scan($person, '2026-11-03 09:00', '2026-11-03 13:00');
        $b = $this->scan($person, '2026-11-03 11:00', '2026-11-03 15:00');      // overlaps A already
        $c = $this->scan($person, '2026-11-03 18:00', '2026-11-03 20:00');      // clear of both

        // The third entry saves, and a brand-new one saves, despite A and B overlapping each other.
        [$status, $body] = $this->edit($c, ['checkIn' => $this->iso('2026-11-03 19:00'), 'checkOut' => $this->iso('2026-11-03 21:00')]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame($this->epoch('2026-11-03 21:00'), (int) $this->row($c)['check_out']);
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 22:00'), 'checkOut' => $this->iso('2026-11-03 23:00')]);
        $this->assertSame(200, $status);

        // But the subject IS checked: moving A within B's window is refused, and moving it clear is allowed (repair).
        [$status, $body] = $this->edit($a, ['checkIn' => $this->iso('2026-11-03 09:30'), 'checkOut' => $this->iso('2026-11-03 13:30')]);
        $this->assertSame(409, $status);
        $this->assertSame((string) $b->getId(), $body['error']['fields']['overlap']);
        [$status] = $this->edit($a, ['checkIn' => $this->iso('2026-11-03 08:00'), 'checkOut' => $this->iso('2026-11-03 10:00')]);
        $this->assertSame(200, $status, 'the repair is possible');
        // Deleting either side of the overlap is always possible.
        [$status] = $this->delete($b);
        $this->assertSame(200, $status);
    }

    // ---------------------------------------------------------------- span and roll-over

    public function test_over_16h_is_422_but_12h_and_1h_save_and_stay_flagged(): void
    {
        $person = $this->user('Span Person');
        $before = $this->rows($person);

        // 16 h 01 min: refused, on the check-out, writing nothing.
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 06:00'), 'checkOut' => $this->iso('2026-11-03 22:01')]);
        $this->assertSame(422, $status);
        $this->assertSame('validation', $body['error']['code']);
        $this->assertArrayHasKey('checkOut', $body['error']['fields']);
        $this->assertSame($before, $this->rows($person));
        // 16 h exactly is allowed. 13 h and 59 min are allowed and flagged.
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 06:00'), 'checkOut' => $this->iso('2026-11-03 22:00')]);
        $this->assertSame(200, $status, '16 h exactly');
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-05 06:00'), 'checkOut' => $this->iso('2026-11-05 19:00')]);
        $this->assertSame(200, $status, '13 h');
        $this->assertSame('over12', $this->shiftsByIn($body)['2026-11-05T06:00']['flag']);
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-07 06:00'), 'checkOut' => $this->iso('2026-11-07 06:59')]);
        $this->assertSame(200, $status, '59 min');
        $this->assertSame('under1', $this->shiftsByIn($body)['2026-11-07T06:00']['flag']);
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-09 06:00'), 'checkOut' => $this->iso('2026-11-09 18:00')]);
        $this->assertSame(200, $status, '12 h exactly');
        $this->assertNull($this->shiftsByIn($body)['2026-11-09T06:00']['flag'], '12 h is not over 12 h');
        $this->assertSame(3, $body['kpis']['needsLook'], 'the 13 h and the 59 min entries stay in the count: the add did not hide them');

        // The same stop on an edit - applied to the NEW value.
        $scan = $this->scan($person, '2026-11-11 09:00', '2026-11-11 10:00');
        [$status] = $this->edit($scan, ['checkIn' => $this->iso('2026-11-11 09:00'), 'checkOut' => $this->iso('2026-11-12 02:00')]);
        $this->assertSame(422, $status, '17 h');
        $this->assertSame($this->epoch('2026-11-11 10:00'), (int) $this->row($scan)['check_out']);

        // Pure rule, at the second: the limit is inclusive.
        $in = $this->at('2026-11-20 00:00');
        $this->assertNull(TimesheetWriter::validate(null, $in, $this->at('2026-11-20 16:00:00'), []));
        $this->assertSame(422, TimesheetWriter::validate(null, $in, $this->at('2026-11-20 16:00:01'), [])?->status);
    }

    public function test_checkout_at_or_before_checkin_stores_as_next_day(): void
    {
        $person = $this->user('Roll Person');

        // 22:00 -> 02:00 with both on the same date: the check-out is the next day's 02:00.
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 22:00'), 'checkOut' => $this->iso('2026-11-03 02:00')]);
        $this->assertSame(200, $status, json_encode($body));
        $row = $this->rows($person)[0];
        $this->assertSame($this->epoch('2026-11-04 02:00'), (int) $row['check_out']);
        $this->assertSame($this->epoch('2026-11-03 22:00'), (int) $row['check_in']);
        $this->assertSame(240, $this->shiftsByIn($body)['2026-11-03T22:00']['minutes']);

        // A check-out ONE MINUTE after is a plain same-day shift: nothing rolls.
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-06 10:00'), 'checkOut' => $this->iso('2026-11-06 10:01')]);
        $this->assertSame(200, $status);
        $this->assertSame($this->epoch('2026-11-06 10:01'), (int) $this->rows($person)[1]['check_out']);

        // Rolling lands in the same place on an edit.
        $scan = $this->scan($person, '2026-11-08 09:00', '2026-11-08 12:00');
        [$status] = $this->edit($scan, ['checkIn' => $this->iso('2026-11-08 23:00'), 'checkOut' => $this->iso('2026-11-08 03:00')]);
        $this->assertSame(200, $status);
        $this->assertSame($this->epoch('2026-11-09 03:00'), (int) $this->row($scan)['check_out']);

        // Equal times are 24 h after the roll, and that is over the limit; the roll does not rescue them.
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-12 10:00'), 'checkOut' => $this->iso('2026-11-12 10:00')]);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('checkOut', $body['error']['fields']);
        $this->assertStringContainsString('16', $body['error']['message'], 'refused as 24 h (it rolled), not as a zero-length shift');
        // 21:00 -> 21:00 is the same story; 22:00 -> 21:00 rolls to 23 h and is refused too.
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-12 22:00'), 'checkOut' => $this->iso('2026-11-12 21:00')]);
        $this->assertSame(422, $status);
        // A check-out a whole day BEFORE is not a midnight crossing: one roll still leaves it at or before the check-in.
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-12 22:00'), 'checkOut' => $this->iso('2026-11-11 21:00')]);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('checkOut', $body['error']['fields']);

        // Across the clock change (Athens leaves summer time on 2026-10-25) the roll is a wall-clock day and the
        // span is REAL time: 22:00 EEST -> 05:00 EET is 8 h, not 7.
        [$in, $out] = TimesheetWriter::parse(['checkIn' => '2026-10-24T22:00:00+03:00', 'checkOut' => '2026-10-24T05:00:00+03:00']);
        $this->assertSame(8 * 3600, $out->getTimestamp() - $in->getTimestamp());
        $this->assertSame('Europe/Athens', $in->getTimezone()->getName());
    }

    // ---------------------------------------------------------------- repair of the live typos

    public function test_an_out_of_bounds_entry_is_editable_toward_a_valid_value(): void
    {
        $person = $this->user('Typo Person');
        $inverted = $this->scan($person, '2026-11-03 17:00', '2026-11-03 09:00');        // checked out before it started
        $long = $this->scan($person, '2026-11-05 08:00', '2026-11-07 08:00');            // 48 h
        $future = $this->scan($person, '2026-11-14 09:00', '2028-11-14 17:00');          // typo in the year
        $stranded = $this->scan($person, '2026-11-10 09:00', null);                      // forgotten open shift

        // None of them is itself refused for being wrong: the stop looks at the NEW value only.
        [$status, $body] = $this->edit($inverted, ['checkIn' => $this->iso('2026-11-03 09:00'), 'checkOut' => $this->iso('2026-11-03 17:00')]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame($this->epoch('2026-11-03 17:00'), (int) $this->row($inverted)['check_out']);
        [$status, $body] = $this->edit($long, ['checkIn' => $this->iso('2026-11-05 08:00'), 'checkOut' => $this->iso('2026-11-05 16:00')]);
        $this->assertSame(200, $status, json_encode($body));
        [$status, $body] = $this->edit($future, ['checkIn' => $this->iso('2026-11-14 09:00'), 'checkOut' => $this->iso('2026-11-14 17:00')]);
        $this->assertSame(200, $status, json_encode($body));
        [$status, $body] = $this->edit($stranded, ['checkIn' => $this->iso('2026-11-10 09:00'), 'checkOut' => $this->iso('2026-11-10 15:00')]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(0, $body['kpis']['needsLook'], 'all four typos are repaired: nothing is left to look at');
        $this->assertCount(4, array_filter($this->rows($person), fn($r) => $r['check_out'] !== null));

        // Correcting toward ANOTHER invalid value is still refused (the new value is what is judged).
        $bad = $this->scan($person, '2026-11-17 17:00', '2026-11-17 09:00');
        [$status] = $this->edit($bad, ['checkIn' => $this->iso('2026-11-17 06:00'), 'checkOut' => $this->iso('2026-11-17 23:00')]);
        $this->assertSame(422, $status);
        // ... and an out-of-bounds entry is deletable as it stands.
        $future2 = $this->scan($person, '2026-11-20 09:00', '2028-11-20 17:00');
        $future2Id = $future2->getId();
        [$status] = $this->delete($future2);
        $this->assertSame(200, $status);
        $this->assertNull($this->row($future2Id));
    }

    public function test_a_neighbour_with_no_real_span_blocks_nothing_but_a_long_one_does(): void
    {
        $person = $this->user('Typo Neighbour');
        // An inverted row covers no time: a shift around its two wall times (11:30 and 10:30 sit INSIDE the proposal,
        // so the candidate query returns it) is not "overlapping" anything.
        $this->scan($person, '2026-11-03 11:30', '2026-11-03 10:30');
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-03 10:00'), 'checkOut' => $this->iso('2026-11-03 12:00')]);
        $this->assertSame(200, $status, json_encode($body));

        // A 48 h typo DOES cover real time: a shift inside it is refused, naming it, and the repair is on its own row.
        $long = $this->scan($person, '2026-11-05 08:00', '2026-11-07 08:00');
        [$status, $body] = $this->add($person, ['checkIn' => $this->iso('2026-11-06 10:00'), 'checkOut' => $this->iso('2026-11-06 12:00')]);
        $this->assertSame(409, $status);
        $this->assertSame((string) $long->getId(), $body['error']['fields']['overlap']);
        [$status] = $this->edit($long, ['checkIn' => $this->iso('2026-11-05 08:00'), 'checkOut' => $this->iso('2026-11-05 16:00')]);
        $this->assertSame(200, $status);
        [$status] = $this->add($person, ['checkIn' => $this->iso('2026-11-06 10:00'), 'checkOut' => $this->iso('2026-11-06 12:00')]);
        $this->assertSame(200, $status, 'and now the way is clear');
    }

    public function test_the_overlap_rule_itself_does_not_lean_on_the_candidate_query(): void
    {
        // validate() is handed whatever candidates it is given, so each rule is pinned on the rule, not on the SQL
        // prefilter that happens to send it fewer rows.
        $person = $this->user('Rule Person');
        $closed = $this->scan($person, '2026-11-03 09:00', '2026-11-03 13:00');
        $open = $this->scan($person, '2026-11-03 08:00', null);
        $inverted = $this->scan($person, '2026-11-03 11:30', '2026-11-03 10:30');
        $at = fn(string $w): DateTime => $this->at("2026-11-03 $w");
        $all = [$closed, $open, $inverted];

        $this->assertNull(TimesheetWriter::validate(null, $at('13:00'), $at('15:00'), $all), 'starts where the closed one ends');
        $this->assertNull(TimesheetWriter::validate(null, $at('06:00'), $at('09:00'), $all), 'ends where the closed one starts');
        $this->assertSame(409, TimesheetWriter::validate(null, $at('12:59'), $at('15:00'), $all)?->status, 'one minute inside');
        $this->assertSame(409, TimesheetWriter::validate(null, $at('07:00'), $at('09:01'), $all)?->status);
        $this->assertNull(TimesheetWriter::validate(null, $at('10:00'), $at('12:00'), [$open, $inverted]), 'neither the open nor the span-less one blocks');
        $this->assertNull(TimesheetWriter::validate($closed, $at('09:30'), $at('13:30'), $all), 'the subject is never its own neighbour');
        $this->assertNull(TimesheetWriter::validate(null, $at('10:00'), null, $all), 'an open subject is not checked');
    }

    // ---------------------------------------------------------------- bad input

    public function test_an_unparseable_or_missing_time_is_422(): void
    {
        $person = $this->user('Bad Input');
        $scan = $this->scan($person, '2026-11-03 09:00', '2026-11-03 17:00');
        $rowBefore = $this->row($scan);
        $good = $this->iso('2026-11-04 09:00');

        $cases = [
            'no checkIn' => [['checkOut' => $good], 'checkIn'],
            'null checkIn' => [['checkIn' => null, 'checkOut' => $good], 'checkIn'],
            'empty checkIn' => [['checkIn' => '', 'checkOut' => $good], 'checkIn'],
            'garbage checkIn' => [['checkIn' => 'garbage', 'checkOut' => $good], 'checkIn'],
            'bare time' => [['checkIn' => '09:00', 'checkOut' => $good], 'checkIn'],
            'impossible date' => [['checkIn' => '2026-02-30T09:00:00+02:00', 'checkOut' => $good], 'checkIn'],
            'month 13' => [['checkIn' => '2026-13-01T09:00:00+02:00', 'checkOut' => $good], 'checkIn'],
            'hour 24' => [['checkIn' => '2026-11-03T24:00:00+02:00', 'checkOut' => $good], 'checkIn'],
            'minute 60' => [['checkIn' => '2026-11-03T10:60:00+02:00', 'checkOut' => $good], 'checkIn'],
            'trailing junk' => [['checkIn' => '2026-11-03T10:00:00+02:00 junk', 'checkOut' => $good], 'checkIn'],
            'a number' => [['checkIn' => 1793000000, 'checkOut' => $good], 'checkIn'],
            'an array' => [['checkIn' => ['2026-11-03T10:00:00'], 'checkOut' => $good], 'checkIn'],
            'year 1999' => [['checkIn' => '1999-11-03T10:00:00', 'checkOut' => null], 'checkIn'],
            'year 2101' => [['checkIn' => '2101-11-03T10:00:00', 'checkOut' => null], 'checkIn'],
            'checkOut key missing' => [['checkIn' => $good], 'checkOut'],
            'garbage checkOut' => [['checkIn' => $good, 'checkOut' => 'later'], 'checkOut'],
            'a number checkOut' => [['checkIn' => $good, 'checkOut' => 12], 'checkOut'],
            'false checkOut' => [['checkIn' => $good, 'checkOut' => false], 'checkOut'],
        ];
        foreach ($cases as $label => [$body, $field]) {
            foreach ([fn() => $this->add($person, $body), fn() => $this->edit($scan, $body)] as $i => $call) {
                [$status, $answer] = $call();
                $this->assertSame(422, $status, "$label (" . ($i === 0 ? 'add' : 'edit') . '): ' . json_encode($answer));
                $this->assertSame('validation', $answer['error']['code'], $label);
                $this->assertArrayHasKey($field, $answer['error']['fields'], $label);
            }
        }
        $both = $this->add($person, ['checkIn' => 'x', 'checkOut' => 'y']);
        $this->assertSame(['checkIn', 'checkOut'], array_keys($both[1]['error']['fields']), 'both bad keys are named at once');

        $this->assertSame($rowBefore, $this->row($scan), 'no refused edit moved the row');
        $this->assertCount(1, $this->rows($person), 'no refused add wrote a row');
    }

    public function test_an_offset_is_honoured_and_a_bare_time_is_athens(): void
    {
        $person = $this->user('Offset Person');

        // 07:00 UTC is 09:00 in Athens in November; the stored instant is the same either way.
        [$status] = $this->add($person, ['checkIn' => '2026-11-03T07:00:00Z', 'checkOut' => '2026-11-03T09:30:00.000Z']);
        $this->assertSame(200, $status);
        // No offset: Athens wall time (so 15:00 is 13:00 UTC).
        [$status] = $this->add($person, ['checkIn' => '2026-11-04T15:00', 'checkOut' => '2026-11-04T17:00:00']);
        $this->assertSame(200, $status);
        $rows = $this->rows($person);
        $this->assertSame($this->epoch('2026-11-03 09:00'), (int) $rows[0]['check_in']);
        $this->assertSame($this->epoch('2026-11-03 11:30'), (int) $rows[0]['check_out']);
        $this->assertSame(gmmktime(13, 0, 0, 11, 4, 2026), (int) $rows[1]['check_in']);
    }

    public function test_missing_things_are_404_and_a_non_object_body_is_400(): void
    {
        $person = $this->user('Missing Person');
        $scan = $this->scan($person, '2026-11-03 09:00', '2026-11-03 17:00');
        $body = ['checkIn' => $this->iso('2026-11-04 09:00'), 'checkOut' => null];
        $total = $this->totalScans();

        $this->assertSame(404, $this->send(AddEntry::class, 'POST', ['personId' => '2147483647'], $body)[0], 'no such person');
        $this->assertSame(404, $this->send(AddEntry::class, 'POST', ['personId' => '99999999999'], $body)[0], 'an id beyond int4 is a miss, not a Postgres error');
        $this->assertSame(404, $this->send(AddEntry::class, 'POST', ['personId' => '0'], $body)[0]);
        $this->assertSame(404, $this->send(EditEntry::class, 'PUT', ['scanId' => '2147483647'], $body)[0]);
        $this->assertSame(404, $this->send(EditEntry::class, 'PUT', ['scanId' => '99999999999'], $body)[0]);
        $this->assertSame(404, $this->send(DeleteEntry::class, 'DELETE', ['scanId' => '2147483647'], null)[0]);
        $this->assertSame(404, $this->send(DeleteEntry::class, 'DELETE', ['scanId' => 'abc'], null)[0]);

        $this->assertSame(400, $this->send(AddEntry::class, 'POST', ['personId' => (string) $person->getId()], null)[0]);
        $this->assertSame(400, $this->send(EditEntry::class, 'PUT', ['scanId' => (string) $scan->getId()], null)[0]);
        $this->assertSame($total, $this->totalScans());
        $this->assertNotNull($this->row($scan));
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

    public function test_a_manager_edit_and_a_concurrent_toggle_on_the_same_person_serialise(): void
    {
        $person = $this->user('Locked Person');
        $edited = $this->user('Edited Person');
        $deleted = $this->user('Deleted Person');
        $employee = $this->user('Toggling Employee');
        $bystander = $this->user('Bystander');
        $editedScan = $this->scan($edited, '2026-11-03 09:00', '2026-11-03 17:00');
        $deletedScan = $this->scan($deleted, '2026-11-03 09:00', '2026-11-03 17:00');
        $this->assertSame([], $this->heldLocks(), 'no lock held before any write (a fixture insert takes none)');

        // The employee's own toggle locks (NAMESPACE, employee) ...
        $_SESSION['user'] = $employee;
        $this->em->clear();
        $toggle = $this->container->make(ToggleShift::class, ['clock' => fn(): DateTimeImmutable => $this->now()]);
        $this->assertSame(200, $toggle((new ServerRequestFactory())->createServerRequest('POST', '/x'), new Response())->getStatusCode());
        $this->assertSame([$this->lockKey($employee->getId())], $this->heldLocks());

        // ... and each manager write locks the SAME shape of key, for the entry's person - not the session user
        // (send() sets a throwaway manager in the session) and not anyone else.
        $this->add($person, ['checkIn' => $this->iso('2026-11-03 09:00'), 'checkOut' => $this->iso('2026-11-03 10:00')]);
        $pair = [$this->lockKey($employee->getId()), $this->lockKey($person->getId())];
        sort($pair);
        $this->assertSame($pair, $this->heldLocks());
        $this->edit($editedScan, ['checkIn' => $this->iso('2026-11-03 10:00'), 'checkOut' => $this->iso('2026-11-03 18:00')]);
        $this->delete($deletedScan);
        $expected = array_map(fn(User $u): string => $this->lockKey($u->getId()), [$employee, $person, $edited, $deleted]);
        $held = $this->heldLocks();
        sort($expected);
        sort($held);
        $this->assertSame($expected, $held, 'add, edit and delete each took exactly their person\'s lock; the bystander\'s was never taken');

        // A second connection (another request) cannot take a person's lock while a write of theirs is open - it
        // would have to WAIT - but it takes anybody else's at once. The held mode is exclusive, so two writers
        // cannot hold it together.
        $second = DriverManager::getConnection($this->em->getConnection()->getParams());
        try {
            $second->beginTransaction();
            $busy = fn(int $id): bool => (bool) $second->fetchOne(
                'SELECT NOT pg_try_advisory_xact_lock(?::int, ?::int)',
                [HoursSupport::LOCK_NAMESPACE, $id]
            );
            $this->assertTrue($busy($edited->getId()), 'a toggle of the edited person would wait for the manager\'s save');
            $this->assertTrue($busy($employee->getId()), 'and a manager\'s save would wait for the employee\'s toggle: one key');
            $this->assertFalse($busy($bystander->getId()), 'someone else is never made to wait');
            $modes = $second->fetchFirstColumn(
                'SELECT mode FROM pg_locks WHERE locktype = \'advisory\' AND classid = ? AND objid = ? AND objsubid = 2 AND granted',
                [HoursSupport::LOCK_NAMESPACE, $edited->getId()]
            );
            $this->assertSame(['ExclusiveLock'], $modes);
            $second->rollBack();
        } finally {
            if ($second->isTransactionActive()) {
                $second->rollBack();
            }
            $second->close();
        }
    }

    public function test_the_lock_is_taken_first_inside_the_transaction_by_every_write(): void
    {
        $person = $this->user('Ordered Person');
        $editScan = $this->scan($person, '2026-11-03 09:00', '2026-11-03 17:00');
        $deleteScan = $this->scan($person, '2026-11-04 09:00', '2026-11-04 17:00');
        $okBody = ['checkIn' => $this->iso('2026-11-05 09:00'), 'checkOut' => $this->iso('2026-11-05 11:00')];

        $runs = [
            'add' => [AddEntry::class, 'POST', ['personId' => (string) $person->getId()], $okBody],
            'edit' => [EditEntry::class, 'PUT', ['scanId' => (string) $editScan->getId()], ['checkIn' => $this->iso('2026-11-03 10:00'), 'checkOut' => $this->iso('2026-11-03 18:00')]],
            'delete' => [DeleteEntry::class, 'DELETE', ['scanId' => (string) $deleteScan->getId()], null],
        ];
        foreach ($runs as $label => [$class, $method, $args, $body]) {
            $log = new QueryLog($this->em);
            $container = $this->loggingContainer($log);
            $clockRead = null;
            $clock = function () use ($log, &$clockRead): DateTimeImmutable {
                $clockRead = count($log->sql);
                $log->record('-- the clock is read');

                return $this->now();
            };
            [$status, $answer] = $this->send($class, $method, $args, $body, $container, $clock);
            $this->assertSame(200, $status, "$label: " . json_encode($answer));

            $lock = null;
            foreach ($log->sql as $i => $sql) {
                if ($lock === null && str_contains($sql, 'pg_advisory_xact_lock')) {
                    $lock = $i;
                }
            }
            $this->assertNotNull($lock, "$label takes pg_advisory_xact_lock:\n" . $log->dump());
            $this->assertSame('SELECT pg_advisory_xact_lock(?, ?)', $log->sql[$lock], "$label: the EXCLUSIVE form");
            $this->assertSame(2, $log->levels[$lock], "$label: INSIDE the transaction HoursSupport::write opened");
            $this->assertLessThan($clockRead, $lock, "$label: the one \$now is read after the lock");

            // Before the lock the only thing touched is the owner's id (edit/delete) - and nothing, for add.
            $before = array_values(array_filter(array_slice($log->sql, 0, $lock), fn(string $sql): bool => !str_starts_with($sql, 'SAVEPOINT')));
            if ($label === 'add') {
                $this->assertSame([], $before, "add reads nothing before the lock:\n" . $log->dump());
            } else {
                $this->assertCount(1, $before, "$label reads exactly one thing before the lock:\n" . $log->dump());
                $this->assertStringContainsString('SELECT user_id FROM scans WHERE id = ?', $before[0]);
            }
            // Every statement after it is inside the transaction, and the write itself is among them.
            $after = array_slice($log->sql, $lock + 1);
            $this->assertNotSame([], $after);
            foreach (array_keys($after) as $k) {
                $this->assertGreaterThanOrEqual(2, $log->levels[$lock + 1 + $k], "$label: $after[$k]");
            }
            $verb = ['add' => 'INSERT INTO scans', 'edit' => 'UPDATE scans', 'delete' => 'DELETE FROM scans'][$label];
            $writes = array_filter($after, fn(string $sql): bool => str_starts_with($sql, $verb));
            $this->assertCount(1, $writes, "$label writes once, after the lock:\n" . $log->dump());
            // The scan the edit/delete acts on is read after the lock, never before.
            if ($label !== 'add') {
                $reads = array_filter($log->sql, fn(string $sql): bool => str_contains($sql, 'FROM scans') && str_contains($sql, 'id = ?') && !str_contains($sql, 'user_id FROM'));
                $this->assertNotSame([], $reads, "$label loads the scan:\n" . $log->dump());
                $this->assertGreaterThan($lock, array_key_first($reads), "$label loads the scan after the lock");
            }
        }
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
        $scan = $this->scan($person, '2026-11-03 09:00', '2026-11-03 17:00');
        $scanId = $scan->getId();
        $_SESSION['user'] = $this->webmaster();
        $json = fn(string $method, string $path, ?array $body, bool $header = true) => (function () use ($app, $method, $path, $body, $header) {
            $request = (new ServerRequestFactory())->createServerRequest($method, $path);
            if ($header) {
                $request = $request->withHeader('X-Requested-With', 'XMLHttpRequest');
            }
            if ($body !== null) {
                $request = $request->withParsedBody($body);
            }

            return $app->handle($request);
        })();
        $times = ['checkIn' => $this->iso('2026-11-04 09:00'), 'checkOut' => $this->iso('2026-11-04 12:00')];

        // A write without the AJAX header is refused before the action runs, on all three verbs.
        foreach ([['POST', "/admin/api/timesheets/{$person->getId()}/entries"], ['PUT', "/admin/api/timesheets/entries/{$scan->getId()}"], ['DELETE', "/admin/api/timesheets/entries/{$scan->getId()}"]] as [$method, $path]) {
            $this->assertSame(403, $json($method, $path, $times, false)->getStatusCode(), "$method $path");
        }
        $this->assertCount(1, $this->rows($person));
        $this->assertNotNull($this->row($scan));

        $response = $json('POST', "/admin/api/timesheets/{$person->getId()}/entries", $times);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('added', json_decode((string) $response->getBody(), true)['result']);
        $response = $json('PUT', "/admin/api/timesheets/entries/{$scan->getId()}", ['checkIn' => $this->iso('2026-11-03 08:00'), 'checkOut' => $this->iso('2026-11-03 16:00')]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame($this->epoch('2026-11-03 08:00'), (int) $this->row($scan)['check_in']);
        $response = $json('DELETE', "/admin/api/timesheets/entries/{$scan->getId()}", null);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull($this->row($scanId));
        // The route patterns only take digits.
        $this->expectException(\Slim\Exception\HttpNotFoundException::class);
        $json('DELETE', '/admin/api/timesheets/entries/abc', null);
    }

    private function loggingContainer(QueryLog $log): Container
    {
        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../app/settings.php')($builder);
        (require __DIR__ . '/../../app/dependencies.php')($builder);
        $container = $builder->build();
        $logging = $log->em();
        $container->set(EntityManager::class, $logging);
        // The logging EntityManager shares the test's PDO handle, which is already inside the test transaction.
        (new \ReflectionProperty($logging->getConnection(), 'transactionNestingLevel'))->setValue($logging->getConnection(), 1);

        return $container;
    }
}
