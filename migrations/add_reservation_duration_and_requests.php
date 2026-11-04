#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Reservations app redesign (2026-11-05), schema half.
 *
 *  1. `reservations.duration_minutes` INT NOT NULL DEFAULT 120 -- how long a booking holds its table. Every existing
 *     row takes the default, so every booking is a two-hour sitting until someone resizes it.
 *  2. `reservations.customer_requests` VARCHAR(255) NULL -- the guest's own requests, separate from staff `comments`.
 *
 * Idempotent: both columns are IF NOT EXISTS, so a second run changes nothing.
 * --dry-run runs every step, prints the counts and rolls back (Postgres DDL is transactional).
 *
 * Runs BEFORE the code, the repo's normal order: the Reservation entity maps both columns, so every page that loads
 * a reservation fails without them.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$hasColumn = function (string $column) use ($pdo): bool {
    $stmt = $pdo->prepare(
        "SELECT count(*) FROM information_schema.columns
         WHERE table_name = 'reservations' AND column_name = :c"
    );
    $stmt->execute(['c' => $column]);

    return (int) $stmt->fetchColumn() > 0;
};

try {
    printf("reservations.duration_minutes %s.\n", $hasColumn('duration_minutes') ? 'already exists' : 'does not exist yet');
    printf("reservations.customer_requests %s.\n", $hasColumn('customer_requests') ? 'already exists' : 'does not exist yet');

    $pdo->beginTransaction();

    $pdo->exec('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS duration_minutes INT NOT NULL DEFAULT 120');
    $pdo->exec('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS customer_requests VARCHAR(255) NULL');

    $total = (int) $pdo->query('SELECT count(*) FROM reservations')->fetchColumn();
    $at120 = (int) $pdo->query('SELECT count(*) FROM reservations WHERE duration_minutes = 120')->fetchColumn();
    $withRequests = (int) $pdo->query('SELECT count(*) FROM reservations WHERE customer_requests IS NOT NULL')->fetchColumn();
    printf("%d of %d reservations have duration_minutes = 120.\n", $at120, $total);
    printf("%d of %d reservations have customer_requests set.\n", $withRequests, $total);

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
