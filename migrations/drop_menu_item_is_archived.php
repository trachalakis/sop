#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Deprecate the menu-item "archived" state (spec
 * docs/superpowers/specs/2026-12-04-deprecate-menu-item-archived-design.md): the second of two bracketed
 * migrations. Drops `menu_items.is_archived`:
 *
 *     ALTER TABLE menu_items DROP COLUMN IF EXISTS is_archived
 *
 * **Run this AFTER the code that stops mapping the column is deployed**, and after
 * `deactivate_archived_menu_items.php` has already made every archived item inactive. Like
 * `drop_printer_role.php`, it runs after its code rather than before: while `MenuItem` still maps
 * `is_archived`, dropping the column would break every page that loads an item. Once the new code is live the
 * column is inert, and this removes it.
 *
 * **Irreversible.** The per-item archived/active split is gone after this. Rollback is only structural:
 * `ALTER TABLE menu_items ADD COLUMN is_archived boolean NOT NULL DEFAULT false` brings the column back empty —
 * which former value each item held is recoverable only from the dry-run output below (and from
 * deactivate_archived_menu_items.php's output), so keep both.
 *
 * Idempotent: `DROP COLUMN IF EXISTS`; on a database without the column it says so and changes nothing.
 * --dry-run prints the counts, drops, and rolls back (Postgres DDL is transactional, so the column returns with
 * the rollback).
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

/** Does menu_items have the column? */
$hasColumn = static function () use ($pdo): bool {
    $stmt = $pdo->query(
        "SELECT count(*) FROM information_schema.columns
         WHERE table_name = 'menu_items' AND column_name = 'is_archived'"
    );

    return (int) $stmt->fetchColumn() > 0;
};

try {
    $existed = $hasColumn();
    printf("menu_items.is_archived %s.\n", $existed ? 'exists' : 'is already gone, so this run drops nothing');

    $pdo->beginTransaction();

    if ($existed) {
        // Recorded before the drop, so the figures survive in this script's own output.
        $archived = (int) $pdo->query('SELECT count(*) FROM menu_items WHERE is_archived = true')->fetchColumn();
        $stillActive = (int) $pdo->query(
            'SELECT count(*) FROM menu_items WHERE is_archived = true AND is_active = true'
        )->fetchColumn();
        printf("Before the drop: %d archived item(s).\n", $archived);
        if ($stillActive > 0) {
            // deactivate_archived_menu_items.php should have run first; if any archived item is still active,
            // dropping the column now would let it onto the floor. Refuse so the owner runs step 1 first.
            throw new RuntimeException(sprintf(
                '%d archived item(s) are still active. Run deactivate_archived_menu_items.php before this.',
                $stillActive
            ));
        }
    }

    $pdo->exec('ALTER TABLE menu_items DROP COLUMN IF EXISTS is_archived');
    echo "Column menu_items.is_archived is gone.\n";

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
