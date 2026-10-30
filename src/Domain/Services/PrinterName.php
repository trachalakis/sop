<?php

declare(strict_types=1);

namespace Domain\Services;

/**
 * Whether something a device sent can be used as a printer's name at all (spec 2026-10-29-printer-liveness 1.3, 1.4).
 *
 * One rule, one copy. Both printer endpoints take the device's `ID` and address the database with it —
 * `/printers/status` to find the printer whose health it is about to overwrite, `/printers/sdp` to find the jobs it is
 * about to hand out — so this predicate is what stands between a stranger's string and either forging a printer's
 * health or draining another printer's queue. It lived in both actions, byte-identical, and this programme's own scar
 * is a rule that existed in two copies with different guards.
 *
 * It cannot hide behind a safe `findByName()`: `Sdp` needs the same predicate for `exhaustedFor()`, `strandedFor()` and
 * `nextFor()`, which match `print_jobs.printer` as TEXT and never load a printer row.
 */
final class PrinterName
{
    /**
     * A string Postgres can hold, and compare, as the name it was given.
     *
     * The NUL byte is the reason this is a rule and not a cast. libpq reads a NUL as the end of the string, so a bound
     * parameter of "Bar\0junk" reaches the database as "Bar" and matches the printer called Bar — confirmed through
     * PDO on this install. A string in another encoding would throw out of the query instead. Neither is a printer, so
     * both are refused here rather than handed to a query.
     */
    public static function isAddressable(mixed $name): bool
    {
        return is_string($name)
            && $name !== ''
            && !str_contains($name, "\0")
            && mb_check_encoding($name, 'UTF-8');
    }
}
