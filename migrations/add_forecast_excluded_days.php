#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Forecast page (Predict rebuild, 2026-12-07), schema half: `forecast_excluded_days`, the trading days the owner
 * has told the forecast to ignore as history (a private event, a closure, a rained-out night). Spec
 * docs/superpowers/specs/2026-12-07-forecast-page-design.md.
 *
 *  - `day`        DATE PRIMARY KEY     the Athens trading day (05:00 rule), one row per excluded day
 *  - `note`       VARCHAR(255) NULL    why, in the owner's words
 *  - `created_at` TIMESTAMPTZ NOT NULL
 *
 * Nothing is backfilled. Idempotent: CREATE TABLE IF NOT EXISTS, so a second run changes nothing.
 * --dry-run runs every step, prints the summary and rolls back (Postgres DDL is transactional).
 *
 * Runs BEFORE the code, the repo's normal order: the ForecastExcludedDay entity maps the table.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$hasTable = fn (): bool => (bool) $pdo->query("SELECT to_regclass('public.forecast_excluded_days') IS NOT NULL")->fetchColumn();

try {
    $existed = $hasTable();
    printf("forecast_excluded_days %s.\n", $existed ? 'already exists' : 'does not exist yet');

    $pdo->beginTransaction();

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS forecast_excluded_days (
            day DATE PRIMARY KEY,
            note VARCHAR(255) NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT now()
        )'
    );

    $rows = (int) $pdo->query('SELECT count(*) FROM forecast_excluded_days')->fetchColumn();
    printf(
        "%s forecast_excluded_days (day, note, created_at); %d rows.\n",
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
