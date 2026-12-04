#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Deprecate the menu-item "archived" state (spec
 * docs/superpowers/specs/2026-12-04-deprecate-menu-item-archived-design.md): the first of two bracketed
 * migrations.
 *
 * A menu item used to carry two "hidden" flags, `is_active` and `is_archived`; they are being collapsed into
 * one, `is_active`. This step makes every archived item inactive, so it stays off the floor once the code
 * stops reading `is_archived`:
 *
 *     UPDATE menu_items SET is_active = false WHERE is_archived = true
 *
 * **Run this BEFORE the code that stops mapping `is_archived` is deployed.** Under the OLD code the floor query
 * is `is_active = true AND is_archived = false`, so flipping an already-archived item to inactive changes
 * nothing a customer sees (it was hidden either way); under the NEW code (`is_active = true` alone) the item is
 * correctly hidden. Running it before the deploy closes the only window in which an archived item could briefly
 * read as active. The companion `drop_menu_item_is_archived.php` removes the column itself, AFTER the deploy.
 *
 * Idempotent: a second run matches 0 rows (they are already inactive). --dry-run runs the UPDATE, prints how
 * many rows it touched, and rolls back (Postgres DML is transactional). If the column is already gone (the drop
 * has run), there is nothing to do and the script says so and exits 0.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

/** Does menu_items still have the column? */
$hasColumn = static function () use ($pdo): bool {
    $stmt = $pdo->query(
        "SELECT count(*) FROM information_schema.columns
         WHERE table_name = 'menu_items' AND column_name = 'is_archived'"
    );

    return (int) $stmt->fetchColumn() > 0;
};

try {
    if (!$hasColumn()) {
        echo "menu_items.is_archived is already gone; nothing to deactivate.\n";
        exit(0);
    }

    $pdo->beginTransaction();

    // How many archived items are still active — the rows this migration flips. Recorded in the output.
    $toFlip = (int) $pdo->query(
        'SELECT count(*) FROM menu_items WHERE is_archived = true AND is_active = true'
    )->fetchColumn();
    $alreadyInactive = (int) $pdo->query(
        'SELECT count(*) FROM menu_items WHERE is_archived = true AND is_active = false'
    )->fetchColumn();
    printf(
        "Archived items: %d active (will be made inactive), %d already inactive.\n",
        $toFlip,
        $alreadyInactive
    );

    $affected = $pdo->exec('UPDATE menu_items SET is_active = false WHERE is_archived = true AND is_active = true');
    printf("Set is_active = false on %d archived item(s).\n", (int) $affected);

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing written.\n";
    } else {
        $pdo->commit();
        echo "Migration completed successfully. Deploy the code, then run drop_menu_item_is_archived.php.\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
