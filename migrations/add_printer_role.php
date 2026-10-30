#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Printers page, schema: `printers.role` (spec docs/superpowers/specs/2026-10-30-printers-page-design.md 1.1).
 *
 *  1. Adds `role varchar(16) NOT NULL DEFAULT 'kitchen'` to `printers` (IF NOT EXISTS). A label for how the Printers
 *     page groups a printer: kitchen | bar | bill.
 *  2. Only when this run added the column: `UPDATE printers SET role = 'bill' WHERE is_receipt_printer`. Everything else
 *     keeps the default, `kitchen`. Prints the resulting count per role.
 *
 * It writes NEITHER `is_receipt_printer` NOR `is_utility_printer`, here or ever from `role`: the shopping-lists app
 * finds its printer through `is_utility_printer`, and both (receipt=f, utility=f) and (f, t) map onto `kitchen`, so no
 * pair of booleans could be derived back from a role.
 *
 * Idempotent: the column is IF NOT EXISTS and the UPDATE runs only on the run that added it, so a second run reports
 * the same counts, adds nothing, and does not reset a role the owner has since set to `bar`. --dry-run runs every
 * step, prints the counts and rolls back (Postgres DDL is transactional, so the column rolls back with it).
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

/** Does printers have the column yet? */
$hasColumn = function () use ($pdo): bool {
    $stmt = $pdo->query(
        "SELECT count(*) FROM information_schema.columns
         WHERE table_name = 'printers' AND column_name = 'role'"
    );

    return (int) $stmt->fetchColumn() > 0;
};

try {
    $existed = $hasColumn();
    printf("printers.role %s.\n", $existed ? 'is already there, so this run adds nothing' : 'does not exist yet');

    $pdo->beginTransaction();

    $pdo->exec("ALTER TABLE printers ADD COLUMN IF NOT EXISTS role varchar(16) NOT NULL DEFAULT 'kitchen'");
    echo "Column printers.role is in place.\n";

    if (!$existed) {
        $bill = $pdo->exec("UPDATE printers SET role = 'bill' WHERE is_receipt_printer");
        printf("Receipt printers mapped to bill: %d.\n", $bill);
    } else {
        echo "Column already existed, so no printer is re-mapped.\n";
    }

    $counts = $pdo->query('SELECT role, count(*) AS n FROM printers GROUP BY role ORDER BY role')
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['bill', 'kitchen', 'bar'] as $role) {
        printf("  %-8s %d printer(s)\n", $role, (int) ($counts[$role] ?? 0));
        unset($counts[$role]);
    }
    foreach ($counts as $role => $n) {
        printf("  %-8s %d printer(s) (unexpected role)\n", $role, (int) $n);
    }
    echo "is_receipt_printer and is_utility_printer are not touched.\n";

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
