#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Supplier activity flag (spec docs/superpowers/specs/2026-12-05-supplier-is-active-design.md): adds
 * `suppliers.is_active`.
 *
 *     ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS is_active boolean NOT NULL DEFAULT true
 *
 * **Run this BEFORE the code is deployed.** `Supplier::$isActive` is a non-nullable mapped column, so every page
 * that loads a supplier fails until the column exists. Additive and safe: existing suppliers all become active
 * (DEFAULT true), which is the pre-change behaviour (everyone was effectively active).
 *
 * Idempotent: `ADD COLUMN IF NOT EXISTS`; a second run changes nothing. --dry-run adds the column, prints the
 * supplier count, and rolls back (Postgres DDL is transactional). Rollback: `ALTER TABLE suppliers DROP COLUMN
 * is_active`.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

/** Does suppliers already have the column? */
$hasColumn = static function () use ($pdo): bool {
    $stmt = $pdo->query(
        "SELECT count(*) FROM information_schema.columns
         WHERE table_name = 'suppliers' AND column_name = 'is_active'"
    );

    return (int) $stmt->fetchColumn() > 0;
};

try {
    $existed = $hasColumn();
    printf("suppliers.is_active %s.\n", $existed ? 'already exists, so this run adds nothing' : 'will be added');

    $total = (int) $pdo->query('SELECT count(*) FROM suppliers')->fetchColumn();
    printf("Suppliers in the table: %d (all become active).\n", $total);

    $pdo->beginTransaction();

    $pdo->exec('ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS is_active boolean NOT NULL DEFAULT true');
    echo "Column suppliers.is_active is present.\n";

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing written.\n";
    } else {
        $pdo->commit();
        echo "Migration completed successfully. Deploy the code.\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
