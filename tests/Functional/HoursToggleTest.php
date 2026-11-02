<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Actions\UsersApp\Api\ListHours;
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
use Domain\Repositories\ScansRepository;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;
use Tests\Support\QueryLog;

/**
 * `POST /users-app/api/hours/toggle` (spec 2026-11-03 §1.2, claims 1, 2, 4): the only write path an employee has
 * into the payroll table.
 *
 * Every toggle here runs on an INJECTED clock, so a boundary is exact and not a race against the second hand:
 * NOW is 2026-11-15 12:00:00 Athens, which is also never the wall clock, so a toggle that stamps anything from a
 * second clock (instead of the request's one `$now`) answers a different figure and fails.
 *
 * The three age regimes the rules distinguish are kept apart on purpose, and no fixture satisfies two at once:
 * DISCARD is 0..59 s old, a NORMAL shift is 60 s..86 400 s old (these tests use 120 s, 2 h and 23 h), STALE is
 * 86 401 s and older (25 h and 3 days). Each boundary has its own test that sits ON the line and one second past.
 */
final class HoursToggleTest extends DatabaseTestCase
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

    /** The Athens wall-clock spelling of NOW minus $seconds (negative: the future). */
    private function ago(int $seconds): string
    {
        return $this->now()->modify(sprintf('-%d seconds', $seconds))->format('Y-m-d H:i:s');
    }

    private function user(string $name, ?float $rate = 15.0, array $roles = []): User
    {
        $user = new User(true, 'toggle-' . bin2hex(random_bytes(4)) . '@example.test', '1234', $name, $rate ?? 0.0, $roles);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();
        if ($rate === null) {
            $this->em->getConnection()->executeStatement('UPDATE users SET hourly_rate = NULL WHERE id = ?', [$user->getId()]);
            $this->em->clear();
            $user = $this->em->getRepository(User::class)->find($user->getId());
        }

        return $user;
    }

    private function role(string $name): Role
    {
        return StaffEntitiesTest::makeRole($this->em, $name . '-' . bin2hex(random_bytes(3)), 'Toggle role');
    }

    private function scan(User $user, string $in, ?string $out, float $rate = 15.0): Scan
    {
        $user = $this->em->getRepository(User::class)->find($user->getId());
        $scan = new Scan($rate, $this->at($in), $out === null ? null : $this->at($out), $user);
        $this->em->persist($scan);
        $this->em->flush();

        return $scan;
    }

    /** @return array{0: int, 1: array} status and decoded body (JSON has one number type: compare money with assertEquals) */
    private function toggle(User $user, ?string $nowSpelling = null): array
    {
        $at = $nowSpelling === null ? $this->now() : new DateTimeImmutable($nowSpelling, HoursSupport::zone());
        $this->em->clear();                     // a request starts with an empty unit of work
        $_SESSION['user'] = $user;

        $action = $this->container->make(ToggleShift::class, ['clock' => fn(): DateTimeImmutable => $at]);
        $response = $action(
            (new ServerRequestFactory())->createServerRequest('POST', '/users-app/api/hours/toggle'),
            new Response()
        );

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    /** @return list<array<string, mixed>> every scan of the user, oldest id first, instants as epoch seconds */
    private function rows(User $user): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, EXTRACT(EPOCH FROM check_in)::bigint AS check_in, EXTRACT(EPOCH FROM check_out)::bigint AS check_out,
                    hourly_rate, roles, to_char(check_in, \'YYYY-MM-DD HH24:MI:SS\') AS check_in_wall
             FROM scans WHERE user_id = ? ORDER BY id',
            [$user->getId()]
        );
    }

    private function epoch(string $spelling): int
    {
        return $this->at($spelling)->getTimestamp();
    }

    // ---------------------------------------------------------------- claim 1: start

    public function test_start_snapshots_rate_and_roles_at_that_instant(): void
    {
        $role = $this->role('waiter');
        $other = $this->role('bar');
        $user = $this->user('Snapshot', 15.0, [$role, $other]);

        [$status, $body] = $this->toggle($user);

        $this->assertSame(200, $status);
        $this->assertSame('started', $body['result']);
        $rows = $this->rows($user);
        $this->assertCount(1, $rows);
        $this->assertSame(15.0, (float) $rows[0]['hourly_rate']);
        $names = json_decode($rows[0]['roles'], true);
        sort($names);
        $expected = [$role->getName(), $other->getName()];
        sort($expected);
        $this->assertSame($expected, $names);
        $this->assertSame($this->epoch(self::NOW), (int) $rows[0]['check_in']);
        $this->assertNull($rows[0]['check_out']);

        // The refreshed payload rides along, on the same instant.
        $this->assertSame('2026-11-15T12:00:00+02:00', $body['serverNow']);
        $this->assertSame('2026-11-15T12:00:00+02:00', $body['openShift']['checkInAt']);
        $this->assertSame(0, $body['openShift']['elapsedMinutes']);
        $this->assertFalse($body['openShift']['stale']);
        $this->assertSame(['in' => '2026-11-15T12:00:00+02:00', 'out' => null, 'minutes' => null, 'money' => null, 'open' => true], $body['shift']);

        // A raise after check-in, and a role taken away, move nothing already written.
        $this->em->getConnection()->executeStatement('UPDATE users SET hourly_rate = 99 WHERE id = ?', [$user->getId()]);
        $this->em->getConnection()->executeStatement('DELETE FROM user_roles WHERE user_id = ?', [$user->getId()]);
        [, $ended] = $this->toggle($user, '2026-11-15 14:00:00');

        $this->assertSame('ended', $ended['result']);
        $rows = $this->rows($user);
        $this->assertSame(15.0, (float) $rows[0]['hourly_rate'], 'the raise did not rewrite history');
        $this->assertSame($expected, (function () use ($rows) { $n = json_decode($rows[0]['roles'], true); sort($n); return $n; })());
        $this->assertEquals(30.0, $ended['shift']['money'], '2 h at the SNAPSHOT 15, not at 99');
    }

    public function test_the_stored_instants_are_athens_not_utc(): void
    {
        $user = $this->user('Zone', 15.0);

        $this->toggle($user);
        $this->toggle($user, '2026-11-15 14:30:00');

        $row = $this->rows($user)[0];
        // 12:00 Athens (UTC+2 in November) is 10:00 UTC. A UTC-built Datetime would store 12:00 UTC = 14:00 Athens.
        $this->assertSame($this->epoch('2026-11-15 12:00:00'), (int) $row['check_in']);
        $this->assertSame($this->epoch('2026-11-15 14:30:00'), (int) $row['check_out']);
        $this->assertSame('2026-11-15 12:00:00', $row['check_in_wall'], 'the session zone reads the same wall clock the app meant');
    }

    // ---------------------------------------------------------------- claim 2: end, and the next start

    public function test_end_closes_and_next_start_opens_anew(): void
    {
        $user = $this->user('Cycle', 12.0);

        [, $first] = $this->toggle($user, '2026-11-15 09:00:00');
        $this->assertSame('started', $first['result']);

        [$status, $second] = $this->toggle($user, '2026-11-15 11:30:00');
        $this->assertSame(200, $status);
        $this->assertSame('ended', $second['result']);
        $this->assertNull($second['openShift']);
        $this->assertEquals(
            ['in' => '2026-11-15T09:00:00+02:00', 'out' => '2026-11-15T11:30:00+02:00', 'minutes' => 150, 'money' => 30.0, 'open' => false],
            $second['shift']
        );
        $this->assertEquals(['month' => '2026-11', 'shifts' => 1, 'minutes' => 150, 'money' => 30.0, 'current' => true], $second['months'][0]);
        $this->assertCount(1, $this->rows($user));
        $this->assertNotNull($this->rows($user)[0]['check_out']);

        [, $third] = $this->toggle($user, '2026-11-15 13:00:00');
        $this->assertSame('started', $third['result'], 'the closed scan is history: the next toggle opens a new one');
        $rows = $this->rows($user);
        $this->assertCount(2, $rows);
        $this->assertNotNull($rows[0]['check_out']);
        $this->assertNull($rows[1]['check_out']);
        $this->assertSame($this->epoch('2026-11-15 13:00:00'), (int) $rows[1]['check_in']);
        $this->assertSame(150, $third['months'][0]['minutes'], 'the running shift is in no total');
    }

    public function test_a_just_ended_shift_answers_its_real_money_from_the_one_clock(): void
    {
        // The injected clock is nowhere near the wall clock, so a check-out stamped from a second clock lands
        // before the check-in (a backwards row) or after "now" (a future one): both answer zero minutes, EUR 0.
        $user = $this->user('One Clock', 20.0);
        $this->scan($user, '2026-11-15 09:00:00', null, 20.0);

        [, $body] = $this->toggle($user, '2026-11-15 12:00:00');

        $this->assertSame('ended', $body['result']);
        $this->assertSame(180, $body['shift']['minutes']);
        $this->assertEquals(60.0, $body['shift']['money']);
        $this->assertArrayNotHasKey('reason', $body['shift'], 'not flagged future/inverted');
        $this->assertSame(180, $body['months'][0]['minutes']);
        $this->assertEquals(60.0, $body['months'][0]['money']);
        $this->assertSame($this->epoch('2026-11-15 12:00:00'), (int) $this->rows($user)[0]['check_out']);
    }

    public function test_an_end_under_sixty_seconds_deletes_and_says_discarded(): void
    {
        // 59 s (and the same second, 0 s) are a double-tap; exactly 60 s and 61 s are a shift. DISCARD regime only.
        foreach ([0, 1, 30, 59] as $age) {
            $user = $this->user('Double ' . $age, 15.0);
            $this->scan($user, $this->ago($age), null);

            [$status, $body] = $this->toggle($user);

            $this->assertSame(200, $status, "age $age");
            $this->assertSame('discarded', $body['result'], "age $age");
            $this->assertArrayNotHasKey('shift', $body, 'nothing was recorded, so there is no shift to show');
            $this->assertSame([], $this->rows($user), "age $age: the row is gone");
            $this->assertNull($body['openShift']);
            $this->assertSame([], $body['months']);
        }

        foreach ([60, 61] as $age) {
            $user = $this->user('Shift ' . $age, 15.0);
            $this->scan($user, $this->ago($age), null);

            [, $body] = $this->toggle($user);

            $this->assertSame('ended', $body['result'], "age $age is work");
            $rows = $this->rows($user);
            $this->assertCount(1, $rows, "age $age: kept");
            $this->assertSame($this->epoch(self::NOW), (int) $rows[0]['check_out']);
            $this->assertSame(1, $body['shift']['minutes']);
            $this->assertSame(0.25, $body['shift']['money']);
        }
    }

    public function test_a_sub_second_old_double_tap_discards_cleanly(): void
    {
        // The check-in carries a fraction (a raw-SQL writer, the legacy clock) and "now" is in the same second:
        // PHP floors both to the second and says double-tap, so the DELETE must floor the stored value too, or the
        // user sees a spurious «changed» 409 for a second.
        $user = $this->user('Fraction', 15.0);
        $scan = $this->scan($user, $this->ago(0), null);
        $this->em->getConnection()->executeStatement("UPDATE scans SET check_in = check_in + interval '0.4 seconds' WHERE id = ?", [$scan->getId()]);

        [$status, $body] = $this->toggle($user, '2026-11-15 12:00:00.7');

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('discarded', $body['result']);
        $this->assertSame([], $this->rows($user));
    }

    public function test_only_the_callers_young_scan_is_ever_deleted(): void
    {
        $caller = $this->user('Caller', 15.0);
        $bystander = $this->user('Bystander', 15.0);
        $theirs = $this->scan($bystander, $this->ago(10), null);      // young and open, but not the caller's
        $history = $this->scan($caller, $this->ago(7200), $this->ago(3600));   // the caller's closed history

        [, $body] = $this->toggle($caller);                             // no open scan of the caller's: a START

        $this->assertSame('started', $body['result']);
        $this->assertCount(1, $this->rows($bystander), "the bystander's young open scan is untouched");
        $this->assertSame((int) $theirs->getId(), (int) $this->rows($bystander)[0]['id']);
        $this->assertNull($this->rows($bystander)[0]['check_out']);
        $this->assertCount(2, $this->rows($caller));
        $this->assertSame((int) $history->getId(), (int) $this->rows($caller)[0]['id']);
    }

    public function test_a_check_in_from_the_future_is_closed_not_deleted(): void
    {
        // A negative age is a keyed-in typo, not a double-tap: the one DELETE must never reach it.
        $user = $this->user('Future In', 15.0);
        $this->scan($user, $this->ago(-300), null);

        [, $body] = $this->toggle($user);

        $this->assertSame('ended', $body['result']);
        $this->assertCount(1, $this->rows($user));
        $this->assertSame('inverted', $body['shift']['reason'], 'recorded as the flagged row it is, for the manager');
    }

    // ---------------------------------------------------------------- claim 4: the 24 h gate

    public function test_the_toggle_gates_past_24_hours(): void
    {
        // NORMAL regime: 23 h is an ordinary shift.
        $ok = $this->user('Long Shift', 10.0);
        $this->scan($ok, $this->ago(23 * 3600), null, 10.0);
        $level = $this->em->getConnection()->getTransactionNestingLevel();
        [$status, $body] = $this->toggle($ok);
        $this->assertSame($level, $this->em->getConnection()->getTransactionNestingLevel(), 'and a success commits its own');
        $this->assertSame(200, $status);
        $this->assertSame('ended', $body['result']);
        $this->assertSame(1380, $body['shift']['minutes']);
        $this->assertEquals(230.0, $body['shift']['money']);
        $this->assertSame($this->epoch(self::NOW), (int) $this->rows($ok)[0]['check_out'], 'recorded');

        // STALE regime: 25 h is refused, and nothing is written.
        $stale = $this->user('Forgot', 10.0);
        $this->scan($stale, $this->ago(25 * 3600), null, 10.0);
        $before = $this->rows($stale);
        $level = $this->em->getConnection()->getTransactionNestingLevel();
        [$status, $body] = $this->toggle($stale);
        $this->assertSame($level, $this->em->getConnection()->getTransactionNestingLevel(), 'a refusal rolls its transaction back, it does not leave it open');
        $this->assertSame(409, $status);
        $this->assertSame('conflict', $body['error']['code']);
        $this->assertSame(['status' => 'stale'], $body['error']['fields']);
        $this->assertSame(ToggleShift::MESSAGE_STALE, $body['error']['message']);
        $this->assertSame($before, $this->rows($stale), 'no check-out, no new row, no delete');
    }

    public function test_the_gate_and_the_payloads_stale_flag_agree_on_both_sides_of_the_line(): void
    {
        // Exactly 86 400 s is still live; one second more is stale - for the card AND for the button.
        foreach ([[86399, false], [86400, false], [86401, true]] as [$age, $stale]) {
            $user = $this->user('Edge ' . $age, 10.0);
            $this->scan($user, $this->ago($age), null, 10.0);

            $this->em->clear();
            $card = $this->container->get(ListHours::class)
                ->payload($this->em->getRepository(User::class)->find($user->getId()), null, $this->now())['openShift'];
            [$status, $body] = $this->toggle($user);

            $this->assertSame($stale, $card['stale'], "card at $age s");
            $this->assertSame($stale ? 409 : 200, $status, "button at $age s");
            if ($stale) {
                $this->assertSame(['status' => 'stale'], $body['error']['fields']);
                $this->assertNull($this->rows($user)[0]['check_out']);
            } else {
                $this->assertSame('ended', $body['result']);
                $this->assertNotNull($this->rows($user)[0]['check_out']);
            }
        }
    }

    public function test_the_gate_spells_neither_threshold_itself(): void
    {
        // Behaviour cannot tell an inline 86400 or 60 from the constants, so pin the structure: the gate goes through
        // HoursSupport, nothing else spells either line, and no second clock exists to be stamped from.
        $source = (string) file_get_contents(__DIR__ . '/../../src/Application/Actions/UsersApp/Api/ToggleShift.php');
        $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $source);

        $this->assertStringContainsString('HoursSupport::isStale(', $code);
        $this->assertStringContainsString('HoursSupport::isDoubleTap(', $code);
        $this->assertStringContainsString('HoursSupport::DOUBLE_TAP_SECONDS', $code);
        $this->assertDoesNotMatchRegularExpression('/86400|\b24\s*\*\s*3600|STALE_AFTER_SECONDS|\b1440\s*\*\s*60|\b3600\b/', $code);
        $this->assertDoesNotMatchRegularExpression('/(?<![\w.])60(?![\w.])/', $code, 'the double-tap line is HoursSupport::DOUBLE_TAP_SECONDS');
        $this->assertDoesNotMatchRegularExpression('/\bnew\s+DateTime(Immutable)?\s*\(|HoursSupport::now\(|\bdate\(|\btime\(/', $code, 'one $now, built by HoursSupport::write()');

        $support = (string) file_get_contents(__DIR__ . '/../../src/Application/Actions/UsersApp/Api/HoursSupport.php');
        $this->assertSame(1, substr_count($support, 'self::athens($clock === null ? self::now() : $clock())'), 'write() builds the one $now, once');
    }

    // ---------------------------------------------------------------- claim 4c: no rate

    public function test_a_user_with_no_rate_records_zero_and_flags(): void
    {
        $user = $this->user('No Rate', null);
        $this->assertNull($user->getHourlyRate());

        [$status, $started] = $this->toggle($user, '2026-11-15 09:00:00');

        $this->assertSame(200, $status, 'never refused, never a 500');
        $this->assertSame('started', $started['result']);
        $this->assertSame(0.0, (float) $this->rows($user)[0]['hourly_rate'], 'recorded at 0, not NULL');
        $this->assertNotNull($this->rows($user)[0]['hourly_rate']);
        $this->assertFalse($started['me']['hasRate']);
        $this->assertSame('no_rate', $started['shift']['reason']);

        [, $ended] = $this->toggle($user, '2026-11-15 11:00:00');
        $this->assertSame('ended', $ended['result']);
        $this->assertSame(120, $ended['shift']['minutes'], 'the hours are never lost');
        $this->assertEquals(0.0, $ended['shift']['money']);
        $this->assertSame('no_rate', $ended['shift']['reason']);
        $this->assertSame('no_rate', $ended['detail']['days'][0]['spans'][0]['reason']);
        $this->assertTrue($ended['detail']['days'][0]['flagged']);
    }

    // ---------------------------------------------------------------- claim 4d: corrupt state, and the lock

    public function test_two_open_scans_answer_a_clean_409_naming_the_manager(): void
    {
        $user = $this->user('Corrupt', 15.0);
        $this->scan($user, $this->ago(2 * 3600), null);
        $this->scan($user, $this->ago(3 * 3600), null);
        $before = $this->rows($user);

        [$status, $body] = $this->toggle($user);

        $this->assertSame(409, $status);
        $this->assertSame('conflict', $body['error']['code']);
        $this->assertSame(['status' => 'two_open'], $body['error']['fields']);
        $this->assertSame(ToggleShift::MESSAGE_TWO_OPEN, $body['error']['message']);
        $this->assertStringContainsString('διαχειριστή', $body['error']['message']);
        $this->assertStringNotContainsStringIgnoringCase('corrupt', json_encode($body));
        $this->assertSame($before, $this->rows($user), 'nothing was written');

        // Whatever the ages: a stale one and a young one are still two.
        $mixed = $this->user('Corrupt Mixed', 15.0);
        $this->scan($mixed, $this->ago(5 * 86400), null);
        $this->scan($mixed, $this->ago(10), null);
        $before = $this->rows($mixed);
        [$status, $body] = $this->toggle($mixed);
        $this->assertSame(409, $status);
        $this->assertSame(['status' => 'two_open'], $body['error']['fields']);
        $this->assertSame($before, $this->rows($mixed), 'the young one is not discarded either');
    }

    public function test_concurrent_toggles_serialise_on_the_advisory_lock(): void
    {
        $user = $this->user('Locked', 15.0);
        $other = $this->user('Not Locked', 15.0);

        $this->toggle($user);   // the write transaction took its lock; the test's outer transaction still holds it

        $second = DriverManager::getConnection($this->em->getConnection()->getParams());
        try {
            $second->beginTransaction();
            $held = fn(int $id): bool => (bool) $second->fetchOne(
                'SELECT NOT pg_try_advisory_xact_lock(?::int, ?::int)',
                [HoursSupport::LOCK_NAMESPACE, $id]
            );
            $this->assertTrue($held($user->getId()), "a second connection cannot take this user's lock: it would have to wait");
            $this->assertFalse($held($other->getId()), "another user's lock is free: toggles of different people never wait on each other");

            // Exclusive, not shared: two shared holders never wait for each other (and a shared holder refuses the
            // exclusive probe above just the same), so the mode is read off pg_locks.
            $modes = $second->fetchFirstColumn(
                'SELECT mode FROM pg_locks WHERE locktype = \'advisory\' AND classid = ? AND objid = ? AND objsubid = 2 AND granted',
                [HoursSupport::LOCK_NAMESPACE, $user->getId()]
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

    public function test_the_lock_is_taken_before_the_open_scan_is_read(): void
    {
        $user = $this->user('Ordered', 15.0);
        $log = new QueryLog($this->em);
        $container = $this->loggingContainer($log);
        $_SESSION['user'] = $user;

        $clock = function () use ($log): DateTimeImmutable {
            $log->record('-- the clock is read');

            return $this->now();
        };
        $action = $container->make(ToggleShift::class, ['clock' => $clock]);
        $response = $action((new ServerRequestFactory())->createServerRequest('POST', '/x'), new Response());

        $this->assertSame(200, $response->getStatusCode());
        $lock = $read = $clockRead = null;
        foreach ($log->sql as $i => $sql) {
            if ($clockRead === null && $sql === '-- the clock is read') {
                $clockRead = $i;
            }
            if ($lock === null && str_contains($sql, 'pg_advisory_xact_lock')) {
                $lock = $i;
            }
            if ($read === null && str_contains($sql, 'FROM scans') && str_contains($sql, 'check_out IS NULL')) {
                $read = $i;
            }
        }
        $this->assertNotNull($lock, "the toggle takes pg_advisory_xact_lock:\n" . $log->dump());
        $this->assertNotNull($read, "and reads the open scans:\n" . $log->dump());
        $this->assertLessThan($read, $lock, 'the lock comes BEFORE the read, or the second toggle reads stale state');
        $this->assertSame('SELECT pg_advisory_xact_lock(?, ?)', $log->sql[$lock], 'the EXCLUSIVE form; the _shared one would let two toggles hold it together');
        // The test's own transaction is level 1 and hides a lock taken outside write()'s transaction (it holds the lock
        // either way). In production a transaction-scoped lock taken in autocommit dies with its own statement.
        $this->assertSame(2, $log->levels[$lock], 'the lock is taken INSIDE the transaction write() opened');
        $this->assertSame(2, $log->levels[$read]);
        $this->assertLessThan($clockRead, $lock, 'and the one $now is read AFTER the lock: a toggle that waited must not stamp a check-out earlier than the check-in it closes');
    }

    // ---------------------------------------------------------------- the DELETE's own scope

    public function test_the_delete_carries_its_own_limits(): void
    {
        /** @var ScansRepository $scans */
        $scans = $this->container->get(ScansRepository::class);
        $now = $this->now();
        $a = $this->user('Del A', 15.0);
        $b = $this->user('Del B', 15.0);
        // The session user is the scan's owner unless a row says otherwise: the DELETE binds THAT id, not the scan's.
        $del = fn(Scan $s, DateTimeImmutable $at, int $seconds, ?int $sessionUser = null): int => $scans->deleteOpenScanYoungerThan(
            $s,
            $sessionUser ?? (int) $s->getUser()->getId(),
            $at,
            $seconds
        );

        $young = $this->scan($a, $this->ago(10), null);
        $this->em->clear();
        $fresh = fn(Scan $s): Scan => $this->em->getRepository(Scan::class)->find($s->getId());

        // Wrong user: the scan's user is B's, but the row says A's -> build the entity with B and aim at A's id.
        $impostor = new Scan(15.0, $this->at($this->ago(10)), null, $this->em->getRepository(User::class)->find($b->getId()));
        $ref = new \ReflectionProperty(Scan::class, 'id');
        $ref->setValue($impostor, $young->getId());
        $this->assertSame(0, $del($impostor, $now, 60), 'the id of ANOTHER user\'s scan');
        $this->assertCount(1, $this->rows($a));

        // Another user's REAL scan, hydrated and young and open, passed with the session user of someone else: the
        // statement binds the session user's id, so it deletes nothing (the scan's own user would have matched).
        $this->assertSame(0, $del($fresh($young), $now, 60, (int) $b->getId()), "a real scan of A, asked for by B's session");
        $this->assertCount(1, $this->rows($a));

        // The scope the open scan has: closed rows are payroll history.
        $closed = $this->scan($a, $this->ago(10), $this->ago(5));
        $this->assertSame(0, $del($closed, $now, 60), 'a closed scan');
        $this->assertCount(2, $this->rows($a));

        // The age scope, both sides of both lines.
        $edgeUser = $this->user('Del Edge', 15.0);
        $onLine = $this->scan($edgeUser, $this->ago(60), null);
        $this->assertSame(0, $del($onLine, $now, 60), 'exactly 60 s is a shift');
        $old = $this->scan($this->user('Del Old', 15.0), $this->ago(3600), null);
        $this->assertSame(0, $del($old, $now, 60), 'an hour old');
        $future = $this->scan($this->user('Del Future', 15.0), $this->ago(-5), null);
        $this->assertSame(0, $del($future, $now, 60), 'checked in after now');
        $this->assertSame(1, count($this->rows($edgeUser)));

        $justUnder = $this->scan($this->user('Del 59', 15.0), $this->ago(59), null);
        $this->assertSame(1, $del($justUnder, $now, 60), '59 s goes');
        $same = $this->scan($this->user('Del 0', 15.0), $this->ago(0), null);
        $this->assertSame(1, $del($same, $now, 60), 'the same second goes');

        // The window is in absolute instants: a UTC "now" (an offset-less spelling would be read as Athens, two
        // hours off) draws the same lines.
        $utc = new \DateTimeZone('UTC');
        $sixty = $this->scan($this->user('Del UTC 60', 15.0), $this->ago(60), null);
        $this->assertSame(0, $del($sixty, $now->setTimezone($utc), 60), '60 s is a shift in any zone');
        $fiftyNine = $this->scan($this->user('Del UTC 59', 15.0), $this->ago(59), null);
        $this->assertSame(1, $del($fiftyNine, $now->setTimezone($utc), 60), '59 s goes in any zone');

        // A fraction is floored to its second on BOTH sides, as PHP's whole-second verdict floors it.
        $below = $this->scan($this->user('Del Frac 60', 15.0), $this->ago(60), null);
        $this->em->getConnection()->executeStatement("UPDATE scans SET check_in = check_in + interval '0.5 seconds' WHERE id = ?", [$below->getId()]);
        $this->assertSame(0, $del($below, $now, 60), '60.5 s old floors to 60 s: a shift');
        $above = $this->scan($this->user('Del Frac 0', 15.0), $this->ago(0), null);
        $this->em->getConnection()->executeStatement("UPDATE scans SET check_in = check_in + interval '0.5 seconds' WHERE id = ?", [$above->getId()]);
        $this->assertSame(1, $del($above, $now, 60), 'checked in half a second after the whole second of now: still the same second');

        // And the young, open, own scan - the one case that deletes - deletes exactly itself.
        $this->assertSame(1, $del($fresh($young), $now, 60));
        $this->assertSame([(int) $closed->getId()], array_map(fn($r) => (int) $r['id'], $this->rows($a)));
    }

    // ---------------------------------------------------------------- the rest of §1.2

    public function test_a_toggle_acts_only_on_the_session_users_scans(): void
    {
        $mine = $this->user('Mine', 15.0);
        $theirs = $this->user('Theirs', 15.0);
        $this->scan($theirs, $this->ago(7200), null);         // another user's ordinary open shift

        [, $body] = $this->toggle($mine);

        $this->assertSame('started', $body['result'], "another user's open scan is not mine to end");
        $this->assertNull($this->rows($theirs)[0]['check_out']);
        $this->assertCount(1, $this->rows($mine));
    }

    public function test_the_route_is_a_post_in_the_users_app_group(): void
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $this->container);

        $patterns = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $patterns[] = $method . ' ' . $route->getPattern();
            }
        }
        $this->assertContains('POST /users-app/api/hours/toggle', $patterns);
        $this->assertNotContains('GET /users-app/api/hours/toggle', $patterns, 'a GET that mutates is what this replaces');
    }

    // ---------------------------------------------------------------- the middleware gap (ruling 6)

    private function app(): \Slim\App
    {
        AppFactory::setContainer($this->container);
        $app = AppFactory::create();
        (require __DIR__ . '/../../app/routes.php')($app, $this->container);

        return $app;
    }

    private function employee(string $name): User
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => 'employee'])
            ?? StaffEntitiesTest::makeRole($this->em, 'employee', 'Employee');

        return $this->user($name, 15.0, [$role]);
    }

    public function test_a_toggle_post_without_the_ajax_header_is_refused_like_an_admin_api_write(): void
    {
        $user = $this->employee('No Header');
        $_SESSION['user'] = $user;

        $response = $this->app()->handle((new ServerRequestFactory())->createServerRequest('POST', '/users-app/api/hours/toggle'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('forbidden', json_decode((string) $response->getBody(), true)['error']['code']);
        $this->assertSame([], $this->rows($user), 'refused before the action: nothing written');
    }

    public function test_an_encoded_path_does_not_slip_past_the_header_guard(): void
    {
        // Slim routes on the decoded path, so these reach the toggle: the guard must see the same string.
        $user = $this->employee('Encoded');
        $_SESSION['user'] = $user;
        $app = $this->app();

        foreach (['/users-app/%61pi/hours/toggle', '/users-app/api%2Fhours/toggle', '/users-app/%61%70%69/hours/toggle'] as $path) {
            $response = $app->handle((new ServerRequestFactory())->createServerRequest('POST', $path));

            $this->assertSame(403, $response->getStatusCode(), $path);
            $this->assertSame('forbidden', json_decode((string) $response->getBody(), true)['error']['code'], $path);
        }
        $this->assertSame([], $this->rows($user), 'nothing was written');
    }

    public function test_a_toggle_post_with_the_header_runs_through_the_real_middleware(): void
    {
        $user = $this->employee('With Header');
        $_SESSION['user'] = $user;

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/users-app/api/hours/toggle')->withHeader('X-Requested-With', 'XMLHttpRequest');
        $response = $this->app()->handle($request);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('started', $body['result']);
        $this->assertSame('With Header', $body['me']['name']);
        $this->assertCount(1, $this->rows($user));
        // The real clock, Athens-built: the stored instant is within seconds of now.
        $this->assertEqualsWithDelta(time(), (int) $this->rows($user)[0]['check_in'], 5);
    }

    public function test_an_expired_session_gets_json_401_not_a_redirect_on_the_hours_api(): void
    {
        $_SESSION = [];
        $app = $this->app();

        $get = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/users-app/api/hours'));
        $post = $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/users-app/api/hours/toggle')->withHeader('X-Requested-With', 'XMLHttpRequest'));

        foreach ([$get, $post] as $response) {
            $this->assertSame(401, $response->getStatusCode());
            $this->assertSame('unauthenticated', json_decode((string) $response->getBody(), true)['error']['code']);
        }

        $page = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/users-app/'));
        $this->assertSame(302, $page->getStatusCode(), 'a page under /users-app still redirects to the login');
        $this->assertSame('/login', $page->getHeaderLine('Location'));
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
