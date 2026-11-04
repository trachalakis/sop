<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTime;
use Domain\Entities\Reservation;
use Domain\Enums\ReservationStatus;
use Tests\Support\DatabaseTestCase;

/**
 * Task 1 of the Reservations redesign: the status enum, the two new columns, and the defensive `tables` read.
 * Raw `tables` values are written with SQL because the setter would normalise them -- the point is what the 2,200
 * historic rows already hold.
 */
final class ReservationEntityTest extends DatabaseTestCase
{
    private function reservation(): Reservation
    {
        $r = new Reservation();
        $r->setName('Entity Test');
        $r->setAdults(2);
        $r->setMinors(0);
        $r->setCreatedAt(new DateTime('2030-01-01 10:00:00'));
        $r->setDateTime(new DateTime('2030-01-02 20:00:00'));
        $r->setEmailAddress(null);
        $r->setComments(null);
        $r->setIsTableLocked(false);
        $r->setStatus('pending');
        $r->setTables([]);
        $r->setTelephoneNumber('6900000000');

        return $r;
    }

    /** Persist a reservation whose `tables` column holds exactly $raw, then read it back through the ORM. */
    private function readBackWithRawTables(?string $raw): Reservation
    {
        $r = $this->reservation();
        $this->em->persist($r);
        $this->em->flush();
        $id = $r->getId();

        $this->em->getConnection()->executeStatement('UPDATE reservations SET tables = :t WHERE id = :id', ['t' => $raw, 'id' => $id]);
        $this->em->clear();

        $found = $this->em->find(Reservation::class, $id);
        $this->assertNotNull($found);

        return $found;
    }

    public function test_from_legacy_maps_every_live_and_lower_case_value(): void
    {
        $map = [
            'PENDING' => ReservationStatus::pending,
            'CONFIRMED' => ReservationStatus::pending,
            'CANCELLED' => ReservationStatus::cancelled,
            'ARRIVED' => ReservationStatus::arrived,
            'NO_SHOW' => ReservationStatus::no_show,
            'pending' => ReservationStatus::pending,
            'confirmed' => ReservationStatus::pending,
            'cancelled' => ReservationStatus::cancelled,
            'arrived' => ReservationStatus::arrived,
            'no_show' => ReservationStatus::no_show,
            'No_Show' => ReservationStatus::no_show,
            '' => ReservationStatus::pending,
            'junk' => ReservationStatus::pending,
            'NO-SHOW' => ReservationStatus::pending,
        ];
        foreach ($map as $raw => $expected) {
            $this->assertSame($expected, ReservationStatus::fromLegacy((string) $raw), "'{$raw}'");
        }
        $this->assertSame(ReservationStatus::pending, ReservationStatus::fromLegacy(null));
    }

    public function test_only_pending_and_arrived_occupy_a_table(): void
    {
        $this->assertTrue(ReservationStatus::pending->occupies());
        $this->assertTrue(ReservationStatus::arrived->occupies());
        $this->assertFalse(ReservationStatus::cancelled->occupies());
        $this->assertFalse(ReservationStatus::no_show->occupies());
    }

    public function test_the_migration_status_mapping_matches_from_legacy(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../migrations/normalise_reservation_status.php');
        $this->assertSame(1, preg_match('/SET status = (CASE lower\(btrim\(status\)\).*?END)/s', $source, $m));
        $case = str_replace('lower(btrim(status))', 'lower(btrim(CAST(:v AS text)))', $m[1]);

        foreach (['PENDING', 'CONFIRMED', 'CANCELLED', 'ARRIVED', 'NO_SHOW', 'weird', '', ' Arrived '] as $raw) {
            $sql = $this->em->getConnection()->fetchOne("SELECT {$case}", ['v' => $raw]);
            $this->assertSame(ReservationStatus::fromLegacy($raw)->value, $sql, "'{$raw}'");
        }
    }

    public function test_the_entity_round_trips_duration_requests_and_status(): void
    {
        $r = $this->reservation();
        $this->assertSame(120, $r->getDurationMinutes(), 'a new booking defaults to a two-hour sitting');
        $this->assertNull($r->getCustomerRequests());

        $r->setDurationMinutes(90);
        $r->setCustomerRequests('Window seat, high chair');
        $r->setStatusEnum(ReservationStatus::no_show);
        $this->em->persist($r);
        $this->em->flush();
        $id = $r->getId();
        $this->em->clear();

        $found = $this->em->find(Reservation::class, $id);
        $this->assertSame(90, $found->getDurationMinutes());
        $this->assertSame('Window seat, high chair', $found->getCustomerRequests());
        $this->assertSame('no_show', $found->getStatus());
        $this->assertSame(ReservationStatus::no_show, $found->getStatusEnum());
    }

    public function test_a_legacy_status_string_reads_through_the_enum(): void
    {
        $r = $this->reservation();
        $r->setStatus('CONFIRMED');
        $this->assertSame(ReservationStatus::pending, $r->getStatusEnum());
    }

    public function test_tables_decodes_a_clean_comma_list(): void
    {
        $this->assertSame(['01', '14A'], $this->readBackWithRawTables('01,14A')->getTables());
    }

    public function test_tables_is_empty_for_a_php_serialized_legacy_value(): void
    {
        $this->assertSame([], $this->readBackWithRawTables('a:1:{i:0;s:2:"41";}')->getTables());
        $this->assertSame([], $this->readBackWithRawTables('a:2:{i:0;s:2:"41";i:1;s:2:"42";}')->getTables());
    }

    public function test_tables_is_empty_for_serialized_null_null_and_empty(): void
    {
        $this->assertSame([], $this->readBackWithRawTables('N;')->getTables());
        $this->assertSame([], $this->readBackWithRawTables(null)->getTables());
        $this->assertSame([], $this->readBackWithRawTables('')->getTables());
    }
}
