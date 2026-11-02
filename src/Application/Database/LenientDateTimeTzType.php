<?php

declare(strict_types=1);

namespace Application\Database;

use DateTime;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeTzType;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Exception;

/**
 * `datetimetz` that reads what PostgreSQL really answers for a `timestamptz`.
 *
 * DBAL's own type parses only `Y-m-d H:i:sO`, and PostgreSQL writes a fraction when the stored value has one
 * (`2026-11-15 12:00:00.4+02`), which that format rejects: one such row would 500 every page that loads it. The plain
 * `datetime` type this mapping replaced falls back to `new DateTime($value)` for exactly that case; this type keeps
 * the same tolerance, so changing the mapping to carry offsets does not make the scans table less forgiving.
 * Writing is untouched: the offset still goes out with the instant.
 */
final class LenientDateTimeTzType extends DateTimeTzType
{
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTime
    {
        if ($value === null || $value instanceof DateTime) {
            return $value;
        }

        $dateTime = DateTime::createFromFormat($platform->getDateTimeTzFormatString(), $value);
        if ($dateTime !== false) {
            return $dateTime;
        }

        try {
            return new DateTime($value);
        } catch (Exception $e) {
            throw InvalidFormat::new($value, static::class, $platform->getDateTimeTzFormatString(), $e);
        }
    }
}
