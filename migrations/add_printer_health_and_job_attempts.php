#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Printer liveness, schema (spec docs/superpowers/specs/2026-10-29-printer-liveness-design.md 1.2).
 *
 *  1. Refuses, before changing anything, if two printers share a name: the print queue is addressed by the printer's
 *     NAME (print_jobs.printer is a varchar holding it), so same-named printers make every job for them ambiguous,
 *     and the unique index in step 4 could not be built over them anyway. The duplicates are printed.
 *  2. Adds the six health columns to `printers` and the three attempt columns to `print_jobs` (IF NOT EXISTS).
 *  3. printers.printer_type becomes NOT NULL DEFAULT 'server_direct_print': the entity types it as a non-nullable
 *     enum, so a NULL row would throw on hydration. Any NULL row is given the default first (there are none today:
 *     all four rows already hold it) and the count is printed.
 *  4. Adds the unique index on printers.name that `Printer.php` has always declared and the database never had.
 *  5. Marks every `pending` job older than 48 hours as `failed`, with a reason, and prints the count by printer
 *     before and after. Printing a five-month-old bill is worse than failing it, and the owner needs to see what
 *     was lost rather than hear it come out of a printer. 48 hours, not 1, so a genuinely recent job in flight
 *     during the deploy is not failed under the device's feet.
 *
 * Idempotent: every column and the index are IF NOT EXISTS, SET NOT NULL / SET DEFAULT are no-ops the second time,
 * and a second run finds no stale pending job. --dry-run runs every step, prints the counts and rolls back
 * (Postgres DDL is transactional, so the columns and the index roll back with it).
 *
 * What the 37 stranded jobs do and do not prove (spec 0.2): they prove nothing ever retries, expires or reports a
 * job; they do NOT prove the queue has never printed, because completed rows can be deleted by hand.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

// Twin of `PrinterHealth::STRANDED_AFTER_SECONDS` (src/Domain/Services/PrinterHealth.php): two definitions of the one
// age past which a pending job is treated as stranded, because this script is standalone, its bootstrap hands over
// a bare PDO and no autoloader is loaded, so the constant is not reachable from here. Change one and go and change
// the other. (Same resolution as `FORMAT_CHANGED_AT`, which lives in ReportPeriod and in a migration.)
//
// THIS is the unguarded half of that pair. A unit test asserts the value of the constant in PrinterHealth, so editing
// that one and forgetting this file goes red; nothing tests this script, so editing this one alone ships green.
const STRANDED_AFTER_SECONDS = 48 * 3600;
const STRANDED_ERROR = 'stranded: queued before printer health was recorded';

/** Pending jobs older than the threshold, as [printer => count]. */
$strandedByPrinter = function () use ($pdo): array {
    $stmt = $pdo->prepare(
        "SELECT COALESCE(printer, '(none)') AS printer, count(*) AS n
         FROM print_jobs
         WHERE status = 'pending' AND created_at < now() - make_interval(secs => :seconds)
         GROUP BY printer ORDER BY printer"
    );
    $stmt->execute(['seconds' => STRANDED_AFTER_SECONDS]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
};
/** Jobs this migration failed, as [printer => count]. */
$failedByPrinter = function () use ($pdo): array {
    $stmt = $pdo->prepare(
        "SELECT COALESCE(printer, '(none)') AS printer, count(*) AS n
         FROM print_jobs
         WHERE status = 'failed' AND error = :error
         GROUP BY printer ORDER BY printer"
    );
    $stmt->execute(['error' => STRANDED_ERROR]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
};
$printCounts = function (string $label, array $counts): void {
    printf("%s: %d\n", $label, array_sum($counts));
    foreach ($counts as $printer => $n) {
        printf("  %-20s %d\n", $printer, $n);
    }
};

try {
    // 1. Refuse over duplicate names, before touching anything.
    $duplicates = $pdo->query(
        'SELECT name, count(*) AS n FROM printers GROUP BY name HAVING count(*) > 1 ORDER BY name'
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($duplicates !== []) {
        fwrite(STDERR, "Refusing to run: these printer names are used by more than one printer, and the print queue is "
            . "addressed by name, so every job for them is ambiguous. Rename or remove the extras, then re-run:\n");
        foreach ($duplicates as $name => $n) {
            fwrite(STDERR, sprintf("  '%s' x%d\n", $name, $n));
        }
        exit(1);
    }
    echo "No two printers share a name.\n";

    $pdo->beginTransaction();

    // 2. Columns.
    foreach ([
        'last_poll_at timestamptz NULL',
        'last_seen_at timestamptz NULL',
        'last_status varchar(32) NULL',
        'last_error varchar(255) NULL',
        'poll_count integer NOT NULL DEFAULT 0',
        'poll_counting_since timestamptz NULL',
    ] as $column) {
        $pdo->exec("ALTER TABLE printers ADD COLUMN IF NOT EXISTS {$column}");
    }
    foreach ([
        'attempts integer NOT NULL DEFAULT 0',
        'last_attempted_at timestamptz NULL',
        'error varchar(255) NULL',
    ] as $column) {
        $pdo->exec("ALTER TABLE print_jobs ADD COLUMN IF NOT EXISTS {$column}");
    }
    echo "Added the health columns to printers and the attempt columns to print_jobs.\n";

    // 3. printer_type: default, backfill, NOT NULL.
    $pdo->exec("ALTER TABLE printers ALTER COLUMN printer_type SET DEFAULT 'server_direct_print'");
    $backfilled = $pdo->exec("UPDATE printers SET printer_type = 'server_direct_print' WHERE printer_type IS NULL");
    $pdo->exec('ALTER TABLE printers ALTER COLUMN printer_type SET NOT NULL');
    printf("printer_type is NOT NULL DEFAULT 'server_direct_print' (%d NULL row(s) given the default).\n", $backfilled);

    // 4. Unique index on the name the queue is addressed by.
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS printers_name_unique ON printers (name)');
    echo "Unique index printers_name_unique is in place.\n";

    // 5. Fail the stranded jobs.
    $before = $strandedByPrinter();
    $printCounts(sprintf('Pending jobs older than %d hours, before', STRANDED_AFTER_SECONDS / 3600), $before);
    $update = $pdo->prepare(
        "UPDATE print_jobs SET status = 'failed', error = :error
         WHERE status = 'pending' AND created_at < now() - make_interval(secs => :seconds)"
    );
    $update->execute(['error' => STRANDED_ERROR, 'seconds' => STRANDED_AFTER_SECONDS]);
    $failed = $update->rowCount();
    if ($failed !== array_sum($before)) {
        throw new RuntimeException(sprintf('Marked %d jobs failed but counted %d beforehand', $failed, array_sum($before)));
    }
    $printCounts('Pending jobs older than the threshold, after', $strandedByPrinter());
    // The standing total of rows carrying this reason, not this run's work: on a second run it is the same number
    // again, which must not read as "it just failed 37 more".
    $printCounts('Jobs failed as stranded in total (this run and any before it)', $failedByPrinter());

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing written.\n";
    } else {
        $pdo->commit();
        echo "Migration completed successfully.\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
