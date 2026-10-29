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
     * PROVISIONAL. 180 is a guess, not a measurement: the devices' poll interval is configured on the hardware and
     * appears nowhere in this codebase. It was chosen only because Epson's default poll is commonly 30-60 s and three
     * missed polls is a conventional threshold. Replace it with a measurement: each printer records `poll_count` and
     * `poll_counting_since`, so the mean interval is `(now() - poll_counting_since) / poll_count`, readable with one
     * query after a day of data. Take 3x the slowest printer's mean. It is a mean, so it understates jitter, which is
     * why the multiplier is generous rather than tight.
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

    /** Severity ranks; anything not listed ranks above all of them. */
    private const SEVERITY_RANK = ['INFO' => 0, 'WARNING' => 1, 'ERROR' => 2];

    /**
     * 'inactive' | 'seen' | 'notSeen' | 'neverSeen'.
     *
     * Inactive is checked first and derives no badge at all. Never seen (both timestamps null) is not offline: it is
     * the absence of information. Otherwise the newer of the two timestamps is compared with the freshness window; a
     * contact exactly on the window is still within it.
     */
    public static function of(Printer $printer, DateTimeImmutable $now): string
    {
        if (!$printer->getIsActive()) {
            return 'inactive';
        }

        $polled = $printer->getLastPollAt();
        $seen = $printer->getLastSeenAt();

        if ($polled === null && $seen === null) {
            return 'neverSeen';
        }

        $latest = max(array_filter([$polled, $seen]));

        return $now->getTimestamp() - $latest->getTimestamp() <= self::FRESHNESS_SECONDS ? 'seen' : 'notSeen';
    }

    /** A pending job created more than 48 hours ago. Completed and failed jobs are never stranded. */
    public static function isStranded(PrintJob $job, DateTimeImmutable $now): bool
    {
        return $job->getStatus() === PrintJobStatus::pending->value
            && $now->getTimestamp() - $job->getCreatedAt()->getTimestamp() > self::STRANDED_AFTER_SECONDS;
    }

    /**
     * The most severe of the given Epson severities: INFO < WARNING < ERROR < anything unrecognised. An unrecognised
     * value outranks ERROR because it is something this code has never seen, and hiding it would understate. Null for
     * an empty list. Among equally ranked values the first wins.
     *
     * @param string[] $severities
     */
    public static function worstSeverity(array $severities): ?string
    {
        $worst = null;
        $worstRank = -1;
        foreach ($severities as $severity) {
            $rank = self::SEVERITY_RANK[$severity] ?? PHP_INT_MAX;
            if ($rank > $worstRank) {
                $worst = $severity;
                $worstRank = $rank;
            }
        }

        return $worst;
    }
}
