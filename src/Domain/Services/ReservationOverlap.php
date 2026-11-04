<?php

declare(strict_types=1);

namespace Domain\Services;

use Domain\Entities\Reservation;

/**
 * The ONE overlap rule of the Reservations app (spec 2026-11-05, Builder-check resolutions). The read payload, every
 * write answer and (re-computed client-side for a live drag preview) the timeline all read this and nothing else.
 *
 * Two bookings conflict when they
 *   - share a table NAME (a joined booking holds two names and clashes on either),
 *   - both occupy their table: pending or arrived -- cancelled and no_show free it ({@see \Domain\Enums\ReservationStatus::occupies()}),
 *   - and their HALF-OPEN intervals [start, start + duration) overlap, so a booking that ends exactly when the next
 *     starts does not clash with it.
 *
 * It is a warning only, never a block; it flags BOTH sides of a clash.
 */
final class ReservationOverlap
{
    public static function conflicts(Reservation $a, Reservation $b): bool
    {
        if (!$a->getStatusEnum()->occupies() || !$b->getStatusEnum()->occupies()) {
            return false;
        }
        if (array_intersect($a->getTables(), $b->getTables()) === []) {
            return false;
        }

        $aStart = $a->getDateTime()->getTimestamp();
        $bStart = $b->getDateTime()->getTimestamp();
        $aEnd = $aStart + $a->getDurationMinutes() * 60;
        $bEnd = $bStart + $b->getDurationMinutes() * 60;

        return $aStart < $bEnd && $bStart < $aEnd;
    }

    /**
     * Which of these bookings are in a clash, keyed by reservation id (every id is present; true on BOTH sides of
     * each clash). O(n^2), which is nothing for one trading day.
     *
     * @param Reservation[] $reservations
     * @return array<int,bool>
     */
    public static function flag(array $reservations): array
    {
        $reservations = array_values($reservations);
        $flags = [];
        foreach ($reservations as $reservation) {
            $flags[$reservation->getId()] = false;
        }

        $count = count($reservations);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if (self::conflicts($reservations[$i], $reservations[$j])) {
                    $flags[$reservations[$i]->getId()] = true;
                    $flags[$reservations[$j]->getId()] = true;
                }
            }
        }

        return $flags;
    }
}
