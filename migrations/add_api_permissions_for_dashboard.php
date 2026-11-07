#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Gives `admin/api/dashboard` a `user_permissions` row, with NO roles.
 *
 * The Dashboard page is `/admin/`, the back office's front door. Nothing is inserted for it: `/admin/` is an
 * unanchored regex that every admin path matches, so a row for it would grant (or withhold) the whole back office.
 * It keeps whatever access it has today. Only the API path the page polls needs a cell of its own.
 *
 * The row is roleless on purpose, like the Reports/Attendance/Timesheets migrations before it: an empty list admits
 * only `webmaster`, exactly as a missing row does, yet the row is what makes the path a cell on the Staff page's
 * permission matrix (`PUT /admin/api/permissions/{id}` 404s on a row that does not exist). A NULL is what Doctrine's
 * simple_array writes for an empty list, so NULL is what is written. A row that already exists is left exactly as it
 * is, so re-running never adds a second row and never blanks one that has been granted roles.
 *
 * --dry-run runs every step, prints the result and rolls back. Idempotent.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$apiPaths = ['admin/api/dashboard'];

$pdo->beginTransaction();
try {
    $nullable = $pdo->query(
        "SELECT is_nullable FROM information_schema.columns
         WHERE table_schema = current_schema() AND table_name = 'user_permissions' AND column_name = 'allowed_roles'"
    )->fetchColumn();
    if ($nullable !== 'YES') {
        throw new RuntimeException(
            'user_permissions.allowed_roles still forbids NULL, so a row with no roles cannot be stored: '
            . 'run migrations/allow_empty_permission_roles.php first'
        );
    }

    $select = $pdo->prepare('SELECT id FROM user_permissions WHERE path = :path');
    $insert = $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)');

    $created = [];
    foreach ($apiPaths as $path) {
        $select->execute(['path' => $path]);
        if ($select->fetch(PDO::FETCH_ASSOC)) {
            echo "'{$path}' already has a row: left exactly as it is.\n";
            continue;
        }
        $insert->execute(['path' => $path, 'roles' => null]);
        $created[] = $path;
        echo "Inserted '{$path}' with no roles.\n";
    }
    if ($created !== []) {
        echo "The Dashboard's data is webmaster-only until a role is granted. Grant it on the Staff page's permission "
            . "matrix: " . implode(' and ', $created) . " is a cell there now.\n";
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
