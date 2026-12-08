<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Reservation;
use Domain\Repositories\ReservationsRepository;

/**
 * The one rule for which bookings a waiter may link to a table being opened (spec "Reservation link"): the booking
 * `occupies()` (pending or arrived), no non-cancelled order holds it, it starts within {@see self::WINDOW_MINUTES}
 * either side of now (inclusive: exactly 60 is in, 61 is out), and its `tables` names the table or is empty.
 * Bookings that name the table come first, then table-less ones, each by time then id.
 *
 * A booking's `date_time` is an offset-less Athens wall time; it is read as the Reservations app reads it
 * ({@see HoursSupport::athens()}), and the window is bound as instants by
 * {@see ReservationsRepository::reservationsForTradingDay()}.
 */
final class ReservationLink
{
    public const WINDOW_MINUTES = 60;

    public function __construct(
        private ReservationsRepository $reservations,
        private EntityManager $em,
    ) {
    }

    /** @return list<Reservation> */
    public function candidatesFor(string $tableName, DateTimeImmutable $now): array
    {
        return self::forTable($this->windowBookings($now), $tableName);
    }

    public function isCandidate(Reservation $reservation, string $tableName, DateTimeImmutable $now): bool
    {
        foreach ($this->candidatesFor($tableName, $now) as $candidate) {
            if ($candidate->getId() === $reservation->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every live, unheld booking starting within the window, oldest first: the table-independent half of the rule,
     * read once so the board can offer it to every free table.
     *
     * @return list<Reservation>
     */
    public function windowBookings(DateTimeImmutable $now): array
    {
        $now = HoursSupport::athens($now);
        $span = self::WINDOW_MINUTES * 60;
        // The repository window is half-open, so it is padded a second past the inclusive edge and trimmed below.
        $rows = $this->reservations->reservationsForTradingDay(
            $now->modify('-' . $span . ' seconds'),
            $now->modify('+' . ($span + 1) . ' seconds'),
        );

        $live = [];
        foreach ($rows as $row) {
            if (!$row->getStatusEnum()->occupies()) {
                continue;
            }
            if (abs(HoursSupport::athens($row->getDateTime())->getTimestamp() - $now->getTimestamp()) > $span) {
                continue;
            }
            $live[] = $row;
        }
        $held = $this->heldIds($live);

        return array_values(array_filter($live, static fn(Reservation $r): bool => !isset($held[$r->getId()])));
    }

    /**
     * @param list<Reservation> $bookings from {@see self::windowBookings()}
     * @return list<Reservation> named-first, then table-less
     */
    public static function forTable(array $bookings, string $tableName): array
    {
        $named = [];
        $loose = [];
        foreach ($bookings as $booking) {
            $tables = $booking->getTables();
            if ($tables === []) {
                $loose[] = $booking;
            } elseif (in_array($tableName, $tables, true)) {
                $named[] = $booking;
            }
        }

        return [...$named, ...$loose];
    }

    /**
     * Ids (as keys) of the bookings some non-cancelled order already holds. A closed (paid) order still holds its
     * booking: the party came and was served.
     *
     * @param list<Reservation> $bookings
     * @return array<int, true>
     */
    public function heldIds(array $bookings): array
    {
        if ($bookings === []) {
            return [];
        }
        $ids = $this->em->createQuery(
            "SELECT IDENTITY(o.reservation) FROM Domain\\Entities\\Order o WHERE o.reservation IN (:r) AND o.cancelledAt IS NULL AND o.status <> 'CANCELLED'"
        )->setParameter('r', $bookings)->getSingleColumnResult();

        $held = [];
        foreach ($ids as $id) {
            $held[(int) $id] = true;
        }

        return $held;
    }

    public static function time(DateTimeInterface $dateTime): string
    {
        return HoursSupport::athens($dateTime)->format('H:i');
    }
}
