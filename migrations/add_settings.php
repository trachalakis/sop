#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Settings page (2026-12-13), schema half: `settings`, the restaurant-wide settings store. One row per SECTION
 * (e.g. `reservations`), holding that section's fields as one JSON object; what a section may hold is decided in
 * code (Application\Services\Settings\SettingsSchema), so adding a setting later needs no migration.
 *
 *  - `section`    VARCHAR(64) PRIMARY KEY
 *  - `data`       JSON NOT NULL
 *  - `updated_at` TIMESTAMPTZ NOT NULL
 *
 * Nothing is backfilled: a section with no row reads as its defaults. Idempotent (CREATE TABLE IF NOT EXISTS).
 * --dry-run runs every step, prints the summary and rolls back (Postgres DDL is transactional).
 *
 * Runs BEFORE the code, the repo's normal order: the Setting entity maps the table and the Settings page reads it.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$hasTable = fn (): bool => (bool) $pdo->query("SELECT to_regclass('settings') IS NOT NULL")->fetchColumn();

try {
    $existed = $hasTable();
    printf("settings %s.\n", $existed ? 'already exists' : 'does not exist yet');

    $pdo->beginTransaction();

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS settings (
            section VARCHAR(64) PRIMARY KEY,
            data JSON NOT NULL,
            updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
        )'
    );

    $rows = (int) $pdo->query('SELECT count(*) FROM settings')->fetchColumn();
    printf(
        "%s settings (section, data, updated_at); %d rows.\n",
        $existed ? 'Kept existing' : ($dryRun ? 'Would create' : 'Created'),
        $rows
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
