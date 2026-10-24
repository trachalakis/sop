#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * 1. Adds users.phone (varchar(32), nullable).
 * 2. Normalises user_permissions.allowed_roles. The column is a Doctrine simple_array (comma-joined), and some
 *    rows were written with a space after the comma ('employee, terminal'), which explodes to ' terminal' and
 *    never matches a role name. Every part is trimmed (and empties dropped); only rows whose value changes are rewritten.
 * Idempotent. --dry-run runs every step, prints the counts and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$pdo->beginTransaction();
try {
    $pdo->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS phone varchar(32) NULL');
    echo "users.phone is present.\n";

    $rows = $pdo->query('SELECT id, path, allowed_roles FROM user_permissions ORDER BY path')->fetchAll(PDO::FETCH_ASSOC);
    $update = $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id');
    $changed = 0;
    foreach ($rows as $row) {
        $old = (string) $row['allowed_roles'];
        $new = implode(',', array_filter(array_map('trim', explode(',', $old)), fn(string $r) => $r !== ''));
        if ($new === $old) {
            continue;
        }
        $update->execute(['roles' => $new, 'id' => $row['id']]);
        echo "Normalised '{$row['path']}': '{$old}' -> '{$new}'\n";
        $changed++;
    }
    echo "{$changed} permission path(s) normalised, " . (count($rows) - $changed) . " already clean.\n";

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing written.\n";
    } else {
        $pdo->commit();
        echo "Migration completed successfully.\n";
    }
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
