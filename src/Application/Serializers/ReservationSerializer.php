<?php

declare(strict_types=1);

namespace Application\Serializers;

use Application\Actions\UsersApp\Api\HoursSupport;
use Domain\Entities\Reservation;

/**
 * One booking as the Reservations app's payload row. Times are ISO 8601 WITH the Athens offset; `status` is the
 * normalised lower-case enum value (a legacy `CONFIRMED` reads `pending`); `tables` is the defensive list of names
 * ({@see Reservation::getTables()}), so a historic serialized value is `[]`. `overlap` is {@see \Domain\Services\ReservationOverlap}'s
 * verdict for this booking, passed in because it is a property of the day, not of the row.
 */
final class ReservationSerializer
{
    public static function row(Reservation $reservation, bool $overlap): array
    {
        $start = HoursSupport::athens($reservation->getDateTime());
        $end = $start->modify('+' . $reservation->getDurationMinutes() . ' minutes');

        return [
            'id' => $reservation->getId(),
            'name' => $reservation->getName(),
            'telephone' => $reservation->getTelephonenumber(),
            'adults' => $reservation->getAdults(),
            'minors' => $reservation->getMinors(),
            'dateTime' => $start->format('c'),
            'durationMinutes' => $reservation->getDurationMinutes(),
            'endTime' => $end->format('c'),
            'status' => $reservation->getStatusEnum()->value,
            'tables' => $reservation->getTables(),
            'customerRequests' => $reservation->getCustomerRequests() ?? '',
            'comments' => $reservation->getComments() ?? '',
            'overlap' => $overlap,
        ];
    }
}
