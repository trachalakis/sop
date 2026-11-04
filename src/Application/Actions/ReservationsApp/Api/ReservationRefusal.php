<?php

declare(strict_types=1);

namespace Application\Actions\ReservationsApp\Api;

use RuntimeException;

/**
 * A write the Reservations app refuses on purpose: thrown by {@see ReservationWriter} before anything is mutated (so
 * the transaction rolls back and the unit of work is clean), caught by the action, which answers it as the house JSON
 * error. It carries the answer's pieces, not a response.
 */
final class ReservationRefusal extends RuntimeException
{
    /** @param array<string, string> $fields */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }
}
