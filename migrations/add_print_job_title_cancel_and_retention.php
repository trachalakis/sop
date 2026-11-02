#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * The print-queue page's schema (spec docs/superpowers/specs/2026-11-02-print-queue-page-design.md 1.3, 3).
 *
 *  1. Adds four NULLABLE columns to `print_jobs`, each IF NOT EXISTS:
 *       title         varchar(255)  the human line the page shows, written by the client
 *       created_by    varchar(64)   the session user, written server-side
 *       cancelled_at  timestamptz   written only by PrintJob::cancel()
 *       cancelled_by  varchar(64)   written only by PrintJob::cancel()
 *  2. Adds an index on `print_jobs (status)`: the badge counts by status on every admin page load and the retention
 *     prune selects by it.
 *  3. Prints the row count per status, before and after. It writes NOTHING into the new columns: the existing rows
 *     (the 37 `failed` and the one `pending`) get NULL everywhere, which is what the page's fallback line is for.
 *
 * The new status VALUE, `cancelled`, needs no DDL: `status` is a varchar, not an enum type.
 *
 * Order. This runs BEFORE the code that maps the columns (the repo's normal order, spec 3): every column is nullable,
 * so the old code ignores them and the new code reads NULL until something writes one.
 *
 * Idempotent: every statement is IF NOT EXISTS, so a second run reports the same counts and changes nothing. --dry-run
 * runs every step, prints the counts and rolls back (Postgres DDL is transactional, so the columns and the index roll
 * back with it).
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$columns = [
    'title' => 'varchar(255)',
    'created_by' => 'varchar(64)',
    'cancelled_at' => 'timestamptz',
    'cancelled_by' => 'varchar(64)',
];

/** Which of the four columns print_jobs already has. */
$presentColumns = function () use ($pdo, $columns): array {
    $stmt = $pdo->query(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'print_jobs'"
    );

    return array_values(array_intersect(array_keys($columns), $stmt->fetchAll(PDO::FETCH_COLUMN)));
};

/** Row count per status, as a printable line. */
$statusCounts = function () use ($pdo): string {
    $rows = $pdo->query('SELECT status, count(*) AS n FROM print_jobs GROUP BY status ORDER BY status')
        ->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) {
        return '(no rows)';
    }

    return implode(', ', array_map(static fn (array $r): string => sprintf('%s=%d', $r['status'], $r['n']), $rows));
};

try {
    $existing = $presentColumns();
    printf(
        "print_jobs already has: %s.\n",
        $existing === [] ? 'none of the four columns' : implode(', ', $existing)
    );
    printf("Rows per status before: %s\n", $statusCounts());

    $pdo->beginTransaction();

    foreach ($columns as $name => $type) {
        $pdo->exec(sprintf('ALTER TABLE print_jobs ADD COLUMN IF NOT EXISTS %s %s NULL', $name, $type));
    }
    echo "Columns title, created_by, cancelled_at and cancelled_by are in place.\n";

    $pdo->exec('CREATE INDEX IF NOT EXISTS print_jobs_status_idx ON print_jobs (status)');
    echo "Index print_jobs_status_idx is in place.\n";

    printf("Rows per status after:  %s\n", $statusCounts());
    echo "Nothing is backfilled: every existing row keeps NULL in the four new columns.\n";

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
