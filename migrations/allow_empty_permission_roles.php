#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Lets a user_permissions row hold no roles. allowed_roles was `text NOT NULL`, but Doctrine's simple_array type
 * writes an empty list as NULL, so the Staff page's "every role off" cell could not be saved. After this a NULL
 * reads back as [] and the Authorization middleware then admits only `webmaster`, which is exactly what a path
 * with no row at all already means; the row's existence is what keeps the path visible on the page.
 * Idempotent: a column that is already nullable is left alone. --dry-run runs the change, prints the result and
 * rolls back (PostgreSQL DDL is transactional). Exit 1 on failure.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$isNullable = fn(): bool => $pdo->query(
    "SELECT is_nullable FROM information_schema.columns
     WHERE table_schema = current_schema() AND table_name = 'user_permissions' AND column_name = 'allowed_roles'"
)->fetchColumn() === 'YES';

try {
    $exists = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = current_schema() AND table_name = 'user_permissions' AND column_name = 'allowed_roles'"
    )->fetchColumn();
    if ($exists === 0) {
        fwrite(STDERR, "Migration failed: user_permissions.allowed_roles does not exist.\n");
        exit(1);
    }
    if ($isNullable()) {
        echo "user_permissions.allowed_roles is already nullable: nothing to do.\n";
        exit(0);
    }

    $pdo->beginTransaction();
    $pdo->exec('ALTER TABLE user_permissions ALTER COLUMN allowed_roles DROP NOT NULL');
    echo "Dropped NOT NULL on user_permissions.allowed_roles.\n";
    $rows = (int) $pdo->query('SELECT COUNT(*) FROM user_permissions')->fetchColumn();
    echo "{$rows} existing row(s) left untouched.\n";

    if (!$isNullable()) {
        throw new RuntimeException('the column is still NOT NULL after the change');
    }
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
