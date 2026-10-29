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

require __DIR__ . '/lib/old_price_format.php';

/** @var PDO $pdo */
/** @var bool $dryRun */
[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$force = in_array('--force', $argv, true);

// Twin of `ReportPeriod::FORMAT_CHANGED_AT` (src/Application/Services/ReportPeriod.php): two definitions of the one
// date that decides what is reportable, because this script is standalone and does not load the application's
// autoloader. Change one and go and change the other.
// The spec's constant (docs/superpowers/specs/2026-10-27-reports-page-design.md §0.1.1). Any date inside the
// six-month hole is equivalent, and a constant is used rather than detecting `menu_item_price = 0`, which would
// silently change behaviour the day a row is backfilled by hand.
const FORMAT_CHANGED_AT = '2024-01-01';

try {
    $pdo->beginTransaction();

    $rows = $pdo->query(
        "SELECT e.id,
                e.order_id,
                e.quantity,
                e.weight,
                e.price,
                e.discount,
                COALESCE((SELECT sum(x.price) FROM order_entry_extras x WHERE x.order_entry_id = e.id), 0) AS extras
         FROM order_entries e
         JOIN orders o ON o.id = e.order_id
         WHERE o.created_at < '" . FORMAT_CHANGED_AT . "'
         ORDER BY e.id"
    )->fetchAll(PDO::FETCH_ASSOC);

    echo count($rows) . " order entries in the old format.\n";

    if ($rows === []) {
        echo "Nothing to convert.\n";
        $pdo->rollBack();
        exit(0);
    }

    $update = $pdo->prepare('UPDATE order_entries SET menu_item_price = :mip WHERE id = :id');

    $converted = 0;
    $unrecoverable = [];
    $mismatched = [];
    $negative = [];

    foreach ($rows as $row) {
        $quantity = (int) $row['quantity'];
        $weight   = $row['weight'] === null ? null : (int) $row['weight'];
        $stored   = (float) $row['price'];
        $discount = (float) $row['discount'];
        $extras   = (float) $row['extras'];

        $mip = invertOldLineTotal($stored, $quantity, $weight, $discount, $extras);

        if ($mip === null) {
            // quantity 0: no unit price can reproduce a total. Harmless when the total is 0 too, which is all but
            // two of them; those two are reported below and are already wrong under the current code.
            if (!oldRowRoundTrips($stored, 0.0, $quantity, $weight, $discount, $extras)) {
                $unrecoverable[] = $row;
            }
            $update->execute([':mip' => 0, ':id' => $row['id']]);
            continue;
        }

        if (!oldRowRoundTrips($stored, $mip, $quantity, $weight, $discount, $extras)) {
            $mismatched[] = $row + ['recovered' => $mip];
            continue;
        }

        if ($mip < 0) {
            // Mathematically correct and semantically odd: a negative discount (a surcharge) recovers a negative
            // unit price. The money is right, which is what the format conversion is about, so it is converted
            // and reported rather than refused.
            $negative[] = $row + ['recovered' => $mip];
        }

        $update->execute([':mip' => $mip, ':id' => $row['id']]);
        $converted++;
    }

    echo "{$converted} converted.\n";

    if ($negative !== []) {
        echo count($negative) . " row(s) recovered a NEGATIVE unit price, from a negative discount (a surcharge).\n";
        echo "  The line total is reproduced exactly; only the unit reads oddly:\n";
        foreach ($negative as $row) {
            printf(
                "    entry %d: quantity %d, discount %.2f, stored %.2f -> unit %.4f\n",
                $row['id'],
                (int) $row['quantity'],
                (float) $row['discount'],
                (float) $row['price'],
                $row['recovered']
            );
        }
    }

    $blockers = array_merge($unrecoverable, $mismatched);

    if ($blockers !== []) {
        echo count($blockers) . " row(s) cannot reproduce their stored total in the current format:\n";
        foreach ($blockers as $row) {
            $recovered = $row['recovered'] ?? 0.0;
            printf(
                "    entry %d (order %s): quantity %d, discount %.2f, stored %.2f -> current formula gives %.2f\n",
                $row['id'],
                (string) ($row['order_id'] ?? '?'),
                (int) $row['quantity'],
                (float) $row['discount'],
                (float) $row['price'],
                currentLineTotal((float) $recovered, (int) $row['quantity'], $row['weight'] === null ? null : (int) $row['weight'], (float) $row['discount'], (float) $row['extras'])
            );
        }
        echo "  A quantity of 0 with a discount is already computed as negative money by the current code, with\n";
        echo "  or without this migration. It cannot be fixed by a unit price.\n";

        if (!$force) {
            echo "Refused: nothing written. Re-run with --force to convert the rest and leave these as they are.\n";
            $pdo->rollBack();
            exit(1);
        }
        echo "  --force given: converting the rest and leaving these as they are.\n";
    }

    // Verify every row against the current formula before committing, reading back what was written rather than
    // trusting the arithmetic above.
    $check = $pdo->query(
        "SELECT e.id, e.quantity, e.weight, e.price, e.discount, e.menu_item_price,
                COALESCE((SELECT sum(x.price) FROM order_entry_extras x WHERE x.order_entry_id = e.id), 0) AS extras
         FROM order_entries e
         JOIN orders o ON o.id = e.order_id
         WHERE o.created_at < '" . FORMAT_CHANGED_AT . "'"
    )->fetchAll(PDO::FETCH_ASSOC);

    $failed = 0;
    foreach ($check as $row) {
        $ok = oldRowRoundTrips(
            (float) $row['price'],
            (float) $row['menu_item_price'],
            (int) $row['quantity'],
            $row['weight'] === null ? null : (int) $row['weight'],
            (float) $row['discount'],
            (float) $row['extras']
        );
        if (!$ok) {
            $failed++;
        }
    }

    $expectedFailures = count($blockers);
    echo "Verified " . count($check) . " rows: " . (count($check) - $failed) . " reproduce their stored total, {$failed} do not";
    echo $expectedFailures > 0 ? " ({$expectedFailures} known and accepted).\n" : ".\n";

    if ($failed > $expectedFailures) {
        fwrite(STDERR, "Error: {$failed} rows fail to reproduce their total but only {$expectedFailures} were accounted for. Rolled back, nothing written.\n");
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
