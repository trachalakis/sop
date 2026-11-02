<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Actions\UsersApp\Api\ListHours;
use Application\Actions\UsersApp\Api\ToggleShift;
use DateInterval;
use DatePeriod;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * What the scans table stores must not depend on any time zone setting (final review I1, narrowed by N-I1).
 *
 * `scans.check_in`/`check_out` are `timestamptz`. Mapped as the zone-less `datetime`, DBAL sent the wall-clock digits
 * of a PHP `DateTime` with no offset and PostgreSQL read them in the SESSION zone, so a shift was stored right only
 * while the session zone matched the zone the digits were written in: on a session in UTC the toggle stored every
 * check-in 2-3 h early and answered an 8 h shift as 6 h. The columns are now mapped `datetimetz`, so the instant
 * travels WITH its offset, and every query on them binds offsets too. These tests run the toggle and the month fetch
 * across the whole matrix of PHP default zone x PostgreSQL session zone, and each cell must give the same answer.
 *
 * A "UTC session" is made with libpq's PGTZ, whose startup setting outranks the database's own default, on a second
 * EntityManager built by the app's own factory (so a second connection) inside a transaction that is rolled back.
 */
final class SessionZoneTest extends DatabaseTestCase
{
    private string $phpZone;

    /** @var list<EntityManager> the second connections a test opened; rolled back and closed in tearDown */
    private array $fresh = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->phpZone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->phpZone);
        foreach ($this->fresh as $em) {
            $connection = $em->getConnection();
            while ($connection->isConnected() && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
        }
        $this->fresh = [];
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: ?string}> PHP default zone, PostgreSQL session zone (null: the host's own) */
    public static function zonePairs(): array
    {
        return [
            'php Athens, pg as the host' => ['Europe/Athens', null],
            'php UTC, pg as the host' => ['UTC', null],
            'php Athens, pg UTC' => ['Europe/Athens', 'UTC'],
            'php UTC, pg UTC (a consistent UTC host)' => ['UTC', 'UTC'],
        ];
    }

    /**
     * The EntityManager the test works on: the suite's own, or a fresh one whose session starts in $pgZone. Either way
     * everything it does is inside a transaction that the test rolls back.
     */
    private function entityManager(?string $pgZone): EntityManager
    {
        if ($pgZone === null) {
            return $this->em;
        }

        $before = getenv('PGTZ');
        putenv('PGTZ=' . $pgZone);
        try {
            /** @var EntityManager $fresh */
            $fresh = $this->container->make(EntityManager::class);
            $connection = $fresh->getConnection();
            $connection->setNestTransactionsWithSavepoints(true);
            $connection->beginTransaction();
            $this->assertSame($pgZone, $connection->fetchOne('SHOW TimeZone'), 'the probe session really starts in that zone');
        } finally {
            $before === false ? putenv('PGTZ') : putenv('PGTZ=' . $before);
        }
        $this->fresh[] = $fresh;

        return $fresh;
    }

    private function toggleOn(EntityManager $em, User $user, DateTimeImmutable $at): array
    {
        $em->clear();
        $_SESSION['user'] = $user;
        $scans = $em->getRepository(Scan::class);
        $users = $em->getRepository(User::class);
        $action = $this->container->make(ToggleShift::class, [
            'em' => $em,
            'scans' => $scans,
            'users' => $users,
            'hours' => new ListHours($scans, $users),
            'clock' => fn(): DateTimeImmutable => $at,
        ]);
        $response = $action((new ServerRequestFactory())->createServerRequest('POST', '/users-app/api/hours/toggle'), new Response());
        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true);
    }

    /**
     * The reviewer's breaking probe: start 08:30 Athens, end 16:30 Athens. Every cell stores the instants the request
     * named (read back through explicit zones, so no session setting is involved) and answers a whole 8 h shift.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('zonePairs')]
    public function test_a_toggled_shift_is_stored_at_the_instants_of_the_request(string $phpZone, ?string $pgZone): void
    {
        date_default_timezone_set($phpZone);
        $em = $this->entityManager($pgZone);
        $user = StaffEntitiesTest::makeUser($em, 'Zone Person', 'zone-' . bin2hex(random_bytes(4)) . '@example.test');
        $start = new DateTimeImmutable('2026-11-15 08:30:00', HoursSupport::zone());
        $end = new DateTimeImmutable('2026-11-15 16:30:00', HoursSupport::zone());

        $started = $this->toggleOn($em, $user, $start);
        $ended = $this->toggleOn($em, $user, $end);

        $row = $em->getConnection()->fetchAssociative(
            "SELECT to_char(check_in AT TIME ZONE 'Europe/Athens', 'YYYY-MM-DD HH24:MI:SS') AS athens_in,
                    to_char(check_out AT TIME ZONE 'Europe/Athens', 'YYYY-MM-DD HH24:MI:SS') AS athens_out,
                    to_char(check_in AT TIME ZONE 'UTC', 'HH24:MI') AS utc_in,
                    EXTRACT(EPOCH FROM check_in)::bigint AS epoch_in
             FROM scans WHERE user_id = ?",
            [$user->getId()]
        );

        $this->assertSame('started', $started['result']);
        $this->assertSame('2026-11-15 08:30:00', $row['athens_in']);
        $this->assertSame('2026-11-15 16:30:00', $row['athens_out']);
        $this->assertSame('06:30', $row['utc_in'], 'Athens is UTC+2 on 15 Nov: the instant, not the digits, is what is stored');
        $this->assertSame($start->getTimestamp(), (int) $row['epoch_in']);
        $this->assertSame('ended', $ended['result']);
        $this->assertSame(480, $ended['shift']['minutes'], 'a whole 8 h shift, not the 6 h an offset error answers');
        $this->assertEqualsWithDelta(80.0, $ended['shift']['money'], 0.001, '8 h at the user\'s 10 / h');
    }

    /**
     * The month fetch: a check-in at 00:30 Athens on 1 Nov is 22:30Z on 31 Oct. A window bound as wall digits
     * ("2026-11-01 00:00" read in a UTC session) would drop it; bound with its offset it is inside whatever the zones.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('zonePairs')]
    public function test_the_month_window_is_the_instants_it_names(string $phpZone, ?string $pgZone): void
    {
        date_default_timezone_set($phpZone);
        $em = $this->entityManager($pgZone);
        $user = StaffEntitiesTest::makeUser($em, 'Window Person', 'window-' . bin2hex(random_bytes(4)) . '@example.test');
        $zone = HoursSupport::zone();
        foreach (['2026-10-31 23:30:00' => '2026-11-01 01:30:00', '2026-11-01 00:30:00' => '2026-11-01 02:30:00', '2026-11-30 23:30:00' => '2026-12-01 00:30:00', '2026-12-01 00:10:00' => '2026-12-01 01:00:00'] as $in => $out) {
            $em->persist(new Scan(10.0, new DateTime($in, $zone), new DateTime($out, $zone), $user));
        }
        $em->flush();
        $em->clear();

        $found = $em->getRepository(Scan::class)->findUserScans(
            $em->getRepository(User::class)->find($user->getId()),
            new DatePeriod(new DateTimeImmutable('2026-11-01 00:00:00', $zone), new DateInterval('P1D'), new DateTimeImmutable('2026-12-01 00:00:00', $zone))
        );

        $this->assertSame(
            ['2026-11-01 00:30', '2026-11-30 23:30'],
            array_map(fn(Scan $s) => $s->getCheckIn()->setTimezone($zone)->format('Y-m-d H:i'), $found),
            'November in Athens: the 00:30 check-in is in (22:30Z on the 31st), the 00:10 on 1 Dec is out'
        );
    }

    /** What a hydrated scan carries: the instant with the offset PostgreSQL wrote, not a zone the PHP default invented. */
    public function test_a_hydrated_scan_carries_the_instant_with_its_offset(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Hydrate Person', 'hydrate-' . bin2hex(random_bytes(4)) . '@example.test');
        $zone = HoursSupport::zone();
        $scan = new Scan(10.0, new DateTime('2026-11-15 08:30:00', $zone), null, $user);
        $this->em->persist($scan);
        $this->em->flush();
        $id = $scan->getId();
        $this->em->clear();

        $back = $this->em->find(Scan::class, $id)->getCheckIn();

        $this->assertSame((new DateTime('2026-11-15 08:30:00', $zone))->getTimestamp(), $back->getTimestamp());
        $this->assertSame(2 * 3600, $back->getOffset(), 'the offset is the one stored with the instant (Athens in winter)');
    }

    /** A row a raw-SQL writer left with a fraction (`12:00:00.4+02`) still loads: the mapping is no stricter than `datetime` was. */
    public function test_a_scan_with_fractional_seconds_still_hydrates(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Fraction Person', 'fraction-' . bin2hex(random_bytes(4)) . '@example.test');
        $this->em->getConnection()->executeStatement(
            "INSERT INTO scans (user_id, hourly_rate, check_in, check_out) VALUES (?, 10, '2026-11-15 12:00:00.4+02', '2026-11-15 14:30:00.75+02')",
            [$user->getId()]
        );
        $this->em->clear();

        $scan = $this->em->getRepository(Scan::class)->findOneBy(['user' => $user->getId()]);

        $this->assertSame((new DateTime('2026-11-15 12:00:00', HoursSupport::zone()))->getTimestamp(), $scan->getCheckIn()->getTimestamp());
        $this->assertSame(150, $scan->getMinutes(new DateTimeImmutable('2026-11-16 00:00:00', HoursSupport::zone())));
    }
}
