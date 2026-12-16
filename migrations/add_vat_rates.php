#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * VAT rates (2026-12-16), schema: the rates the restaurant applies, and the rate of each menu item.
 *
 *  - `vat_rates`: `id` SERIAL PRIMARY KEY, `name` VARCHAR(64) NOT NULL, `rate` NUMERIC(5,2) NOT NULL (a percentage,
 *    0-100), `position` INTEGER NOT NULL DEFAULT 0 (the order the owner listed them in on the Settings page).
 *  - `menu_items.vat_rate_id` INTEGER NULL REFERENCES vat_rates(id). No ON DELETE action, so the database itself
 *    refuses to drop a rate an item still names; the Settings page checks first and says which.
 *
 * Nothing is backfilled: the table starts empty (the owner lists the rates under Settings > Money) and every item
 * starts with no rate. Idempotent (IF NOT EXISTS). --dry-run runs every step, prints the summary and rolls back
 * (Postgres DDL is transactional).
 *
 * Runs BEFORE the code: the VatRate entity maps the table and MenuItem maps the column, so every page that loads a
 * menu item fails without it.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$hasTable = fn (): bool => (bool) $pdo->query("SELECT to_regclass('vat_rates') IS NOT NULL")->fetchColumn();
$hasColumn = fn (): bool => (bool) $pdo->query(
    "SELECT count(*) FROM information_schema.columns
     WHERE table_schema = current_schema() AND table_name = 'menu_items' AND column_name = 'vat_rate_id'"
)->fetchColumn();

try {
    $tableExisted = $hasTable();
    $columnExisted = $hasColumn();
    printf("vat_rates %s; menu_items.vat_rate_id %s.\n", $tableExisted ? 'already exists' : 'does not exist yet', $columnExisted ? 'already exists' : 'does not exist yet');

    $pdo->beginTransaction();

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS vat_rates (
            id SERIAL PRIMARY KEY,
            name VARCHAR(64) NOT NULL,
            rate NUMERIC(5,2) NOT NULL,
            position INTEGER NOT NULL DEFAULT 0
        )'
    );
    $pdo->exec('ALTER TABLE menu_items ADD COLUMN IF NOT EXISTS vat_rate_id INTEGER NULL REFERENCES vat_rates(id)');

    $verb = fn (bool $existed): string => $existed ? 'Kept existing' : ($dryRun ? 'Would create' : 'Created');
    printf("%s vat_rates (id, name, rate, position); %d rows.\n", $verb($tableExisted), (int) $pdo->query('SELECT count(*) FROM vat_rates')->fetchColumn());
    printf(
        "%s menu_items.vat_rate_id; %d of %d menu items name a rate.\n",
        $verb($columnExisted),
        (int) $pdo->query('SELECT count(*) FROM menu_items WHERE vat_rate_id IS NOT NULL')->fetchColumn(),
        (int) $pdo->query('SELECT count(*) FROM menu_items')->fetchColumn()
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
