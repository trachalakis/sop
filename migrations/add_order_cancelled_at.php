#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Take-away redesign, Task 2: whole-order cancel. Adds a nullable `orders.cancelled_at timestamptz`.
 *
 * `Order::cancel()` sets `status = 'CANCELLED'` and stamps this column; both report services exclude a row whose
 * `cancelled_at` is set, so a cancelled take-away is never summed as a sale. Nothing is backfilled: no order has
 * ever been cancelled, so every existing row correctly keeps NULL.
 *
 * Runs BEFORE the code (the Order entity maps the column, so every page that loads an order fails without it).
 * Idempotent (ADD COLUMN IF NOT EXISTS). --dry-run runs every step, prints the counts and rolls back (Postgres DDL
 * is transactional, so the column rolls back with it).
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$hasColumn = function () use ($pdo): bool {
    $stmt = $pdo->query(
        "SELECT count(*) FROM information_schema.columns
         WHERE table_name = 'orders' AND column_name = 'cancelled_at'"
    );

    return (int) $stmt->fetchColumn() > 0;
};

try {
    $existed = $hasColumn();
    printf("orders.cancelled_at %s.\n", $existed ? 'is already there, so this run adds nothing' : 'does not exist yet');

    $pdo->beginTransaction();

    $pdo->exec('ALTER TABLE orders ADD COLUMN IF NOT EXISTS cancelled_at timestamptz NULL');
    echo "Column orders.cancelled_at is in place.\n";

    $stamped = (int) $pdo->query('SELECT count(*) FROM orders WHERE cancelled_at IS NOT NULL')->fetchColumn();
    printf("Orders carrying a cancelled_at: %d (nothing is backfilled).\n", $stamped);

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
