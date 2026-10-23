<?php

declare(strict_types=1);

namespace Application\Http;

/**
 * Turns a route placeholder or a query parameter into an id a lookup can safely be given.
 *
 * Every id column in this schema is PostgreSQL `int4`. Casting a digit string straight to `int` lets a value
 * past 2147483647 through, and binding it against such a column makes PostgreSQL raise `22003`, which Doctrine
 * turns into a `DriverException` — a 500 on what is only ever a stale link or a hand-edited URL. Both helpers
 * cap at the column's maximum so an id that cannot possibly exist is reported as "not found" instead.
 */
final class RouteId
{
    /** The largest value a PostgreSQL `int4` column can hold. */
    public const MAX = 2147483647;

    /**
     * A route placeholder as a positive id, or 0 when it is absent, not a positive integer, or out of range.
     *
     * 0 is the no-such-record value the Admin API actions already pass to `find()`, so each one keeps
     * answering its own 404.
     *
     * @param array<string, mixed> $args the route arguments
     */
    public static function of(array $args, string $key = 'id'): int
    {
        return self::from($args[$key] ?? null) ?? 0;
    }

    /**
     * A value as a positive id, or null when it is absent, not a positive integer, or out of range.
     *
     * Null rather than 0, so a caller resolving several keys can tell "no usable id here" from a lookup that
     * found nothing and move on to the next key.
     */
    public static function from(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 && $value <= self::MAX ? $value : null;
        }
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }
        // Compared as a string: a value past PHP_INT_MAX would already have been rounded by a cast.
        if (strlen(ltrim($value, '0')) > strlen((string) self::MAX)) {
            return null;
        }
        $id = (int) $value;

        return $id > 0 && $id <= self::MAX ? $id : null;
    }
}
