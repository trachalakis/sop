<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Actions\UsersApp\Api\ToggleShift;
use Application\Database\PinnedSessionZone;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * The app's stored times must not depend on the database's own default zone (final review I1).
 *
 * `scans.check_in` is a `timestamptz` mapped as a zone-less `datetime`: DBAL sends the PHP object's wall-clock digits
 * with no offset, and PostgreSQL reads them in the SESSION zone. The live database happened to carry an uncommitted
 * `ALTER DATABASE ... SET TimeZone = 'Europe/Athens'`; a database without it (a fresh DDEV one says UTC) stored every
 * shift the phone wrote 2-3 hours early, and answered a finished 8 h shift as 6 h. The connection now pins Athens
 * itself ({@see PinnedSessionZone}); these tests hold it there.
 */
final class SessionZoneTest extends DatabaseTestCase
{
    public function test_the_apps_connection_runs_in_athens_time(): void
    {
        $this->assertSame('Europe/Athens', $this->em->getConnection()->fetchOne('SHOW TimeZone'));
    }

    /**
     * The one that bites on a database whose default is NOT Athens: libpq's PGTZ starts the session in UTC (a client
     * startup setting outranks `ALTER DATABASE`, so this stands in for a fresh server), and a connection the app
     * builds must still end up in Athens, which only the connect-time `SET TIME ZONE` can do.
     */
    public function test_a_connection_that_starts_in_utc_is_pinned_to_athens(): void
    {
        $before = getenv('PGTZ');
        putenv('PGTZ=UTC');
        try {
            /** @var EntityManager $fresh a second EntityManager, so a second connection, built by the same factory */
            $fresh = $this->container->make(EntityManager::class);
            $connection = $fresh->getConnection();
            try {
                $this->assertSame('Europe/Athens', $connection->fetchOne('SHOW TimeZone'));
            } finally {
                $connection->close();
            }
        } finally {
            $before === false ? putenv('PGTZ') : putenv('PGTZ=' . $before);
        }
    }

    /** The shift the phone writes is stored at the instant the request's Athens `$now` names, read back on a zone-free path. */
    public function test_a_toggled_shift_is_stored_at_the_athens_instant_of_the_request(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Zone Person', 'zone-' . bin2hex(random_bytes(4)) . '@example.test');
        $start = new DateTimeImmutable('2026-11-15 08:30:00', HoursSupport::zone());
        $end = new DateTimeImmutable('2026-11-15 16:30:00', HoursSupport::zone());

        foreach ([$start, $end] as $at) {
            $this->em->clear();
            $_SESSION['user'] = $user;
            $action = $this->container->make(ToggleShift::class, ['clock' => fn(): DateTimeImmutable => $at]);
            $response = $action((new ServerRequestFactory())->createServerRequest('POST', '/users-app/api/hours/toggle'), new Response());
            $this->assertSame(200, $response->getStatusCode());
        }
        $answer = json_decode((string) $response->getBody(), true);

        $row = $this->em->getConnection()->fetchAssociative(
            "SELECT to_char(check_in AT TIME ZONE 'Europe/Athens', 'YYYY-MM-DD HH24:MI:SS') AS athens_in,
                    to_char(check_out AT TIME ZONE 'Europe/Athens', 'YYYY-MM-DD HH24:MI:SS') AS athens_out,
                    to_char(check_in AT TIME ZONE 'UTC', 'HH24:MI') AS utc_in
             FROM scans WHERE user_id = ?",
            [$user->getId()]
        );

        $this->assertSame('2026-11-15 08:30:00', $row['athens_in']);
        $this->assertSame('2026-11-15 16:30:00', $row['athens_out']);
        $this->assertSame('06:30', $row['utc_in'], 'Athens is UTC+2 on 15 Nov: the instant, not the digits, is what is stored');
        $this->assertSame('ended', $answer['result']);
        $this->assertSame(480, $answer['shift']['minutes'], 'a whole 8 h shift, not the 6 h an offset error answers');
    }
}
