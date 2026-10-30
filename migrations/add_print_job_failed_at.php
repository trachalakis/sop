#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Printer liveness, follow-up schema: `print_jobs.failed_at` (spec
 * docs/superpowers/specs/2026-10-29-printer-liveness-design.md 1.5).
 *
 *  1. Adds a nullable `failed_at timestamptz` to `print_jobs` (IF NOT EXISTS).
 *  2. Prints how many `failed` rows carry a time and how many do not, before and after. It writes NOTHING into the
 *     new column.
 *
 * Why no backfill. `/admin/print-jobs` shows a failure for seven days after it FAILED, not after it was created: a
 * job that sat `pending` through a three-week outage and is then failed by the retry ceiling has a `created_at` far
 * outside that window and would vanish from the page at the moment it stopped being recoverable. Keying the window
 * on `failed_at` fixes that, and it also covers a job failed for being stranded, which was never handed out and so
 * has `last_attempted_at` NULL.
 *
 * The rows already `failed` when this runs — the 37 the previous migration stranded, created between 2026-05-14 and
 * 2026-10-09 — get NULL, deliberately. Nothing recorded when they were failed, so any value written here would be a
 * guess the page would then display as a fact. NULL fails the `>=` comparison naturally, so they stay off the page
 * exactly as spec 1.5 intends, and the owner already has their content from the previous migration's output.
 *
 * Idempotent: the column is IF NOT EXISTS and nothing else is written, so a second run reports the same counts and
 * changes nothing. --dry-run runs every step, prints the counts and rolls back (Postgres DDL is transactional, so
 * the column rolls back with it).
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

/** Does print_jobs have the column yet? */
$hasColumn = function () use ($pdo): bool {
    $stmt = $pdo->query(
        "SELECT count(*) FROM information_schema.columns
         WHERE table_name = 'print_jobs' AND column_name = 'failed_at'"
    );

    return (int) $stmt->fetchColumn() > 0;
};

/** [failed rows, of them with a failed_at]. Only callable once the column exists. */
$failedCounts = function () use ($pdo): array {
    $row = $pdo->query(
        "SELECT count(*) AS failed, count(failed_at) AS stamped FROM print_jobs WHERE status = 'failed'"
    )->fetch(PDO::FETCH_ASSOC);

    return [(int) $row['failed'], (int) $row['stamped']];
};

try {
    $existed = $hasColumn();
    printf("print_jobs.failed_at %s.\n", $existed ? 'is already there, so this run adds nothing' : 'does not exist yet');

    $pdo->beginTransaction();

    $pdo->exec('ALTER TABLE print_jobs ADD COLUMN IF NOT EXISTS failed_at timestamptz NULL');
    echo "Column print_jobs.failed_at is in place.\n";

    [$failed, $stamped] = $failedCounts();
    printf("Failed jobs: %d, of which %d carry a failed_at and %d do not.\n", $failed, $stamped, $failed - $stamped);
    printf(
        "Nothing is backfilled: those %d row(s) keep failed_at NULL, so /admin/print-jobs excludes them, as spec 1.5 intends.\n",
        $failed - $stamped
    );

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
