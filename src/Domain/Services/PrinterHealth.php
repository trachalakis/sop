<?php

declare(strict_types=1);

namespace Domain\Services;

use DateTimeImmutable;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrintJobStatus;

/**
 * The one place that decides what "seen", "stranded" and "worst severity" mean (spec
 * 2026-10-29-printer-liveness 1.1). The status receiver, the Sdp endpoint and the Printers API all call this; a second
 * definition of any of them elsewhere is a bug.
 */
final class PrinterHealth
{
    /**
     * How recent a poll or status report must be for a printer to count as seen, in seconds.
     *
     * 180 is the accepted value, and it is a reasoned default rather than a measurement: the devices' poll interval is
     * configured on the hardware and appears nowhere in this codebase. It was chosen because Epson's default poll is
     * commonly 30-60 s and three missed polls is a conventional threshold. The liveness spec shipped it marked
     * PROVISIONAL, to be replaced by 3x a measured mean; the owner cannot run that measurement on the production
     * server, so **180 stands and the tests that pin it are deliberate, not a tripwire.**
     *
     * If you ever do want the measurement, the data is already being collected: each printer records `poll_count` and
     * `poll_counting_since`, so the mean interval is `(now() - poll_counting_since) / poll_count`, and the query is in
     * the "After deploying" section of docs/superpowers/plans/2026-10-29-printer-liveness.md. Two cautions if you read
     * it: elapsed time includes downtime, so a printer switched off for hours inflates its mean (which errs generous,
     * and so safe, but is not the device's poll interval); and read several printers over at least a day.
     *
     * What being wrong costs, which is why a default is tolerable: this constant feeds nothing but a display. It is
     * read only by `of()`, whose result is shown as a badge. No retry, no routing, no alert and no write depends on it,
     * so too small means the page cries wolf and too large means a dead printer reads as seen for three minutes --
     * and both sit next to the "last seen" timestamp, which is a fact rather than a judgement.
     */
    public const FRESHNESS_SECONDS = 180;

    /**
     * Age past which a pending job is treated as stranded, in seconds: 48 hours, so a genuinely recent job in flight
     * is never mistaken for one that was lost.
     *
     * Twin of `STRANDED_AFTER_SECONDS` in migrations/add_printer_health_and_job_attempts.php: that script is standalone
     * and gets a bare PDO with no autoloader, so it cannot reach this constant and carries its own copy. Change one and
     * go and change the other.
     */
    public const STRANDED_AFTER_SECONDS = 48 * 3600;

    /** The four states `of()` returns. This file is the one place these words are spelled; callers use the constants. */
    public const SEEN = 'seen';
    public const NOT_SEEN = 'notSeen';
    public const NEVER_SEEN = 'neverSeen';
    public const INACTIVE = 'inactive';

    /**
     * What `worstSeverity()` returns for a severity that is not a usable string (an absent XML attribute is null, a
     * malformed one may be an array). It is a string so the function's null stays unambiguous: null means "no
     * severities at all", never "a fault we could not read".
     */
    public const UNKNOWN_SEVERITY = 'UNKNOWN';

    /** Severity ranks; anything not listed ranks above all of them. */
    private const SEVERITY_RANK = ['INFO' => 0, 'WARNING' => 1, 'ERROR' => 2];

    /**
     * The most recent time the device contacted us, by poll or by status report: the newer of `last_poll_at` and
     * `last_seen_at`, or null if it never has. The one definition of "last seen", so the Printers page's "last seen 40
     * seconds ago" and the badge below cannot disagree.
     */
    public static function lastContact(Printer $printer): ?DateTimeImmutable
    {
        $polled = $printer->getLastPollAt();
        $seen = $printer->getLastSeenAt();

        if ($polled === null || $seen === null) {
            return $polled ?? $seen;
        }

        return $polled >= $seen ? $polled : $seen;
    }

    /**
     * SEEN | NOT_SEEN | NEVER_SEEN | INACTIVE.
     *
     * Inactive is checked first and derives no badge at all. Never seen (no contact at all) is not offline: it is the
     * absence of information. Otherwise the last contact is compared with the freshness window, to the microsecond
     * so it agrees with SQL; a contact exactly on the window is still within it.
     */
    public static function of(Printer $printer, DateTimeImmutable $now): string
    {
        if (!$printer->getIsActive()) {
            return self::INACTIVE;
        }

        $contact = self::lastContact($printer);
        if ($contact === null) {
            return self::NEVER_SEEN;
        }

        return $contact->modify('+' . self::FRESHNESS_SECONDS . ' seconds') >= $now ? self::SEEN : self::NOT_SEEN;
    }

    /**
     * A pending job created more than 48 hours ago, to the microsecond, as the migration's SQL has it
     * (`created_at < now() - 48h`). Completed and failed jobs are never stranded.
     *
     * `print_jobs.created_at` is nullable in the database although the entity types it non-nullable, and
     * `/admin/print-jobs` now publishes every pending job ever, so one NULL row would be a PERMANENT 500 on that page
     * rather than an hour of one. A job whose age is unknown is not claimed to be stranded; it still lists, with the
     * plain pending badge, which is the honest answer and not a hidden row.
     */
    public static function isStranded(PrintJob $job, DateTimeImmutable $now): bool
    {
        if ($job->getStatus() !== PrintJobStatus::pending->value) {
            return false;
        }

        return $job->hasCreatedAt()
            && $job->getCreatedAt()->modify('+' . self::STRANDED_AFTER_SECONDS . ' seconds') < $now;
    }

    /**
     * The most severe of the given Epson severities: INFO < WARNING < ERROR < anything unrecognised. An unrecognised
     * value outranks ERROR because it is something this code has never seen, and hiding it would understate.
     *
     * A severity that is not a string is unknown too, and is returned as UNKNOWN_SEVERITY, never as null: callers
     * branch on null to mean "nothing to report" and clear the printer's recorded fault, so a device reporting a fault
     * it cannot name must not read as all clear. A Stringable (a SimpleXML attribute) is read as its text. The return
     * is null only for an empty list. Among equally ranked values the first wins.
     *
     * @param array<mixed> $severities
     */
    public static function worstSeverity(array $severities): ?string
    {
        $worst = null;
        $worstRank = -1;
        foreach ($severities as $severity) {
            if ($severity instanceof \Stringable) {
                $severity = (string) $severity;
            }
            if (!is_string($severity)) {
                $severity = self::UNKNOWN_SEVERITY;
            }
            $rank = self::SEVERITY_RANK[$severity] ?? PHP_INT_MAX;
            if ($rank > $worstRank) {
                $worst = $severity;
                $worstRank = $rank;
            }
        }

        return $worst;
    }
}
