#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Bring the 2023 orders into the current structure — prices AND rounds — in one transaction.
 *
 * DEPLOY RULE: run this BEFORE deploying the code without the reporting cut-off (removed 2026-12-09). That code
 * reports every period, 2023 included, through the current price formula; until this has run, the 2023 lines carry
 * `menu_item_price = 0` and every 2023 figure (Reports, Orders, Dashboard comparisons, Forecast history) reads as
 * roughly zero.
 *
 * Orders taken before 2024 (2023-05-05 → 2023-11-05) differ from today's in two ways:
 *
 *   1. PRICES. A line's money is in `order_entries.price` (the line total) and `menu_item_price` is 0. Today the
 *      unit price lives in `menu_item_price` and `price` is never written, so the current code reads every 2023
 *      line as worth about nothing.
 *   2. ROUNDS. No `order_entry_groups` row exists and every line's `order_entry_group_id` is NULL. Today every
 *      line belongs to a round.
 *
 * What it does, in this order:
 *
 *   A. Two cancelled lines (quantity 0) still carry a discount, which the current formula turns into negative
 *      money (-50.00 and -20.00) although their stored total is 0.00. Their discount is set to 0, which is what
 *      reproduces the stored total — and what the Orders app itself does when a line's quantity changes. The old
 *      values are printed. A quantity-0 line whose stored total is NOT 0 (six lines carry a negative discount, a
 *      surcharge, that IS their total) is kept as it is and listed.
 *   B. Prices: `menu_item_price` is backfilled from `price` (migrations/lib/convert_old_prices.php — the same step
 *      the stand-alone convert_2023_order_entries_to_current_price_format.php runs; see that file and
 *      lib/old_price_format.php for why the conversion is exact). `price` is never touched.
 *   C. Rounds: every old order that has lines without a round gets ONE round — dated at the order's own
 *      `created_at`, sent by the order's waiter (`user_id`, when that user still exists), carrying the order's
 *      note — and all its round-less lines are attached to it. An order that already has a round has its stray
 *      lines attached to its earliest one instead. `orders.notes` is left as it is. Orders with no lines get no
 *      round (the current app allows a table with nothing on it).
 *   D. Verification, reading back what was written: every old line reproduces its stored total under the current
 *      formula; no old line is left without a round; every line's round belongs to its own order; the number of
 *      lines and the sum of stored totals are unchanged.
 *
 *   ddev exec php migrations/convert_2023_orders_to_current_format.php --dry-run
 *   ddev exec php migrations/convert_2023_orders_to_current_format.php
 *
 * Idempotent: a second run converts the same prices to the same values and finds no line without a round.
 * --dry-run runs every step, prints the figures and rolls back.
 *
 * Reversal, if ever wanted: `price` still holds every original total (set `menu_item_price = 0` on the old lines to
 * undo B), and no round existed for these orders before (NULL the old lines' `order_entry_group_id` and delete the
 * old orders' rounds to undo C). The two discounts of step A are in this script's output.
 *
 * It changes no code. The application no longer has a reporting cut-off (removed 2026-12-09); the
 * FORMAT_CHANGED_AT constant in lib/convert_old_prices.php only selects the rows this script converts.
 *
 * Exit codes: 0 on success or a completed dry run, 1 on any failure or refusal.
 */

require __DIR__ . '/lib/convert_old_prices.php';   // FORMAT_CHANGED_AT, convertOldPrices(), and the price helpers

/** @var PDO $pdo */
/** @var bool $dryRun */
[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$old = "o.created_at < '" . FORMAT_CHANGED_AT . "'";
$one = fn (string $sql) => $pdo->query($sql)->fetchColumn();

try {
    $pdo->beginTransaction();

    $linesBefore = (int) $one("SELECT count(*) FROM order_entries e JOIN orders o ON o.id = e.order_id WHERE {$old}");
    $moneyBefore = (string) $one("SELECT COALESCE(sum(e.price), 0) FROM order_entries e JOIN orders o ON o.id = e.order_id WHERE {$old}");
    $ordersBefore = (int) $one("SELECT count(*) FROM orders o WHERE {$old}");
    printf("Orders before %s: %d, with %d lines.\n\n", FORMAT_CHANGED_AT, $ordersBefore, $linesBefore);

    // ---- A. cancelled lines that still carry a discount ---------------------------------------------------------
    echo "A. Cancelled lines (quantity 0) still carrying a discount\n";
    $zeroQty = $pdo->query(
        "SELECT e.id, e.order_id, e.discount, e.price
           FROM order_entries e JOIN orders o ON o.id = e.order_id
          WHERE {$old} AND e.quantity = 0 AND e.discount <> 0
          ORDER BY e.id"
    )->fetchAll(PDO::FETCH_ASSOC);
    $clear = $pdo->prepare('UPDATE order_entries SET discount = 0 WHERE id = ?');
    $cleared = 0;
    foreach ($zeroQty as $row) {
        if (round((float) $row['price'], 1) == 0.0) {
            $clear->execute([$row['id']]);
            $cleared++;
            printf("   line %d (order %d): discount %.2f -> 0.00 (stored total 0.00)\n", $row['id'], $row['order_id'], $row['discount']);
        } else {
            printf("   line %d (order %d): discount %.2f kept: its stored total is %.2f, not 0 (step D checks it still reproduces)\n", $row['id'], $row['order_id'], $row['discount'], $row['price']);
        }
    }
    printf("   %d line(s) %s.\n\n", $cleared, $dryRun ? 'would be corrected' : 'corrected');

    // ---- B. prices ----------------------------------------------------------------------------------------------
    echo "B. Prices\n";
    $result = convertOldPrices($pdo, false);
    if ($result === 'refused' || $result === 'failed') {
        $pdo->rollBack();
        fwrite(STDERR, "Stopped at the price step: rolled back, nothing written.\n");
        exit(1);
    }
    echo "\n";

    // ---- C. rounds ----------------------------------------------------------------------------------------------
    echo "C. Rounds\n";
    $needing = (int) $one(
        "SELECT count(*) FROM orders o
          WHERE {$old} AND EXISTS (SELECT 1 FROM order_entries e WHERE e.order_id = o.id AND e.order_entry_group_id IS NULL)"
    );
    $looseLines = (int) $one(
        "SELECT count(*) FROM order_entries e JOIN orders o ON o.id = e.order_id WHERE {$old} AND e.order_entry_group_id IS NULL"
    );
    printf("   %d order(s) have lines without a round (%d lines).\n", $needing, $looseLines);

    $created = $pdo->exec(
        "INSERT INTO order_entry_groups (created_at, notes, order_id, user_id)
         SELECT o.created_at, COALESCE(o.notes, ''), o.id, (SELECT u.id FROM users u WHERE u.id = o.user_id)
           FROM orders o
          WHERE {$old}
            AND EXISTS (SELECT 1 FROM order_entries e WHERE e.order_id = o.id AND e.order_entry_group_id IS NULL)
            AND NOT EXISTS (SELECT 1 FROM order_entry_groups g WHERE g.order_id = o.id)
          ORDER BY o.id"
    );
    $attached = $pdo->exec(
        "UPDATE order_entries e
            SET order_entry_group_id = g.id
           FROM orders o,
                (SELECT order_id, min(id) AS id FROM order_entry_groups GROUP BY order_id) g
          WHERE o.id = e.order_id AND g.order_id = e.order_id
            AND {$old} AND e.order_entry_group_id IS NULL"
    );
    $withNote = (int) $one(
        "SELECT count(*) FROM order_entry_groups g JOIN orders o ON o.id = g.order_id WHERE {$old} AND g.notes <> ''"
    );
    $withoutWaiter = (int) $one(
        "SELECT count(*) FROM order_entry_groups g JOIN orders o ON o.id = g.order_id WHERE {$old} AND g.user_id IS NULL"
    );
    printf("   %d round(s) %s, %d line(s) attached.\n", $created, $dryRun ? 'would be created' : 'created', $attached);
    printf("   Of the old orders' rounds, %d carry the order's note and %d have no waiter on record.\n\n", $withNote, $withoutWaiter);

    // ---- D. verification ----------------------------------------------------------------------------------------
    echo "D. Verification\n";
    $problems = [];

    $linesAfter = (int) $one("SELECT count(*) FROM order_entries e JOIN orders o ON o.id = e.order_id WHERE {$old}");
    $moneyAfter = (string) $one("SELECT COALESCE(sum(e.price), 0) FROM order_entries e JOIN orders o ON o.id = e.order_id WHERE {$old}");
    if ($linesAfter !== $linesBefore) {
        $problems[] = "the number of old lines changed ({$linesBefore} -> {$linesAfter})";
    }
    if ($moneyAfter !== $moneyBefore) {
        $problems[] = "the sum of stored totals changed ({$moneyBefore} -> {$moneyAfter})";
    }

    $stillLoose = (int) $one(
        "SELECT count(*) FROM order_entries e JOIN orders o ON o.id = e.order_id WHERE {$old} AND e.order_entry_group_id IS NULL"
    );
    if ($stillLoose !== 0) {
        $problems[] = "{$stillLoose} old line(s) still have no round";
    }
    $foreign = (int) $one(
        "SELECT count(*) FROM order_entries e JOIN order_entry_groups g ON g.id = e.order_entry_group_id WHERE g.order_id <> e.order_id"
    );
    if ($foreign !== 0) {
        $problems[] = "{$foreign} line(s) sit in a round of another order";
    }

    $check = $pdo->query(
        "SELECT e.id, e.quantity, e.weight, e.price, e.discount, e.menu_item_price,
                COALESCE((SELECT sum(x.price) FROM order_entry_extras x WHERE x.order_entry_id = e.id), 0) AS extras
           FROM order_entries e JOIN orders o ON o.id = e.order_id
          WHERE {$old}"
    );
    $wrong = [];
    $computed = 0.0;
    while ($row = $check->fetch(PDO::FETCH_ASSOC)) {
        $weight = $row['weight'] === null ? null : (int) $row['weight'];
        $computed += currentLineTotal((float) $row['menu_item_price'], (int) $row['quantity'], $weight, (float) $row['discount'], (float) $row['extras']);
        if (!oldRowRoundTrips((float) $row['price'], (float) $row['menu_item_price'], (int) $row['quantity'], $weight, (float) $row['discount'], (float) $row['extras'])) {
            $wrong[] = (int) $row['id'];
        }
    }
    if ($wrong !== []) {
        $problems[] = count($wrong) . ' old line(s) do not reproduce their stored total under the current formula (first ids: '
            . implode(', ', array_slice($wrong, 0, 10)) . ')';
    }

    printf("   Lines: %d before, %d after.\n", $linesBefore, $linesAfter);
    printf("   Stored totals: %.2f. The current formula now gives: %.2f.\n", (float) $moneyAfter, $computed);
    printf("   Old lines without a round: %d. Lines in another order's round: %d.\n", $stillLoose, $foreign);
    printf("   Old lines that do not reproduce their stored total: %d.\n\n", count($wrong));

    if ($problems !== []) {
        $pdo->rollBack();
        fwrite(STDERR, "Verification failed, rolled back, nothing written:\n  - " . implode("\n  - ", $problems) . "\n");
        exit(1);
    }

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing written.\n";
        exit(0);
    }

    $pdo->commit();
    echo "Done. `price` and `orders.notes` were left untouched; running this again changes nothing.\n";
    exit(0);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Migration failed, rolled back. Error: ' . $e->getMessage() . "\n");
    exit(1);
}
