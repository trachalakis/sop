#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * VAT on the order line (2026-12-16): an order entry keeps the VAT rate its item was sold at, the way it already
 * keeps the price (`menu_item_price`).
 *
 *  - `order_entries.vat_percent` NUMERIC(5,2) NULL — the percentage at the moment of sale. THIS is the record: it
 *    does not move when the rate is re-priced, renamed or deleted, or when the item is given another rate.
 *  - `order_entries.vat_rate_id` INTEGER NULL REFERENCES vat_rates(id) ON DELETE SET NULL — which rate that was,
 *    for its name on the report. A deleted rate leaves the percentage behind.
 *
 * Nothing is backfilled: every existing line stays NULL (no menu item named a rate before this), and the Reports
 * page falls back to the item's current rate for a line with no copy. Both columns are nullable with no default,
 * so adding them rewrites nothing. Idempotent (IF NOT EXISTS). --dry-run runs every step, prints the summary and
 * rolls back (Postgres DDL is transactional).
 *
 * Runs BEFORE the code: OrderEntry maps both columns, so every page that loads an order fails without them.
 * Needs `vat_rates` (migrations/add_vat_rates.php) to exist.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$hasColumn = fn (string $column): bool => (bool) $pdo->query(
    "SELECT count(*) FROM information_schema.columns
     WHERE table_schema = current_schema() AND table_name = 'order_entries' AND column_name = " . $pdo->quote($column)
)->fetchColumn();

try {
    if (!(bool) $pdo->query("SELECT to_regclass('vat_rates') IS NOT NULL")->fetchColumn()) {
        throw new RuntimeException('vat_rates does not exist: run migrations/add_vat_rates.php first');
    }

    $hadPercent = $hasColumn('vat_percent');
    $hadRate = $hasColumn('vat_rate_id');
    printf(
        "order_entries.vat_percent %s; order_entries.vat_rate_id %s.\n",
        $hadPercent ? 'already exists' : 'does not exist yet',
        $hadRate ? 'already exists' : 'does not exist yet'
    );

    $pdo->beginTransaction();

    $pdo->exec('ALTER TABLE order_entries ADD COLUMN IF NOT EXISTS vat_percent NUMERIC(5,2) NULL');
    $pdo->exec('ALTER TABLE order_entries ADD COLUMN IF NOT EXISTS vat_rate_id INTEGER NULL REFERENCES vat_rates(id) ON DELETE SET NULL');

    $verb = fn (bool $existed): string => $existed ? 'Kept existing' : ($dryRun ? 'Would add' : 'Added');
    printf("%s order_entries.vat_percent.\n", $verb($hadPercent));
    printf("%s order_entries.vat_rate_id.\n", $verb($hadRate));
    printf(
        "%d of %d order lines carry a VAT percentage.\n",
        (int) $pdo->query('SELECT count(*) FROM order_entries WHERE vat_percent IS NOT NULL')->fetchColumn(),
        (int) $pdo->query('SELECT count(*) FROM order_entries')->fetchColumn()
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
