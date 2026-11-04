<?php

declare(strict_types=1);

namespace Domain\Enums;

enum ReservationStatus: string
{
    case pending = 'pending';
    case arrived = 'arrived';
    case cancelled = 'cancelled';
    case no_show = 'no_show';

    /**
     * Whether a booking in this state holds its table. A cancelled or no-show booking frees the table, so the
     * overlap rule counts only the two live states.
     */
    public function occupies(): bool
    {
        return $this === self::pending || $this === self::arrived;
    }

    /**
     * The enum for a stored or legacy status, case-insensitively. `CONFIRMED` was the live default before the
     * redesign and means a booking that has not arrived, so it is `pending`; anything unrecognised, empty or null is
     * `pending` too. `migrations/normalise_reservation_status.php` carries its own copy of this mapping (migrations
     * get a bare PDO and no autoloader); a test pins the two together.
     */
    public static function fromLegacy(?string $raw): self
    {
        return match (strtolower(trim((string) $raw))) {
            'cancelled' => self::cancelled,
            'arrived' => self::arrived,
            'no_show' => self::no_show,
            default => self::pending,
        };
    }
}
