<?php

declare(strict_types=1);

/*
 * Convert the 2023 order entries to the current price format.
 *
 * The old era (2023-05-05 → 2023-11-05, 101,900 entries) stored a line's money in `order_entries.price` and left
 * `menu_item_price` at 0. The current era stores the unit price in `menu_item_price` and never writes `price`.
 * `OrderEntry::getPrice()` once had a branch that read the old column; it is commented out, so today the live code
 * computes about `-discount` for every old row and `/admin/report` shows roughly zero sales for 2023.
 *
 * This migration backfills `menu_item_price` from `price` so the current code reads the old era correctly.
 * `migrations/lib/old_price_format.php` holds the arithmetic and explains why the conversion is possible.
 *
 *   ddev exec php migrations/convert_2023_order_entries_to_current_price_format.php --dry-run --force
 *   ddev exec php migrations/convert_2023_order_entries_to_current_price_format.php
 *
 * The rehearsal is `--dry-run --force`, not `--dry-run` alone. On this install `--dry-run` by itself exits 1: the two
 * quantity-0 rows below block before the verification step, so a rehearsal without `--force` never reaches the
 * thing it exists to check. With `--force` it runs every step, reports the counts and rolls back (101,900 rows,
 * 100,289 converted, 101,898 reproducing their stored total).
 *
 * What it does NOT do:
 *
 *   - It never touches `price`. That column stays as the only record of the original and makes this reversible:
 *     re-running always re-derives `menu_item_price` from `price`, so the migration is idempotent and can be run
 *     again after a partial failure.
 *   - It changes no code. `OrderEntry::getPrice()`'s commented-out branch stays commented out — after this runs
 *     there is nothing for it to do.
 *   - It fixes no other data. Two rows (34415 and 36324) have quantity 0 with a discount of 50 and 20, and the
 *     current formula computes -50 and -20 for them whatever `menu_item_price` says. They are already wrong today,
 *     this migration cannot fix them, and it refuses to commit while they exist unless --force says to proceed.
 *
 * Exit codes: 0 on success or a completed dry run, 1 on any failure or a refusal.
 */

require __DIR__ . '/lib/convert_old_prices.php';   // the conversion itself, shared with convert_2023_orders_to_current_format.php

/** @var PDO $pdo */
/** @var bool $dryRun */
[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$force = in_array('--force', $argv, true);

try {
    $pdo->beginTransaction();

    $result = convertOldPrices($pdo, $force);

    if ($result === 'nothing') {
        $pdo->rollBack();
        exit(0);
    }
    if ($result !== 'ok') {
        $pdo->rollBack();
        exit(1);
    }

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing written.\n";
        exit(0);
    }

    $pdo->commit();
    echo "Done. `price` was left untouched, so this can be run again.\n";
    exit(0);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Migration failed, rolled back. Error: ' . $e->getMessage() . "\n");
    exit(1);
}
