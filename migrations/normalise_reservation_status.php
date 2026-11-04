#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Reservations app redesign (2026-11-05): `reservations.status` becomes one of four lower-case values.
 *
 *   PENDING -> pending, CONFIRMED -> pending, ARRIVED -> arrived, NO_SHOW -> no_show, CANCELLED -> cancelled,
 *   anything else (including empty) -> pending.
 *
 * This is `Domain\Enums\ReservationStatus::fromLegacy()`, spelled again because a migration gets a bare PDO and no
 * autoloader; both comments name the other and a test pins them together. Past rows becoming `pending` is harmless:
 * the app never shows a past day.
 *
 * Idempotent: the match is case-insensitive and every output is already lower-case, so a second run rewrites no row
 * (the UPDATE only touches rows whose value would change). --dry-run runs every step, prints the per-value counts
 * before and after, and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$counts = function () use ($pdo): array {
    $rows = $pdo->query('SELECT status, count(*) AS n FROM reservations GROUP BY status ORDER BY status')->fetchAll(PDO::FETCH_KEY_PAIR);

    return array_map('intval', $rows);
};

$print = function (string $label, array $counts): void {
    echo $label . ":\n";
    if ($counts === []) {
        echo "  (no rows)\n";
    }
    foreach ($counts as $value => $n) {
        printf("  %-12s %d\n", var_export($value, true), $n);
    }
};

try {
    $pdo->beginTransaction();

    $print('Before', $counts());

    $changed = $pdo->exec(
        "UPDATE reservations SET status = CASE lower(btrim(status))
             WHEN 'cancelled' THEN 'cancelled'
             WHEN 'arrived' THEN 'arrived'
             WHEN 'no_show' THEN 'no_show'
             ELSE 'pending'
         END
         WHERE status IS DISTINCT FROM CASE lower(btrim(status))
             WHEN 'cancelled' THEN 'cancelled'
             WHEN 'arrived' THEN 'arrived'
             WHEN 'no_show' THEN 'no_show'
             ELSE 'pending'
         END"
    );
    printf("Rewrote %d rows.\n", $changed);

    $print('After', $counts());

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
