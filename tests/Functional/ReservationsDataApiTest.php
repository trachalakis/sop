<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\ReservationsApp\Api\ListData;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\Reservation;
use Domain\Entities\Table;
use Domain\Services\ReservationOverlap;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * Task 2 of the Reservations redesign: `GET /reservations-app/api/data`, the trading-day window and the overlap flag.
 *
 * Every date is in May 2037 (no live booking is there; the live table is read, so assertions are on seeded ids) and
 * Athens is on summer time then (+03:00). Rows are written with an explicit `Europe/Athens` zone through SQL, so the
 * stored instant is right whatever zone PHP and PostgreSQL run in.
 *
 * The overlap fixtures keep the populations apart: each scenario uses its OWN table names, and next to every clash
 * sits a near-miss that differs in exactly one thing (another table, a cancelled/no_show side, an interval that only
 * touches), so a rule that quietly dropped one condition would flip a named row.
 */
final class ReservationsDataApiTest extends DatabaseTestCase
{
    private const NOW = '2037-05-05 12:00:00';

    private function at(string $when): DateTimeImmutable
    {
        return new DateTimeImmutable($when, HoursSupport::zone());
    }

    /** @param string[] $tables */
    private function book(string $name, string $when, array $tables, string $status = 'pending', int $duration = 120): int
    {
        $r = new Reservation();
        $r->setName($name);
        $r->setAdults(2);
        $r->setMinors(0);
        $r->setCreatedAt(new DateTime('2037-01-01 10:00:00'));
        $r->setDateTime(new DateTime('2037-01-02 20:00:00'));
        $r->setEmailAddress(null);
        $r->setComments('note ' . $name);
        $r->setIsTableLocked(false);
        $r->setStatus($status);
        $r->setTables($tables);
        $r->setTelephoneNumber('6900000001');
        $r->setDurationMinutes($duration);
        $r->setCustomerRequests('req ' . $name);
        $this->em->persist($r);
        $this->em->flush();
        $id = $r->getId();
        $this->em->getConnection()->executeStatement(
            'UPDATE reservations SET date_time = CAST(:t AS timestamptz) WHERE id = :id',
            ['t' => $when . ' Europe/Athens', 'id' => $id]
        );

        return $id;
    }

    private function payload(string $date, string $now = self::NOW): array
    {
        $this->em->clear();

        return $this->container->get(ListData::class)->payload($date, $this->at($now));
    }

    /** @return int[] */
    private function ids(array $payload): array
    {
        return array_map(fn(array $r): int => $r['id'], $payload['reservations']);
    }

    /** @param int[] $ids @return array<int,bool> overlap flag by id, for these ids only */
    private function flags(array $payload, array $ids): array
    {
        $out = [];
        foreach ($payload['reservations'] as $row) {
            if (in_array($row['id'], $ids, true)) {
                $out[$row['id']] = $row['overlap'];
            }
        }

        ksort($out);

        return $out;
    }

    private function table(string $name, int $position, bool $active): void
    {
        $t = new Table();
        $t->setName($name);
        $t->setPosition($position);
        $t->setIsActive($active);
        $this->em->persist($t);
        $this->em->flush();
    }

    // ---------------------------------------------------------------- the trading day

    public function test_the_trading_day_runs_0500_to_0500_athens_and_is_half_open(): void
    {
        $before = $this->book('before', '2037-05-05 04:59:59', ['ZB']);    // last second of the 4th's day
        $opens = $this->book('opens', '2037-05-05 05:00:00', ['ZB']);      // first second of the 5th's day
        $night = $this->book('night', '2037-05-05 01:00:00', ['ZB']);      // 01:00 on the 5th: the 4th's night
        $four = $this->book('four', '2037-05-05 04:00:00', ['ZB']);        // 04:00 on the 5th: the 4th's night
        $late = $this->book('late', '2037-05-06 04:59:59', ['ZB']);        // still the 5th's day
        $next = $this->book('next', '2037-05-06 05:00:00', ['ZB']);        // the 6th's day: end is exclusive
        $mine = [$before, $opens, $night, $four, $late, $next];

        $fourth = $this->payload('2037-05-04');
        $fifth = $this->payload('2037-05-05');
        $sixth = $this->payload('2037-05-06');

        $this->assertSame([$night, $four, $before], array_values(array_intersect($this->ids($fourth), $mine)));
        $this->assertSame([$opens, $late], array_values(array_intersect($this->ids($fifth), $mine)));
        $this->assertSame([$next], array_values(array_intersect($this->ids($sixth), $mine)));

        $this->assertSame('2037-05-05', $fifth['date']);
        $this->assertSame('2037-05-05T05:00:00+03:00', $fifth['window']['start']);
        $this->assertSame('2037-05-06T05:00:00+03:00', $fifth['window']['end']);
    }

    public function test_the_default_day_is_todays_trading_day_and_flips_at_0500_sharp(): void
    {
        // 04:59:59 on the 5th is still the 4th's trading day; 05:00:00 opens the 5th.
        $this->assertSame('2037-05-04', $this->container->get(ListData::class)->payload(null, $this->at('2037-05-05 04:59:59'))['date']);
        $this->assertSame('2037-05-05', $this->container->get(ListData::class)->payload(null, $this->at('2037-05-05 05:00:00'))['date']);
        $this->assertSame('2037-05-04', $this->container->get(ListData::class)->payload(null, $this->at('2037-05-05 01:00:00'))['date']);
    }

    public function test_a_bad_missing_or_garbled_date_opens_todays_trading_day_never_an_error(): void
    {
        foreach ([null, '', 'abc', '2037-02-31', '2037-5-5', '05/05/2037', '2037-05-05 12:00', "2037-05-05\0", '9999999-01-01', "2037-05-05\n"] as $bad) {
            $payload = $this->container->get(ListData::class)->payload($bad, $this->at('2037-05-05 12:00:00'));
            $this->assertSame('2037-05-05', $payload['date'], var_export($bad, true));
        }
        $this->assertSame('2037-05-05T12:00:00+03:00', $payload['serverNow']);
    }

    public function test_the_action_survives_an_array_date_and_answers_200_json(): void
    {
        $action = $this->container->get(ListData::class);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/reservations-app/api/data')->withQueryParams(['date' => ['x']]);
        $response = $action($request, new Response());
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $body['date']);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/reservations-app/api/data')->withQueryParams(['date' => '2037-05-05']);
        $body = json_decode((string) $action($request, new Response())->getBody(), true);
        $this->assertSame('2037-05-05', $body['date']);
    }

    public function test_the_route_is_registered_as_a_get_inside_the_reservations_group(): void
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $this->container);
        $found = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $found[] = implode(',', $route->getMethods()) . ' ' . $route->getPattern();
        }
        $this->assertContains('GET /reservations-app/api/data', $found);
        $this->assertNotContains('GET /reservations-app/data', $found, 'the legacy endpoint went with Task 4');
    }

    // ---------------------------------------------------------------- the row

    public function test_end_time_is_date_time_plus_duration_and_the_row_carries_every_field(): void
    {
        $id = $this->book('Row', '2037-05-05 23:00:00', ['ZR1'], 'CONFIRMED', 90);   // legacy status, crosses midnight
        $row = null;
        foreach ($this->payload('2037-05-05')['reservations'] as $r) {
            if ($r['id'] === $id) {
                $row = $r;
            }
        }
        $this->assertNotNull($row);
        $this->assertSame('2037-05-05T23:00:00+03:00', $row['dateTime']);
        $this->assertSame('2037-05-06T00:30:00+03:00', $row['endTime']);
        $this->assertSame(90, $row['durationMinutes']);
        $this->assertSame('pending', $row['status'], 'a legacy CONFIRMED reads pending');
        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'telephone', 'adults', 'minors', 'dateTime', 'durationMinutes', 'endTime', 'status', 'tables', 'customerRequests', 'comments', 'overlap'],
            array_keys($row)
        );
        $this->assertSame('Row', $row['name']);
        $this->assertSame('6900000001', $row['telephone']);
        $this->assertSame(['ZR1'], $row['tables']);
        $this->assertSame('req Row', $row['customerRequests']);
        $this->assertSame('note Row', $row['comments']);
        $this->assertFalse($row['overlap']);
    }

    public function test_reservations_are_ordered_by_start_time(): void
    {
        $c = $this->book('c', '2037-05-06 01:30:00', ['ZO']);
        $a = $this->book('a', '2037-05-05 19:00:00', ['ZO']);
        $b = $this->book('b', '2037-05-05 22:00:00', ['ZO']);
        $this->assertSame([$a, $b, $c], array_values(array_intersect($this->ids($this->payload('2037-05-05')), [$a, $b, $c])));
    }

    // ---------------------------------------------------------------- tables

    public function test_tables_are_the_active_ones_by_position(): void
    {
        $this->table('ZT-b', 9002, true);
        $this->table('ZT-a', 9001, true);
        $this->table('ZT-off', 9000, false);

        $mine = array_values(array_filter(
            $this->payload('2037-05-05')['tables'],
            fn(array $t): bool => str_starts_with($t['name'], 'ZT-')
        ));
        $this->assertSame(['ZT-a', 'ZT-b'], array_column($mine, 'name'));
        $this->assertSame([9001, 9002], array_column($mine, 'position'));
        $this->assertSame(['id', 'name', 'position'], array_keys($mine[0]));
    }

    // ---------------------------------------------------------------- overlap

    public function test_overlap_flags_both_sides_of_a_clash_and_only_those(): void
    {
        // CLASH: same table, both live (pending + arrived), 21:00 starts inside 20:00-22:00.
        $clashA = $this->book('clashA', '2037-05-05 20:00:00', ['ZQ1'], 'pending', 120);
        $clashB = $this->book('clashB', '2037-05-05 21:00:00', ['ZQ1'], 'arrived', 60);
        // NEAR-MISS: the times overlap but the tables differ.
        $otherA = $this->book('otherA', '2037-05-05 20:00:00', ['ZQ2'], 'pending', 120);
        $otherB = $this->book('otherB', '2037-05-05 20:30:00', ['ZQ3'], 'pending', 60);
        // NEAR-MISS: same table, overlapping times, but one side no longer occupies it.
        $liveC = $this->book('liveC', '2037-05-05 20:00:00', ['ZQ4'], 'pending', 120);
        $cancelled = $this->book('cancelled', '2037-05-05 20:30:00', ['ZQ4'], 'cancelled', 60);
        $noShow = $this->book('noShow', '2037-05-05 20:45:00', ['ZQ4'], 'no_show', 60);
        // NEAR-MISS: same table, but the first ends exactly when the second starts (half-open).
        $touchA = $this->book('touchA', '2037-05-05 18:00:00', ['ZQ5'], 'pending', 120);
        $touchB = $this->book('touchB', '2037-05-05 20:00:00', ['ZQ5'], 'pending', 60);
        // CLASH by one minute: the same shape as the touching pair, but 121 minutes.
        $minuteA = $this->book('minuteA', '2037-05-05 18:00:00', ['ZQ6'], 'pending', 121);
        $minuteB = $this->book('minuteB', '2037-05-05 20:00:00', ['ZQ6'], 'pending', 60);

        $flags = $this->flags($this->payload('2037-05-05'), [
            $clashA, $clashB, $otherA, $otherB, $liveC, $cancelled, $noShow, $touchA, $touchB, $minuteA, $minuteB,
        ]);

        $expected = [
            $clashA => true, $clashB => true,
            $otherA => false, $otherB => false,
            $liveC => false, $cancelled => false, $noShow => false,
            $touchA => false, $touchB => false,
            $minuteA => true, $minuteB => true,
        ];
        ksort($expected);
        $this->assertSame($expected, $flags);
    }

    public function test_a_joined_booking_clashes_on_either_of_its_tables(): void
    {
        // JOINED holds ZJ1+ZJ2 from 12:00 to 14:00.
        $joined = $this->book('joined', '2037-05-05 12:00:00', ['ZJ1', 'ZJ2'], 'pending', 120);
        $onSecond = $this->book('onSecond', '2037-05-05 13:00:00', ['ZJ2'], 'pending', 60);     // clashes via the 2nd name
        $onFirst = $this->book('onFirst', '2037-05-05 12:30:00', ['ZJ1'], 'pending', 30);       // clashes via the 1st name
        $elsewhere = $this->book('elsewhere', '2037-05-05 13:00:00', ['ZJ3'], 'pending', 60);   // a third table: no clash
        // A second, separate joined booking that shares NO name with the first, in the same hours.
        $joinedB = $this->book('joinedB', '2037-05-05 12:00:00', ['ZJ4', 'ZJ5'], 'pending', 120);

        // The joined booking on the LATER side: it starts after the single one it shares its SECOND name with.
        $single = $this->book('single', '2037-05-05 15:00:00', ['ZJ7'], 'pending', 60);
        $laterJoined = $this->book('laterJoined', '2037-05-05 15:30:00', ['ZJ6', 'ZJ7'], 'pending', 60);
        // Two joined bookings that meet only on the second name of each.
        $pairA = $this->book('pairA', '2037-05-05 17:00:00', ['ZJ8', 'ZJ9'], 'pending', 60);
        $pairB = $this->book('pairB', '2037-05-05 17:30:00', ['ZJ10', 'ZJ9'], 'pending', 60);

        $flags = $this->flags($this->payload('2037-05-05'), [$joined, $onSecond, $onFirst, $elsewhere, $joinedB, $single, $laterJoined, $pairA, $pairB]);

        $expected = [
            $joined => true, $onSecond => true, $onFirst => true, $elsewhere => false, $joinedB => false,
            $single => true, $laterJoined => true, $pairA => true, $pairB => true,
        ];
        ksort($expected);
        $this->assertSame($expected, $flags);
    }

    public function test_conflicts_predicate_by_hand(): void
    {
        // 19:00-21:00 on ZP against: 20:59 (in), 21:00 (touching: out), 18:00 for 60 (touching the start: out), 18:00 for 61 (in).
        $base = $this->unsaved('2037-05-05 19:00:00', ['ZP'], 'pending', 120);
        $this->assertTrue(ReservationOverlap::conflicts($base, $this->unsaved('2037-05-05 20:59:00', ['ZP'], 'pending', 30)));
        $this->assertFalse(ReservationOverlap::conflicts($base, $this->unsaved('2037-05-05 21:00:00', ['ZP'], 'pending', 30)));
        $this->assertFalse(ReservationOverlap::conflicts($base, $this->unsaved('2037-05-05 18:00:00', ['ZP'], 'pending', 60)));
        $this->assertTrue(ReservationOverlap::conflicts($base, $this->unsaved('2037-05-05 18:00:00', ['ZP'], 'pending', 61)));
        // A joined booking meets another on its SECOND name, whichever side it is on.
        $joined = $this->unsaved('2037-05-05 19:30:00', ['ZPA', 'ZP'], 'pending', 30);
        $this->assertTrue(ReservationOverlap::conflicts($base, $joined));
        $this->assertTrue(ReservationOverlap::conflicts($joined, $base));
        // Symmetric.
        $late = $this->unsaved('2037-05-05 20:59:00', ['ZP'], 'pending', 30);
        $this->assertSame(ReservationOverlap::conflicts($base, $late), ReservationOverlap::conflicts($late, $base));
        // A booking is not in conflict because of table-name case or a different table.
        $this->assertFalse(ReservationOverlap::conflicts($base, $this->unsaved('2037-05-05 19:30:00', ['ZPX'], 'pending', 30)));
        // Only the live states hold a table.
        foreach (['cancelled', 'no_show'] as $status) {
            $this->assertFalse(ReservationOverlap::conflicts($base, $this->unsaved('2037-05-05 19:30:00', ['ZP'], $status, 30)));
            $this->assertFalse(ReservationOverlap::conflicts($this->unsaved('2037-05-05 19:30:00', ['ZP'], $status, 30), $base));
        }
        $this->assertTrue(ReservationOverlap::conflicts($base, $this->unsaved('2037-05-05 19:30:00', ['ZP'], 'arrived', 30)));
        // No table at all never clashes with another table-less booking.
        $this->assertFalse(ReservationOverlap::conflicts($this->unsaved('2037-05-05 19:00:00', [], 'pending', 120), $this->unsaved('2037-05-05 19:00:00', [], 'pending', 120)));
    }

    /** @param string[] $tables */
    private function unsaved(string $when, array $tables, string $status, int $duration): Reservation
    {
        $r = new Reservation();
        $r->setDateTime(new DateTime($when, HoursSupport::zone()));
        $r->setTables($tables);
        $r->setStatus($status);
        $r->setDurationMinutes($duration);

        return $r;
    }

    // ---------------------------------------------------------------- legacy rows

    public function test_a_historic_serialized_tables_value_serialises_to_an_empty_list(): void
    {
        $legacyA = $this->book('legacyA', '2037-05-05 20:00:00', ['x']);
        $legacyB = $this->book('legacyB', '2037-05-05 20:00:00', ['x']);
        $nullRow = $this->book('nullRow', '2037-05-05 20:00:00', ['x']);
        $db = $this->em->getConnection();
        $db->executeStatement('UPDATE reservations SET tables = :t WHERE id = :id', ['t' => 'a:1:{i:0;s:2:"41";}', 'id' => $legacyA]);
        $db->executeStatement('UPDATE reservations SET tables = :t WHERE id = :id', ['t' => 'N;', 'id' => $legacyB]);
        $db->executeStatement('UPDATE reservations SET tables = NULL WHERE id = :id', ['id' => $nullRow]);

        $payload = $this->payload('2037-05-05');
        $rows = [];
        foreach ($payload['reservations'] as $r) {
            $rows[$r['id']] = $r;
        }
        foreach ([$legacyA, $legacyB, $nullRow] as $id) {
            $this->assertSame([], $rows[$id]['tables']);
            $this->assertFalse($rows[$id]['overlap'], 'three table-less bookings at one time share no table');
        }
    }
}
