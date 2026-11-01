#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Routing moves to menu administration (spec docs/superpowers/specs/2026-11-01-routing-moves-to-menu-admin-design.md
 * 1.1 and 3): drops `printers.role`.
 *
 * `role` was only ever a label (kitchen | bar | bill). Nothing that prints reads it -- `receipt-canvas.js` branches on
 * `is_receipt_printer` and nothing else -- and `bill` was `is_receipt_printer` spelled twice. `is_receipt_printer` and
 * `is_utility_printer` stay and are not touched.
 *
 * **Run this AFTER the code that stops mapping the column is deployed, the opposite of every other migration here.**
 * `Printer::$role` used to be a non-nullable mapped column: with the column gone and the old entity still mapping it,
 * every page that loads a printer fails. The deploy order is in the spec, section 3.
 *
 * The values are reconstructible, so dropping loses nothing. Every one is derivable from `is_receipt_printer`: `bill`
 * iff the printer is a receipt printer, else `kitchen`. No `bar` row exists on this install. Re-adding the column
 * (`migrations/add_printer_role.php`) maps the receipt printers to `bill` and leaves the rest `kitchen`, which is
 * exactly the data that is dropped here. Before dropping, this prints the per-role counts, and how many printers hold a
 * role that is NOT the one derivable from the boolean (expected 0), so the figures are recorded in this script's own
 * output. If that number is not 0, the data is not reconstructible and the owner should be told before the drop is
 * kept.
 *
 * Idempotent: `DROP COLUMN IF EXISTS`; on a database without the column it says so and changes nothing. --dry-run runs
 * every step, prints the counts and rolls back (Postgres DDL is transactional, so the column comes back with it).
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

/** Does printers have the column? */
$hasColumn = function () use ($pdo): bool {
    $stmt = $pdo->query(
        "SELECT count(*) FROM information_schema.columns
         WHERE table_name = 'printers' AND column_name = 'role'"
    );

    return (int) $stmt->fetchColumn() > 0;
};

try {
    $existed = $hasColumn();
    printf("printers.role %s.\n", $existed ? 'exists' : 'is already gone, so this run drops nothing');

    $pdo->beginTransaction();

    if ($existed) {
        // The one place that reads the column, and only to record what is about to be dropped.
        $counts = $pdo->query('SELECT role, count(*) AS n FROM printers GROUP BY role ORDER BY role')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        echo "Printers per role, before the drop:\n";
        foreach (['bill', 'kitchen', 'bar'] as $role) {
            printf("  %-8s %d printer(s)\n", $role, (int) ($counts[$role] ?? 0));
            unset($counts[$role]);
        }
        foreach ($counts as $role => $n) {
            printf("  %-8s %d printer(s) (unexpected role)\n", $role, (int) $n);
        }

        // bill iff receipt: a row where the stored role is not what the boolean alone would give back, ignoring the
        // kitchen/bar distinction, which the boolean cannot say and nothing reads.
        $disagree = (int) $pdo->query(
            "SELECT count(*) FROM printers WHERE (role = 'bill') <> is_receipt_printer"
        )->fetchColumn();
        printf("Printers whose role is not derivable from is_receipt_printer (bill iff receipt): %d.\n", $disagree);
    }

    $pdo->exec('ALTER TABLE printers DROP COLUMN IF EXISTS role');
    echo "Column printers.role is gone.\n";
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
