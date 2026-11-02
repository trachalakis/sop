#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * The PIN splits from the password (Staff drawer, 2026-11-04). Until now `users.password_hash` was ONE secret with
 * two names: `/login` verified the "password" against it and the users-app change-PIN screen verified the "PIN"
 * against the same column. The Staff drawer gains a separate password field, so the two become separate columns.
 *
 *  1. Adds a nullable `pin_hash` to `users` (IF NOT EXISTS).
 *  2. Seeds it by COPYING `password_hash` where `pin_hash` is NULL — the owner's decision (2026-11-04): on day one
 *     everyone's current secret keeps working as BOTH the PIN and the password, until either is changed separately.
 *     Hashes cannot be un-hashed, so a copy is the only seed that preserves today's behaviour.
 *
 * After the code deploys: `/login` checks `password_hash` only; the users-app PIN paths check `pin_hash` only.
 * Changing one from the Staff drawer no longer changes the other.
 *
 * Idempotent: the column is IF NOT EXISTS and the seed touches only NULL rows, so a second run changes nothing.
 * --dry-run runs every step, prints the counts and rolls back (Postgres DDL is transactional).
 *
 * Runs BEFORE the code, the repo's normal order: the User entity maps the new nullable column, so every page that
 * loads a user fails without it.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$hasColumn = function () use ($pdo): bool {
    $stmt = $pdo->query(
        "SELECT count(*) FROM information_schema.columns
         WHERE table_name = 'users' AND column_name = 'pin_hash'"
    );

    return (int) $stmt->fetchColumn() > 0;
};

try {
    printf("users.pin_hash %s.\n", $hasColumn() ? 'already exists' : 'does not exist yet');

    $pdo->beginTransaction();

    $pdo->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS pin_hash VARCHAR(255)');

    $seeded = $pdo->exec('UPDATE users SET pin_hash = password_hash WHERE pin_hash IS NULL');
    $total = (int) $pdo->query('SELECT count(*) FROM users')->fetchColumn();
    printf("Seeded pin_hash from password_hash on %d of %d users (rows already seeded are left alone).\n", $seeded, $total);

    $unseeded = (int) $pdo->query('SELECT count(*) FROM users WHERE pin_hash IS NULL')->fetchColumn();
    printf("Users with no pin_hash after the seed: %d.\n", $unseeded);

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
